<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
use YangSheep\YsCartWooImport\Packages\PackageWriter;

final class CustomerExporter
{
    public function exportBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        if (!class_exists('\WP_User_Query')) {
            return ['done' => true, 'message' => 'WordPress user query is not available.'];
        }

        $page = max(1, (int)($cursor['page'] ?? 1));
        $alreadyProcessed = (int)($cursor['processed'] ?? 0);
        $maxTotal = max(0, (int)($options['max_total'] ?? 0));
        if ($maxTotal > 0 && $alreadyProcessed >= $maxTotal) {
            return ['done' => true, 'processed' => 0];
        }

        $limit = max(1, min(100, (int)($limits['max_rows'] ?? 50)));
        if ($maxTotal > 0) {
            $limit = min($limit, $maxTotal - $alreadyProcessed);
        }
        // 0.8.0：代號只收建立工作時伺服器產生的 32 hex，不再用流水號後備。
        $packageId = (string)($options['package_id'] ?? '');
        $selected = self::selectedRoles($options);

        // 每個角色都讀（不再只讀 customer、subscriber），在下面依權限與選項決定匯不匯，報告才數得出每個角色略過幾位。
        $query = new \WP_User_Query([
            'meta_query' => [
                [
                    'key' => '_ys_wc_imported_user',
                    'compare' => 'NOT EXISTS',
                ],
            ],
            'number' => $limit,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'ASC',
        ]);

        $users = $query->get_results();
        $writer = new PackageWriter();
        $birthdayKeys = YSCwciSourceFields::birthdayKeys($options, 'user');
        $tierKeys = YSCwciSourceFields::memberKeys($options, 'tier');
        $expiryKeys = YSCwciSourceFields::memberKeys($options, 'expiry');
        $roleCounts = self::roleCounts($cursor);
        $noRoleIds = self::noRoleIds($cursor);
        $leftOut = self::leftOut($cursor);
        $exported = 0;

        foreach ($users as $user) {
            $reason = self::skipReason($user, $selected);
            $code = $reason === '' ? 'exported' : $reason;
            foreach (self::roleKeys($user) as $role) {
                $roleCounts[$role][$code] = ($roleCounts[$role][$code] ?? 0) + 1;
            }
            if (self::rawRoles($user) === [] && isset($noRoleIds[$code])) {
                // 沒有角色的帳號：報告那兩行列出舊站會員編號（不寫姓名）。有選角色時沒有角色的帳號都是 role_not_selected，不會記到。
                self::noteNoRole($noRoleIds[$code], (int)($user->ID ?? 0));
            }
            if ($reason !== '') {
                self::noteLeftOut($leftOut, $reason, (int)($user->ID ?? 0));
                continue;
            }
            $writer->appendJsonLine($packageId, 'customers.jsonl', $this->serializeUser($user, $birthdayKeys, $tierKeys, $expiryKeys));
            $exported++;
        }

        $processed = count($users);
        $done = $processed < $limit || ($maxTotal > 0 && $alreadyProcessed + $processed >= $maxTotal);
        $repo = new JobRepository();
        $repo->updateProgressAndCursor($jobId, [
            'processed_count' => $alreadyProcessed + $processed,
            'success_count' => ((int)($cursor['success'] ?? 0)) + $exported,
        ], [
            'page' => $page + 1,
            'processed' => $alreadyProcessed + $processed,
            'success' => ((int)($cursor['success'] ?? 0)) + $exported,
            self::ROLE_CURSOR => $roleCounts,
            self::NO_ROLE_CURSOR => $noRoleIds,
            self::LEFT_OUT_CURSOR => $leftOut,
        ]);
        if ($done) {
            self::reportRoles($jobId, $roleCounts, $selected, $noRoleIds);
        }

