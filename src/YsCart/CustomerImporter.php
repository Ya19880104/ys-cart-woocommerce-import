<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Database\MapRepository;
use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
use YangSheep\YsCartWooImport\Database\YSCwciOtherSource;
use YangSheep\YsCartWooImport\Packages\PackageReader;

final class CustomerImporter
{
    private const YS_CUSTOMER = '\YangSheep\Ecommerce\Models\YSCustomer';

    /** 本類別自己丟的原因（不含任何客戶資料）；其他訊息（WordPress、其他外掛、資料庫）一律換成固定原因。 */
    private const SAFE_REASONS = [
        'Customer email is missing or invalid.',
        'Unable to create YS CART customer.',
        'Unable to update YS CART customer.',
        // 這次匯入才建的帳號，核心不收會員資料（報告不說「資料維持原樣」：這位會員是剛建的）。
        'Unable to fill new YS CART customer.',
        'Unable to create WordPress user for imported customer.',
        // MapRepository::WRITE_FAILED：客戶建好了、對應表沒寫進去（下次匯入照 Email 找回同一位）。
        'map_write_failed',
    ];
    private const FALLBACK_REASON = 'Unable to import customer.';

    /** 這一批的欄位計數（客戶匯入時才有；訂單匯入順便建客戶時不計）。 */
    private ?YSCwciFieldReport $fields = null;

    /** 補上生日後照常發今年的生日禮（工作選項 issue_birthday_gift；預設不補發，見 YSCwciBirthday）。 */
    private bool $issueBirthdayGift = false;

    /**
     * 保留新站改過的地址（工作選項 keep_new_site_address，預設不勾）。不勾：既有會員「更新」時帳單、收件地址照舊站寫
     * （台灣地址的縣市、鄉鎮放到對的欄位）；勾選：新站改過的不覆寫，只把放錯欄的縣市、鄉鎮換到對的欄位（guardAddresses()）。
     */
    private bool $keepNewSiteAddress = false;

    /** 店家確定要另外匯入第二個來源（工作選項 allow_other_source）：這時才查會員是哪個來源先匯的。 */
    private bool $otherSources = false;

    private static function safeReason(Throwable $e): string
    {
        return in_array($e->getMessage(), self::SAFE_REASONS, true) ? $e->getMessage() : self::FALLBACK_REASON;
    }

    public function importBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        if (!class_exists(self::YS_CUSTOMER)) {
            return ['done' => true, 'message' => 'YS CART customer model is not available.'];
        }

        $filePath = (string)($options['file_path'] ?? '');
        if ($filePath === '') {
            return ['done' => true, 'message' => 'No package path provided.'];
        }

        $offset = (int)($cursor['offset'] ?? 0);
        $processed = 0;
        $success = 0;
        $fingerprint = (string)($options['source_fingerprint'] ?? '');
        $limit = max(1, (int)($limits['max_rows'] ?? 50));
        $mode = (string)($options['mode'] ?? 'update'); // v0.7.0
        $this->issueBirthdayGift = ($options['issue_birthday_gift'] ?? false) === true;
        $this->keepNewSiteAddress = ($options['keep_new_site_address'] ?? false) === true;
        $this->otherSources = ($options['allow_other_source'] ?? false) === true;
        $this->fields = new YSCwciFieldReport();

        // 首批時用 manifest 計數設定進度條分母。
        if ($offset === 0) {
            try {
                $manifest = (new PackageReader())->readManifest($filePath);
                $total = (int)($manifest['entities']['customers'] ?? 0);
                if ($total > 0) {
                    (new JobRepository())->updateProgress($jobId, ['total_count' => $total]);
                }
            } catch (Throwable $e) {
                // manifest 缺失不阻擋匯入。
            }
        }

        foreach ((new PackageReader())->streamJsonLines($filePath, 'customers.jsonl') as $index => $record) {
            if ($index < $offset) {
                continue;
            }

            if ($processed >= $limit) {
                break;
            }

            $processed++;
            try {
                $customerId = $this->importCustomerRecord($jobId, $fingerprint, $record, $mode);
                if ($customerId > 0) {
                    $success++;
                }
            } catch (Throwable $e) {
                // 例外訊息與整筆客戶資料都可能帶個資（email、姓名、電話、地址）：報告只留來源編號與固定原因。
                (new ErrorRepository())->record($jobId, 'customer', (string)($record['source_id'] ?? ''), self::safeReason($e), []);
            }
        }

        $newOffset = $offset + $processed;
        $done = $processed < $limit;
        $fields = $this->fields->mergedWith($cursor);
        $lists = $this->fields->listsWith($cursor);
        $repo = new JobRepository();
        $repo->updateProgressAndCursor($jobId, [
            'processed_count' => $newOffset,
            'success_count' => ((int)($cursor['success'] ?? 0)) + $success,
            'error_count' => ((int)($cursor['errors'] ?? 0)) + ($processed - $success),
        ], [
            'offset' => $newOffset,
            'success' => ((int)($cursor['success'] ?? 0)) + $success,
            'errors' => ((int)($cursor['errors'] ?? 0)) + ($processed - $success),
            YSCwciFieldReport::CURSOR_KEY => $fields,
        ] + ($lists !== [] ? [YSCwciFieldReport::LIST_KEY => $lists] : []));
        if ($done) {
            YSCwciFieldReport::flush($jobId, $fields, array_merge(
                YSCwciBirthday::giftNotes($fields['birthday'] ?? [], $this->issueBirthdayGift),
                YSCwciMemberTier::notes($fields['member_tier'] ?? []),
                [YSCwciFieldReport::NOT_THIS_ROUND]
            ));
            YSCwciFieldReport::flushLists($jobId, $lists);
        }