        return ['done' => $done, 'processed' => $processed];
    }

    /** 游標裡記每個角色匯出、略過幾位的鍵。 */
    public const ROLE_CURSOR = 'roles';

    /** 游標裡記沒有角色的帳號舊站會員編號的鍵（exported、no_role_no_history 各一份）。 */
    public const NO_ROLE_CURSOR = 'no_role_ids';

    /**
     * 沒有角色那兩行各列多少個會員編號；多的寫「另有 N 位沒列」。報告一句最多 2000 字（YSCwciReportText）：
     * 放不下時（例如九位數的編號）分成幾列，每列都是整句（YSCwciFieldReport::rows()）。
     */
    public const NO_ROLE_ID_MAX = 200;

    /** 游標裡記沒有匯出的帳號舊站會員編號的鍵：每個原因（skipReason()）一份。工作紀錄那一列用它寫是哪幾位，不寫姓名、Email。 */
    public const LEFT_OUT_CURSOR = 'left_out';

    /** 工作紀錄那一列每個原因列多少個會員編號；多的寫「另有 N 位沒列」。 */
    public const LEFT_OUT_MAX = 30;

    /** 角色代號的寫法，同 YSCwciCustomerRoles::ROLE_PATTERN（英數、底線、連字號，中間可以有空白，1～50 字）。 */
    public const ROLE_PATTERN = '/^[A-Za-z0-9_-](?:[A-Za-z0-9 _-]{0,48}[A-Za-z0-9_-])?\z/';

    /** 有角色、但每個角色代號都認不得的帳號，在計數裡記在這個鍵（不是角色代號的寫法，不會跟真的角色撞名）。 */
    public const UNREADABLE_ROLE = '?';

    /**
     * 不匯出的原因：能管理網站（manage_options）或商店（manage_woocommerce）的帳號一律不匯出（管理員、商店經理等，
     * 依權限判斷、不看角色名稱）；匯出選項 roles 有列角色時，沒有其中任何一個角色的不匯出。
     * 沒有任何角色的帳號（WordPress 常用來停用帳號）：有訂單或訂閱的照一般顧客匯出，兩樣都沒有的不匯出。要匯出回空字串。
     * 有角色、只是角色代號認不得的帳號不算「沒有角色」，照其他角色匯出。
     *
     * @param list<string> $selected
     */
    public static function skipReason(object $user, array $selected): string
    {
        return match (true) {
            user_can($user, 'manage_options') => 'can_manage_site',
            user_can($user, 'manage_woocommerce') => 'can_manage_shop',
            $selected !== [] && array_intersect(self::roles($user), $selected) === [] => 'role_not_selected',
            self::rawRoles($user) === [] && !self::hasOrdersOrSubscriptions((int)($user->ID ?? 0)) => 'no_role_no_history',
            default => '',
        };
    }

    /**
     * 這個帳號在舊站有沒有訂單或訂閱（只看掛在這個帳號的，用同一個 Email 下的訪客單不算）。先查一張訂單，沒有再查訂閱（任何狀態）。
     * Woo 或 Subscriptions 沒有啟用時那一樣當成沒有。
     */
    private static function hasOrdersOrSubscriptions(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        if (function_exists('wc_get_orders') && wc_get_orders(['customer_id' => $userId, 'type' => 'shop_order', 'limit' => 1, 'return' => 'ids']) !== []) {
            return true;
        }

        return function_exists('wcs_user_has_subscription') && wcs_user_has_subscription($userId, '', 'any');
    }

    /**
     * 匯出選項 roles（建立工作時已照 YSCwciImportOptions::sanitizeExport() 整理過）。
     *
     * @return list<string>
     */
    private static function selectedRoles(array $options): array
    {
        $roles = is_array($options['roles'] ?? null) ? $options['roles'] : [];

        return array_values(array_filter($roles, static fn (mixed $role): bool => is_string($role) && preg_match(self::ROLE_PATTERN, $role) === 1));
    }

    /** @return list<string> 帳號的角色代號（認得的） */
    private static function roles(object $user): array
    {
        return array_values(array_filter(self::rawRoles($user), static fn (string $role): bool => preg_match(self::ROLE_PATTERN, $role) === 1));
    }

    /** @return list<string> 帳號身上所有的角色（不管代號認不認得）；空的就是「沒有角色」 */
    private static function rawRoles(object $user): array
    {
        $roles = $user->roles ?? [];

        return array_values(array_filter(is_array($roles) ? $roles : [], static fn (mixed $role): bool => is_string($role) && trim($role) !== ''));
    }

    /** @return list<string> 計數記在哪些鍵：認得的角色各一個；有角色但都認不得記 UNREADABLE_ROLE；沒有角色記 '' */
    private static function roleKeys(object $user): array
    {
        return self::roles($user) ?: (self::rawRoles($user) !== [] ? [self::UNREADABLE_ROLE] : ['']);
    }

    /** @return array<string, array<string, int>> 游標裡累計的角色計數 */
    private static function roleCounts(array $cursor): array
    {
        $out = [];
        foreach (is_array($cursor[self::ROLE_CURSOR] ?? null) ? $cursor[self::ROLE_CURSOR] : [] as $role => $counts) {
            // 全數字的角色代號在陣列裡會變成整數鍵，照文字比。
            $role = (string)$role;
            if (($role !== '' && $role !== self::UNREADABLE_ROLE && preg_match(self::ROLE_PATTERN, $role) !== 1) || !is_array($counts)) {
                continue;
            }
            foreach ($counts as $code => $count) {
                if (in_array($code, ['exported', 'can_manage_site', 'can_manage_shop', 'role_not_selected', 'no_role_no_history'], true)) {
                    $out[$role][$code] = max(0, (int)$count);
                }
            }
        }

        return $out;
    }

    /**
     * 游標裡累計的沒有角色帳號會員編號：exported、no_role_no_history 各一份，ids 最多 NO_ROLE_ID_MAX 個，more 是沒列的人數。
     *
     * @return array{exported: array{ids: list<int>, more: int}, no_role_no_history: array{ids: list<int>, more: int}}
     */
    private static function noRoleIds(array $cursor): array
    {
        $saved = is_array($cursor[self::NO_ROLE_CURSOR] ?? null) ? $cursor[self::NO_ROLE_CURSOR] : [];
        $out = [];
        foreach (['exported', 'no_role_no_history'] as $code) {
            $set = is_array($saved[$code] ?? null) ? $saved[$code] : [];
            $ids = array_values(array_filter(array_map('intval', is_array($set['ids'] ?? null) ? $set['ids'] : []), static fn (int $id): bool => $id > 0));
            $out[$code] = ['ids' => array_slice($ids, 0, self::NO_ROLE_ID_MAX), 'more' => max(0, (int)($set['more'] ?? 0)) + max(0, count($ids) - self::NO_ROLE_ID_MAX)];
        }

        return $out;
    }

    /** @param array{ids: list<int>, more: int} $set 記一位（超過上限只加人數） */
    private static function noteNoRole(array &$set, int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        if (count($set['ids']) < self::NO_ROLE_ID_MAX) {
            $set['ids'][] = $userId;
        } else {
            ++$set['more'];
        }
    }

    /** @return array<string, array{ids: list<int>, more: int}> 游標裡累計的沒有匯出的帳號；舊版的游標沒有這一項 */
    private static function leftOut(array $cursor): array
    {
        $out = [];
        foreach (is_array($cursor[self::LEFT_OUT_CURSOR] ?? null) ? $cursor[self::LEFT_OUT_CURSOR] : [] as $reason => $set) {
            if (!is_array($set) || !in_array($reason, ['can_manage_site', 'can_manage_shop', 'role_not_selected', 'no_role_no_history'], true)) {
                continue;
            }
            foreach (is_array($set['ids'] ?? null) ? $set['ids'] : [] as $id) {
                self::noteLeftOut($out, $reason, (int)$id);
            }
            $out[$reason] ??= ['ids' => [], 'more' => 0];
            $out[$reason]['more'] += max(0, (int)($set['more'] ?? 0));
        }

        return $out;
    }

    /** @param array<string, array{ids: list<int>, more: int}> $sets 記一位沒有匯出的帳號（超過上限只加人數） */
    private static function noteLeftOut(array &$sets, string $reason, int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        $sets[$reason] ??= ['ids' => [], 'more' => 0];
        if (count($sets[$reason]['ids']) < self::LEFT_OUT_MAX) {
            $sets[$reason]['ids'][] = $userId;
        } else {
            ++$sets[$reason]['more'];
        }
    }

    /** 沒有角色那兩行句尾的會員編號；沒有就空字串。 */
    private static function idTail(array $set): string
    {
        if ($set['ids'] === []) {
            return '';
        }

        return '舊站會員編號：' . implode('、', $set['ids']) . ($set['more'] > 0 ? sprintf('，另有 %d 位沒列', $set['more']) : '') . '。';
    }

    /**
     * 匯出做完：報告依角色寫匯出幾位、略過幾位與原因（一位有幾個角色時每個角色各算一次），只寫角色代號與人數。
     * 沒有角色的帳號（沒有選角色時）：有訂單或訂閱而匯出的、兩樣都沒有而不匯出的，各寫一行，列出舊站會員編號（reportNoRole()）。
     * 有角色但代號都認不得的帳號：另寫一行人數，不寫代號。
     *
     * @param array<string, array<string, int>> $counts
     * @param list<string>                      $selected
     */
    private static function reportRoles(int $jobId, array $counts, array $selected, array $noRoleIds = []): void
    {
        $errors = new ErrorRepository();
        $errors->record($jobId, YSCwciFieldReport::ENTITY, '', '客戶匯出依角色計數：能管理網站或商店的帳號（管理員、商店經理等，依權限判斷）不匯出；'
            . ($selected === [] ? '沒有角色的帳號只匯出有訂單或訂閱的；其他角色都匯出' : '這次只匯出有這些角色的帳號：' . implode('、', $selected))
            . '。一位有幾個角色時，每個角色各算一次。新站沒有的角色，匯入時照一般顧客建立，報告會列出。', ['roles_selected' => $selected]);
        ksort($counts);
        $labels = ['can_manage_site' => '能管理網站', 'can_manage_shop' => '能管理商店', 'role_not_selected' => '不在這次選的角色裡'];
        foreach ($counts as $role => $set) {
            if ($role === '' && $selected === []) {
                self::reportNoRole($errors, $jobId, $set, $labels, self::noRoleIds([self::NO_ROLE_CURSOR => $noRoleIds]));
                continue;
            }
            $skipped = [];
            foreach ($labels as $code => $label) {
                if (($set[$code] ?? 0) > 0) {
                    $skipped[] = sprintf('%s %d 位', $label, $set[$code]);
                }
            }
            $skippedTotal = (int)array_sum(array_intersect_key($set, $labels));
            $lead = match ((string)$role) {
                '' => '會員角色 （沒有角色）',
                self::UNREADABLE_ROLE => '角色代號認不得的帳號',
                default => '會員角色 ' . $role,
            };
            $errors->record($jobId, YSCwciFieldReport::ENTITY, '', sprintf('%s：匯出 %d 位；略過 %d 位%s。%s', $lead,
                (int)($set['exported'] ?? 0), $skippedTotal, $skipped === [] ? '' : '（' . implode('、', $skipped) . '）',
                $role === self::UNREADABLE_ROLE ? '角色代號不是英數、底線、連字號（中間可以有空白），或超過 50 字；匯出的照一般顧客，角色不帶到新站。' : ''),
                ['field' => 'customer_export_role', 'role' => (string)$role, 'counts' => $set]);
        }
    }

    /**
     * 沒有角色的帳號：匯出的（有訂單或訂閱）、不匯出的（兩樣都沒有）各一行，句尾列出舊站會員編號（不寫姓名）；
     * 能管理網站或商店而略過的另起一行（有才寫）。
     *
     * @param array<string, int>    $set
     * @param array<string, string> $labels
     * @param array<string, array{ids: list<int>, more: int}> $ids
     */
    private static function reportNoRole(ErrorRepository $errors, int $jobId, array $set, array $labels, array $ids): void
    {
        $lines = [
            [sprintf('沒有角色、有訂單或訂閱的帳號：匯出 %d 位，到新站照一般顧客建立、帶原密碼。', (int)($set['exported'] ?? 0)), $ids['exported'],
                ['field' => 'customer_export_role', 'role' => '', 'counts' => $set]],
            [sprintf('沒有角色、也沒有訂單或訂閱的帳號：%d 位，不匯出（WordPress 把帳號改成「沒有角色」常是用來停用帳號）。', (int)($set['no_role_no_history'] ?? 0)),
                $ids['no_role_no_history'], ['field' => 'customer_export_no_role', 'role' => '', 'counts' => ['no_role_no_history' => (int)($set['no_role_no_history'] ?? 0)]]],
        ];
        foreach ($lines as [$lead, $listed, $context]) {
            // 編號一句放不下時分成幾列，每列都是整句（人數、說明、沒列的人數都在）。
            $rows = $listed['ids'] === [] ? [['text' => $lead]] : YSCwciFieldReport::rows(
                static fn (array $part): string => $lead . self::idTail(['ids' => $part, 'more' => $listed['more']]), array_map('strval', $listed['ids']));
            foreach ($rows as $row) {
                $errors->record($jobId, YSCwciFieldReport::ENTITY, '', $row['text'], $context);
            }
        }
        $skipped = [];
        foreach ($labels as $code => $label) {
            if (($set[$code] ?? 0) > 0) {
                $skipped[] = sprintf('%s %d 位', $label, $set[$code]);
            }
        }
        if ($skipped !== []) {
            $errors->record($jobId, YSCwciFieldReport::ENTITY, '', '沒有角色的帳號另外略過：' . implode('、', $skipped) . '。',
                ['field' => 'customer_export_no_role', 'role' => '', 'counts' => array_intersect_key($set, $labels)]);
        }
    }

    /**
     * user_pass 是 WordPress 存的密碼雜湊（不是明碼），新站只在匯入時新建帳號才原樣寫入，讓顧客用原密碼登入。
     * 套件因此和資料庫備份一樣要保密；雜湊不寫進任何報告或紀錄。
     *
     * @param list<string> $birthdayKeys
     * @param list<string> $tierKeys   會員等級的 meta key（YSCwciSourceFields::memberKeys()）
     * @param list<string> $expiryKeys 等級到期日的 meta key
     */
    public function serializeUser(\WP_User $user, array $birthdayKeys = [], array $tierKeys = [], array $expiryKeys = []): array
    {
        $userId = (int)$user->ID;
        $meta = static fn (string $key): mixed => get_user_meta($userId, $key, true);

        return [
            'source_id' => (string)$user->ID,
            'email' => strtolower((string)$user->user_email),
            'login' => (string)$user->user_login,
            'display_name' => (string)$user->display_name,
            'registered_at' => (string)$user->user_registered,
            // 帳號個人資料的名字、姓氏（不是帳單姓名）：新站只寫給匯入新建的帳號。
            'first_name' => (string)get_user_meta($userId, 'first_name', true),
            'last_name' => (string)get_user_meta($userId, 'last_name', true),
            'user_pass' => (string)$user->user_pass,
            // 舊站的角色代號：新站有、權限不超過一般顧客的才加給匯入新建的帳號（見 YSCwciCustomerRoles）。
            'roles' => self::roles($user),
            'birthday' => YSCwciSourceFields::birthday($meta, $birthdayKeys),
            'billing' => $this->metaAddress($userId, 'billing'),
            'shipping' => $this->metaAddress($userId, 'shipping'),
            // 0.9.2：累積消費、訂單數、會員等級與到期日（新站 YS CART 3.0.7 起帶進會員資料，見 YSCwciMemberTier）。
            'member' => YSCwciSourceFields::member($userId, $meta, $tierKeys, $expiryKeys),
        ];
    }

    private function metaAddress(int $userId, string $prefix): array
    {
        return [
            'first_name' => (string)get_user_meta($userId, "{$prefix}_first_name", true),
            'last_name' => (string)get_user_meta($userId, "{$prefix}_last_name", true),
            'company' => (string)get_user_meta($userId, "{$prefix}_company", true),
            'address_1' => (string)get_user_meta($userId, "{$prefix}_address_1", true),
            'address_2' => (string)get_user_meta($userId, "{$prefix}_address_2", true),
            'city' => (string)get_user_meta($userId, "{$prefix}_city", true),
            'state' => (string)get_user_meta($userId, "{$prefix}_state", true),
            'postcode' => (string)get_user_meta($userId, "{$prefix}_postcode", true),
            'country' => (string)get_user_meta($userId, "{$prefix}_country", true),
            'email' => $prefix === 'billing' ? (string)get_user_meta($userId, 'billing_email', true) : '',
            'phone' => (string)get_user_meta($userId, $prefix === 'billing' ? 'billing_phone' : 'shipping_phone', true),
        ];
    }
}