        return ['done' => $done, 'processed' => $processed, 'success' => $success];
    }

    /**
     * @param string $mode v0.7.0：'skip'＝既有客戶（email 已存在）不更新欄位，只補空白的生日與還沒帶到的密碼；預設 'update' 照舊。
     */
    public function importCustomerRecord(int $jobId, string $fingerprint, array $record, string $mode = 'update'): int
    {
        $email = strtolower(trim((string)($record['email'] ?? '')));
        if ($email === '' || !is_email($email)) {
            throw new \RuntimeException('Customer email is missing or invalid.');
        }

        // v0.7.0 mode=skip 判定「既有」：email 已對應 WP user（匯入前就存在或先前匯過）。
        $existedBefore = (bool) email_exists($email);
        $sourceId = (string)($record['source_id'] ?? $email);
        [$lastUser, $lastEmail] = $this->previousAccount($fingerprint, $sourceId);

        $userId = $this->ensureUser($email, isset($record['display_name']) ? CustomerMapper::displayName($record) : '', (string)($record['login'] ?? ''), $fingerprint);
        // 上次匯入對到的帳號跟這次不同、Email 也換了：舊站換過 Email，新站照新的 Email 另建（或對到）帳號。報告只列舊站會員編號。
        if ($lastUser > 0 && $lastUser !== $userId && $lastEmail !== '' && $lastEmail !== $email) {
            $this->fields?->listId('customer_email_changed', '會員 ' . $sourceId);
        }
        // 帳號一建好就帶密碼：後面的步驟失敗，也不會留下一個沒有舊密碼的帳號。
        $this->fields?->add('password', YSCwciPasswordImport::bring($userId, $record['user_pass'] ?? null, $fingerprint, $mode));
        $class = self::YS_CUSTOMER;
        $customerId = $this->ensureYsCustomerForUser($userId, $record);

        if (!$customerId) {
            throw new \RuntimeException('Unable to create YS CART customer.');
        }

        // 站上有兩個來源、同一個 Email 的會員是另一個來源先匯的：同一位會員，只補空白的，不用這個來源的資料蓋過去。
        $shared = $this->otherSources && $existedBefore ? YSCwciOtherSource::customerRows($fingerprint, (int)$customerId) : [];
        if ($shared !== []) {
            $mode = 'skip';
            $this->fields?->listId('customer_other_source', '會員 ' . $sourceId);
        }

        $previous = $this->previousDigests($fingerprint, $sourceId);
        $write = !('skip' === $mode && $existedBefore);
        $data = CustomerMapper::mapCustomer($record, $userId);
        $digests = $previous;
        if ($write) {
            [$data, $digests] = $this->guardAddresses($sourceId, (int)$customerId, $record, $userId, $data, $previous, $existedBefore);
        }
        // 既有會員「更新」：寫入前讀新站現在的資料（留一份快照），寫完列出換成舊站內容的欄位（只列編號與欄位名）。
        $before = $write && $existedBefore && method_exists($class, 'find') ? $class::find((int)$customerId) : null;
        $before = is_object($before) ? get_object_vars($before) : null;
        // 核心沒寫進去回 false（例如會員身分保護擋下）：這一筆算失敗，不當作已匯入。
        if (method_exists($class, 'update') && $write && $class::update((int)$customerId, $data) === false) {
            throw new \RuntimeException($existedBefore ? 'Unable to update YS CART customer.' : 'Unable to fill new YS CART customer.');
        }
        if ($write) {
            $this->noteTaiwan($sourceId, $record);
        }
        // 只補空白的生日，所以「忽略已匯入」也補：不必為了生日覆蓋會員在新站改過的電話、地址。
        $birthday = YSCwciBirthday::fill((int)$customerId, YSCwciBirthday::value($record), $this->issueBirthdayGift);
        $this->fields?->add('birthday', $birthday);
        // 晚於今天、算起來（匯入當天）未滿 MIN_BIRTHDAY_AGE 歲的沒寫進會員資料：列出舊站會員編號讓店家看（不寫日期）。
        if (in_array($birthday, YSCwciBirthday::LISTED, true)) {
            $this->fields?->listId('birthday_young_member', '會員 ' . $sourceId);
        }
        // 0.9.2：累積消費、訂單數、會員等級與到期日交給核心（3.0.7 起）；「忽略已匯入」只補還沒帶過的（見 YSCwciMemberTier）。
        // 等級帶到了沒有記在對應表（member_tier＝settled，每次有送等級就照那次的結果重記），「忽略已匯入」才補得到之前沒帶到的等級。
        $member = YSCwciMemberTier::bring((int)$customerId, $record, $mode, $existedBefore,
            $this->previousTierSettled($fingerprint, $sourceId) || array_filter($shared, [self::class, 'tierSettled']) !== []);
        $this->fields?->add('member_tier', $member['code']);
        foreach ($member['lists'] as $list) {
            $this->fields?->listId($list, '會員 ' . $sourceId);
        }
        // 註冊日與帳號的名字、姓氏：只寫匯入新建的帳號，兩種模式都做（見 YSCwciAccountFacts）。
        $facts = YSCwciAccountFacts::bring($userId, (int)$customerId, $record, $fingerprint, $mode);
        foreach ($facts as $field => $code) {
            $this->fields?->add($field, $code);
        }
        $restored = $before !== null ? self::restoredLabels($data, $before) : [];
        if ($write && $existedBefore && $facts['account_name'] === 'imported') {
            $restored[] = '帳號姓名';
        }
        if ($restored !== []) {
            $this->fields?->listId('customer_restored', '會員 ' . $sourceId . '：' . implode('、', $restored));
        }
        // 舊站的角色：只給同一來源匯入新建的帳號，新站有、權限不超過一般顧客的才加（見 YSCwciCustomerRoles）。
        $roles = YSCwciCustomerRoles::bring($userId, $record, $fingerprint);
        $this->fields?->add('customer_role', $roles['code']);
        foreach ($roles['not_brought'] as $role => $why) {
            $this->fields?->listId('role_' . $why, $role . ' #' . $sourceId);
        }

        (new MapRepository())->upsert(
            $jobId,
            $fingerprint,
            'customer',
            $sourceId,
            (int)$customerId,
            'ys_customer',
            ['user_id' => $userId, 'email' => $email] + ($digests !== [] ? ['address' => $digests] : [])
                + ($member['settled'] ? ['member_tier' => self::TIER_SETTLED] : [])
        );

        return (int)$customerId;
    }

    /** 對應表 extra 的 member_tier：舊站的會員等級已經帶到（寫了，或新站自己的等級照規則保留）。 */
    private const TIER_SETTLED = 'settled';

    /** 上次匯入有沒有把等級帶到（對應表記著的）；沒有或讀不到回 false（「忽略已匯入」會再送一次等級，核心重跑結果相同）。 */
    private function previousTierSettled(string $fingerprint, string $sourceId): bool
    {
        try {
            $row = (new MapRepository())->findLegacy($fingerprint, 'customer', $sourceId);
        } catch (Throwable $e) {
            unset($e);
            return false;
        }

        return is_object($row) && self::tierSettled($row);
    }

    /** 對應表的這一列記著等級已經帶到。 */
    private static function tierSettled(object $row): bool
    {
        $extra = json_decode((string)($row->extra_json ?? ''), true);

        return is_array($extra) && ($extra['member_tier'] ?? null) === self::TIER_SETTLED;
    }

    /**
     * 會員「更新」時，新站原本有內容、跟這次要寫的（舊站的）不同、被換成舊站內容的欄位名稱（報告用，不回任何值）。
     * 新站原本空白、這次補上的不算。只比這次真的要寫的欄位：勾「保留新站改過的地址」保留的那一組不在 $data 裡，不算。
     * 帳單、收件各算一項。新站改過的和舊站在上次匯入之後改過的分不出來，都算。前後空白、換行寫法不算。
     *
     * @param array<string, mixed> $data   這次要寫進會員資料的欄位
     * @param array<string, mixed> $before 寫入前新站的會員資料
     * @return list<string>
     */
    private static function restoredLabels(array $data, array $before): array
    {
        $text = static fn (mixed $value): string => is_scalar($value) ? trim(str_replace("\r\n", "\n", (string)$value)) : '';
        $replaced = static fn (string $field, mixed $value): bool => $text($before[$field] ?? null) !== '' && $text($value) !== $text($before[$field] ?? null);
        $out = [];
        foreach (['display_name' => '名稱', 'phone' => '電話', 'country' => '國家'] as $field => $label) {
            if (array_key_exists($field, $data) && $replaced($field, $data[$field])) {
                $out[] = $label;
            }
        }
        foreach (['billing' => '帳單資料', 'shipping' => '收件資料'] as $prefix => $label) {
            foreach ($data as $field => $value) {
                if (is_string($field) && str_starts_with($field, $prefix . '_') && $replaced($field, $value)) {
                    $out[] = $label;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * 對應表記著的上次匯入對到的帳號與 Email（[帳號編號, 小寫 Email]）；沒有或讀不到回 [0, '']。只拿來比對，不寫進報告。
     *
     * @return array{0: int, 1: string}
     */
    private function previousAccount(string $fingerprint, string $sourceId): array
    {
        try {
            $row = (new MapRepository())->findLegacy($fingerprint, 'customer', $sourceId);
        } catch (Throwable $e) {
            unset($e);
            return [0, ''];
        }
        $extra = is_object($row) ? json_decode((string)($row->extra_json ?? ''), true) : null;

        return is_array($extra) ? [max(0, (int)($extra['user_id'] ?? 0)), strtolower(trim(is_string($extra['email'] ?? null) ? $extra['email'] : ''))] : [0, ''];
    }

    /**
     * 對應表記著的上次匯入寫的地址摘要（billing、shipping），沒有回空陣列。
     *
     * @return array<string, string>
     */
    private function previousDigests(string $fingerprint, string $sourceId): array
    {
        try {
            $row = (new MapRepository())->findLegacy($fingerprint, 'customer', $sourceId);
        } catch (Throwable $e) {
            unset($e);
            return [];
        }
        $extra = is_object($row) ? json_decode((string)($row->extra_json ?? ''), true) : null;
        $address = is_array($extra) && is_array($extra['address'] ?? null) ? $extra['address'] : [];

        return array_filter(array_intersect_key($address, ['billing' => 1, 'shipping' => 1]),
            static fn (mixed $digest): bool => is_string($digest) && preg_match('/^[0-9a-f]{64}\z/', $digest) === 1);
    }

    /**
     * 帳單、收件地址：預設整組照這次寫（舊站為準）。勾了「保留新站改過的地址」時，既有會員的新站改過的不覆寫
     * （YSCwciTaiwanAddress::repair()），其他照這次寫；新建的會員（匯入前沒有這個 Email）整組照寫。
     * 保留的那一組，姓名、電話也不覆寫；帳單那組保留時，會員電話與國家（照帳單寫的）一起保留。
     * 回 [要寫的欄位, 這次寫完後每組的摘要]。摘要只記寫進去的是套件內容的（照這次寫的、imported、fixed、updated）：
     * 只換欄位（columns_fixed）寫進去的是新站自己的內容，記了下次會被當成匯入寫的而覆寫。
     *
     * @param array<string, mixed>  $data     CustomerMapper::mapCustomer() 的結果
     * @param array<string, string> $previous 對應表記著的摘要
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function guardAddresses(string $sourceId, int $customerId, array $record, int $userId, array $data, array $previous, bool $existed): array
    {
        $class = self::YS_CUSTOMER;
        $guard = $existed && $this->keepNewSiteAddress;
        $row = $guard && method_exists($class, 'find') ? $class::find($customerId) : null;
        $legacy = $guard ? CustomerMapper::mapCustomer($record, $userId, false) : [];
        $digests = $previous;
        foreach (['billing', 'shipping'] as $prefix) {
            $group = static function (array|object|null $set) use ($prefix): array {
                $out = [];
                foreach (YSCwciTaiwanAddress::FIELDS as $field) {
                    $value = is_array($set) ? ($set[$prefix . '_' . $field] ?? '') : (is_object($set) ? ($set->{$prefix . '_' . $field} ?? '') : '');
                    $out[$field] = is_scalar($value) ? (string)$value : '';
                }
                return $out;
            };
            $new = $group($data);
            if (!$guard) {
                $digests[$prefix] = YSCwciTaiwanAddress::digest($new);
                continue;
            }
            $repair = is_object($row)
                ? YSCwciTaiwanAddress::repair($group($row), $new, $group($legacy), (string)($previous[$prefix] ?? ''))
                : ['code' => 'kept_existing', 'write' => null];
            $this->fields?->add('address_repair', $repair['code']);
            if (in_array($repair['code'], YSCwciTaiwanAddress::KEPT_CODES, true)) {
                $this->fields?->listId('address_kept_customer', $sourceId);
            }
            foreach (YSCwciTaiwanAddress::FIELDS as $field) {
                unset($data[$prefix . '_' . $field]);
            }
            if (in_array($repair['code'], YSCwciTaiwanAddress::KEPT_CODES, true)) {
                // 這組地址保留新站的：同一組的姓名、電話也保留，不會變成「舊站的收件人＋新站的地址」。
                // 會員電話、國家是照帳單那組寫的，帳單保留時一起保留。
                foreach (YSCwciTaiwanAddress::CONTACT_FIELDS as $field) {
                    unset($data[$prefix . '_' . $field]);
                }
                if ($prefix === 'billing') {
                    unset($data['phone'], $data['country']);
                }
            }
            if ($repair['write'] !== null) {
                foreach ($repair['write'] as $field => $value) {
                    $data[$prefix . '_' . $field] = $value;
                }
                if ($repair['code'] !== 'columns_fixed') {
                    $digests[$prefix] = YSCwciTaiwanAddress::digest($repair['write']);
                }
            } elseif ($repair['code'] === 'unchanged') {
                $digests[$prefix] = YSCwciTaiwanAddress::digest($new);
            }
        }

        return [$data, $digests];
    }

    /** 台灣地址轉換的結果記進欄位摘要；沒轉的、鄉鎮市區讀不到的列出舊站會員編號（不寫地址內容）。 */
    private function noteTaiwan(string $sourceId, array $record): void
    {
        foreach (['billing', 'shipping'] as $prefix) {
            if ($this->fields === null || !is_array($record[$prefix] ?? null)) {
                continue;
            }
            $result = OrderMapper::addressCode($record[$prefix]);
            $code = $result['code'];
            $this->fields->add('tw_' . $prefix . '_address', $code);
            if (in_array($code, ['left_as_is', 'address_not_split'], true)) {
                $this->fields?->listId('tw_not_converted_customer', $sourceId);
            }
            if ($result['reason'] === 'district_missing') {
                $this->fields?->listId('tw_district_missing_customer', $sourceId);
            }
        }
    }

    private function ensureYsCustomerForUser(int $userId, array $record): int
    {
        $class = self::YS_CUSTOMER;

        if (user_can($userId, 'manage_options')) {
            $this->removeRestrictedRoleFromPrivilegedUser($userId);

            $existing = method_exists($class, 'find_by_user_id') ? $class::find_by_user_id($userId) : null;
            if ($existing) {
                return (int)$existing->id;
            }

            $existingByEmail = method_exists($class, 'find_by_email')
                ? $class::find_by_email(strtolower((string)($record['email'] ?? '')))
                : null;
            if ($existingByEmail) {
                return (int)$existingByEmail->id;
            }

            $data = CustomerMapper::mapCustomer($record, $userId);
            if (method_exists($class, 'generate_member_no')) {
                $data['member_no'] = $class::generate_member_no();
            }

            return (int)$class::create($data);
        }

        return (int)$class::convert_wp_user($userId);
    }

    private function removeRestrictedRoleFromPrivilegedUser(int $userId): void
    {
        if (!user_can($userId, 'manage_options')) {
            return;
        }

        $user = get_user_by('id', $userId);
        if ($user instanceof \WP_User && in_array('ys_ec_customer', (array)$user->roles, true)) {
            $user->remove_role('ys_ec_customer');
        }
    }

    /**
     * 訂單的買家：新站有這個 Email 的會員就用它，沒有就照訂單建一位訪客會員（對應表記 email:<Email>）。
     *
     * @param array<string, mixed> $source 訂單的 Woo 帳單地址，原樣（first_name、address_1…；這裡只對應一次）
     * @param string $orderCreatedAt 訂單時間（ATOM）：這裡新建的訪客帳號用它當註冊日（只往前移）
     * @param bool $repair 訂單「覆蓋已匯入」：舊版從訂單建、姓名與地址留空的訪客會員照這張補上（見 fillGuest()）
     * @return array{customer_id: int, user_id: int, repair?: list<string>} repair：filled、kept、not_written（訂單匯入列清單用）
     */
    public function ensureCustomerForEmail(int $jobId, string $fingerprint, string $email, array $source = [], string $orderCreatedAt = '', bool $repair = false): array
    {
        $class = self::YS_CUSTOMER;
        $record = self::guestRecord($email, $source, $orderCreatedAt);
        $existing = method_exists($class, 'find_by_email') ? $class::find_by_email($email) : null;
        if ($existing) {
            return ['customer_id' => (int)$existing->id, 'user_id' => (int)$existing->user_id]
                + ($repair ? ['repair' => $this->fillGuest($fingerprint, $existing, $record)] : []);
        }

        $customerId = $this->importCustomerRecord($jobId, $fingerprint, $record);
        $customer = method_exists($class, 'find_by_email') ? $class::find_by_email($email) : null;

        return [
            'customer_id' => $customerId,
            'user_id' => $customer ? (int)$customer->user_id : (int)email_exists($email),
        ];
    }

    /**
     * 訂單建的訪客會員的匯入紀錄：帳單、收件都放訂單的 Woo 帳單地址（原樣，對應在 CustomerMapper::mapCustomer() 做一次）。
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private static function guestRecord(string $email, array $source, string $orderCreatedAt): array
    {
        return [
            'source_id' => 'email:' . $email,
            'email' => $email,
            // 有帳單地址時用買家姓名（可能是空的），沒有就用 Email。
            'display_name' => $source !== [] ? YSCwciPersonName::join((string)($source['first_name'] ?? ''), (string)($source['last_name'] ?? '')) : $email,
            'billing' => $source,
            'shipping' => $source,
            'registered_at' => $orderCreatedAt,
            'registered_from' => YSCwciAccountFacts::FROM_ORDER,
        ];
    }

    /**
     * 舊版從訂單建的訪客會員：帳單地址被對應兩次，帳單、收件的姓名與地址兩行寫成空白，其他欄位照 Woo 的放法。
     * 只看這個來源的訂單匯入建的那一位（對應表的 email:<Email> 指到它）。每組（姓名、電話、地址七欄）：
     * 還是舊版從這張訂單寫的樣子就照這張重寫（台灣地址換成新站的放法）；和這次一樣的不寫；
     * 其他（新站改過，或是從同一位買家的別張訂單建的）不動，姓名或地址還空著的回 kept 讓訂單匯入列出來。
     *
     * @param array<string, mixed> $record guestRecord()
     * @return list<string> filled（補上了）、kept（還空著、沒有補）、not_written（核心沒寫進去）
     */
    private function fillGuest(string $fingerprint, object $existing, array $record): array
    {
        try {
            $map = (new MapRepository())->findLegacy($fingerprint, 'customer', (string)$record['source_id']);
        } catch (Throwable $e) {
            unset($e);
            return [];
        }
        if (!is_object($map) || (int)($map->target_id ?? 0) !== (int)$existing->id) {
            return [];
        }
        $userId = (int)$existing->user_id;
        $new = CustomerMapper::mapCustomer($record, $userId);
        $source = is_array($record['billing'] ?? null) ? $record['billing'] : [];
        $twice = $source !== [] ? OrderMapper::mapAddress($source, false) : [];
        $old = CustomerMapper::mapCustomer(['billing' => $twice, 'shipping' => $twice] + $record, $userId, false);
        $codes = [];
        $write = [];
        foreach (['billing', 'shipping'] as $prefix) {
            $keys = array_map(static fn (string $field): string => $prefix . '_' . $field, ['name', 'phone', ...YSCwciTaiwanAddress::FIELDS]);
            $pick = static function (array|object $set) use ($keys): array {
                $out = [];
                foreach ($keys as $key) {
                    $value = is_array($set) ? ($set[$key] ?? '') : ($set->{$key} ?? '');
                    $out[$key] = is_scalar($value) ? (string)$value : '';
                }
                return $out;
            };
            $current = $pick($existing);
            if ($current === $pick($new)) {
                continue;
            }
            if ($current === $pick($old)) {
                $write += $pick($new);
                continue;
            }
            if ($current[$prefix . '_name'] === '' || $current[$prefix . '_address'] === '') {
                $codes[] = 'kept';
            }
        }
        if ($write !== []) {
            $class = self::YS_CUSTOMER;
            array_unshift($codes, method_exists($class, 'update') && $class::update((int)$existing->id, $write) !== false ? 'filled' : 'not_written');
        }

        return array_values(array_unique($codes));
    }

    private function ensureUser(string $email, string $displayName, string $login, string $fingerprint): int
    {
        $userId = email_exists($email);
        if ($userId) {
            return (int)$userId;
        }

        $baseLogin = sanitize_user($login !== '' ? $login : strstr($email, '@', true));
        if ($baseLogin === '') {
            $baseLogin = 'ys-wc-imported';
        }

        $lastError = null;
        $suffix = 0;
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $candidate = $this->loginCandidate($baseLogin, $suffix);
            while (username_exists($candidate)) {
                $suffix++;
                $candidate = $this->loginCandidate($baseLogin, $suffix);
            }

            try {
                $userId = wp_insert_user([
                    'user_login' => $candidate,
                    'user_email' => $email,
                    'display_name' => $displayName !== '' ? $displayName : $email,
                    'user_pass' => wp_generate_password(32, true, true),
                    'role' => get_role('customer') ? 'customer' : 'subscriber',
                ]);
            } catch (Throwable $e) {
                // 其他外掛在註冊掛點丟例外時，帳號已經建好：照樣留記號，再匯一次才補得上密碼。
                $created = get_user_by('email', $email);
                if (is_object($created) && (string)($created->user_login ?? '') === $candidate) {
                    YSCwciPasswordImport::markCreated((int)$created->ID, $fingerprint);
                }
                throw $e;
            }

            if (!is_wp_error($userId)) {
                YSCwciPasswordImport::markCreated((int)$userId, $fingerprint);
                return (int)$userId;
            }

            $lastError = $userId;
            $existingByEmail = email_exists($email);
            if ($existingByEmail) {
                return (int)$existingByEmail;
            }

            $code = method_exists($userId, 'get_error_code') ? (string)$userId->get_error_code() : '';
            $message = method_exists($userId, 'get_error_message') ? (string)$userId->get_error_message() : '';
            if (!in_array($code, ['existing_user_login', 'existing_user_email'], true)
                && stripos($message, 'user') === false
                && strpos($message, '使用者') === false
                && strpos($message, '電子郵件') === false) {
                break;
            }

            $suffix++;
        }

        $message = $lastError && method_exists($lastError, 'get_error_message')
            ? (string)$lastError->get_error_message()
            : 'Unable to create WordPress user for imported customer.';
        throw new \RuntimeException($message);
    }

    private function loginCandidate(string $baseLogin, int $suffix): string
    {
        $suffixText = $suffix > 0 ? '-' . $suffix : '';
        $maxBaseLength = max(1, 60 - strlen($suffixText));
        return substr($baseLogin, 0, $maxBaseLength) . $suffixText;
    }
}
