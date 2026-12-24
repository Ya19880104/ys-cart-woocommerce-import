<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Packages\PackageWriter;
use YangSheep\YsCartWooImport\YsCart\YSCwciPlainName;

/**
 * 匯出 WooCommerce 優惠券（coupons.jsonl）。
 *
 * 只匯出舊站現在還能用的券：已發佈、沒過期、不在匯出選項 exclude_codes 裡；同一個代碼有幾張時，
 * 只匯出 WooCommerce 結帳時依代碼真的會套用的那一張（直接問 wc_get_coupon_id_by_code()），其他張不匯出。
 * 沒匯出的每一張都在報告記 coupon_skipped:<原因>（券的編號，重複代碼另記會套用的那張編號；不記代碼）。
 *
 * 每張券帶 Woo 的標準條件、每人使用紀錄（用過的會員編號換成當時的 Email，讓新站照 Email 對到會員）、
 * 由條件整理出的 conditions 清單，和其他外掛存在券上的 meta（例如自動套用、限角色、首購），新站對照核心欄位時用
 * （對照表見 README「匯出欄位對到 YS CART 核心 3.0.7 的優惠券」）。限定角色另外整理成 customer_roles、members_only。
 * 指定商品與排除商品另帶 product_refs、excluded_product_refs（每個編號在舊站是什麼，見 YSCwciProductRefs），
 * 有指定或排除商品的券在報告記一列 coupon_product_refs（券的編號與這兩份清單，不記代碼）。
 * 第二次同步再匯出一次，切換前新增的券與使用次數會一起帶上。
 */
final class YSCwciCouponExporter
{
    public const FILE = 'coupons.jsonl';

    /** WooCommerce 自己的券欄位（已經整理成標準欄位）與 WordPress 編輯紀錄，不放進 meta。 */
    private const STANDARD_META = [
        'discount_type', 'coupon_amount', 'individual_use', 'product_ids', 'exclude_product_ids', 'usage_limit',
        'usage_limit_per_user', 'limit_usage_to_x_items', 'usage_count', 'date_expires', 'expiry_date', 'free_shipping',
        'product_categories', 'exclude_product_categories', 'exclude_sale_items', 'minimum_amount', 'maximum_amount',
        'customer_email', '_used_by', '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date',
    ];

    /** 常見外掛在券上存「自動套用」與「無聲套用」的 meta（值是 yes）。 */
    public const AUTO_APPLY_META = ['_wjecf_is_auto_coupon', 'wc_sc_auto_apply_coupon'];
    public const SILENT_META = ['_wjecf_apply_silently'];
    /** 常見外掛在券上存「限定會員角色」的 meta（角色代稱的清單，或用逗號隔開的字串）。 */
    public const ROLE_META = ['_wjecf_customer_roles'];

    /**
     * WooCommerce 自己的暫時用量（結帳途中先占的次數：_maybe_used_by_<時間>_<亂碼> 的值是會員編號或 Email、_coupon_held_<時間>_<亂碼>）：
     * 不是券的設定，已用次數與用過的人照 usage_count、_used_by，不帶。
     */
    private const HELD_META = '/^_(maybe_used_by|coupon_held)_/';

    /** 單一 meta 值超過這個長度不帶（記 too_long）。 */
    private const META_MAX = 2000;
    /** 鍵名像金鑰、token、密碼的 meta 一律不帶。 */
    private const SECRET_KEY = '/token|secret|passw|api[_-]?key|private[_-]?key|signature/i';

    private ?YSCwciProductRefs $productRefs = null;

    public function __construct(private ?int $now = null)
    {
    }

    private function refs(): YSCwciProductRefs
    {
        return $this->productRefs ??= new YSCwciProductRefs();
    }

    public function exportBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        if (!class_exists('\WC_Coupon') || !function_exists('wc_get_coupon_id_by_code')) {
            return ['done' => true, 'message' => 'WooCommerce coupons are not available.'];
        }

        $page = max(1, (int)($cursor['page'] ?? 1));
        $limit = max(1, min(100, (int)($limits['max_rows'] ?? 50)));
        $packageId = (string)($options['package_id'] ?? '');
        // post_status any：草稿、待審、私密、排程也讀出來，才能在報告寫不匯出的原因（垃圾桶不讀）。
        $ids = get_posts([
            'post_type' => 'shop_coupon',
            'post_status' => 'any',
            'no_found_rows' => true,
            'fields' => 'ids',
            'posts_per_page' => $limit,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'ASC',
            'suppress_filters' => true,
        ]);
        $ids = is_array($ids) ? array_values(array_map('intval', $ids)) : [];

        $writer = new PackageWriter();
        $errors = new ErrorRepository();
        $exported = 0;
        foreach ($ids as $id) {
            $coupon = new \WC_Coupon($id);
            $skip = $this->skipReason($coupon, $options);
            if ($skip !== null) {
                $errors->record($jobId, 'coupon', (string)$id, 'coupon_skipped:' . $skip['code'], $skip['context']);
                continue;
            }
            $record = $this->serializeCoupon($coupon, $options);
            $writer->appendJsonLine($packageId, self::FILE, $record);
            $exported++;
            // 指定商品（含排除）在舊站是什麼，寫進報告：新站匯入時照這個對商品與規格，對不到的店家先看得到。
            $refs = array_filter(['products' => $record['product_refs'], 'excluded_products' => $record['excluded_product_refs']]);
            if ($refs !== []) {
                $errors->record($jobId, 'coupon', (string)$id, 'coupon_product_refs', $refs);
            }
            // 限定的角色有認不得的代號：報告列出這張券與那些代號（匯入時這張券建成停用）。
            if ($record['customer_roles_unreadable'] !== []) {
                $errors->record($jobId, 'coupon', (string)$id, 'coupon_roles_unreadable', ['roles' => $record['customer_roles_unreadable']]);
            }
        }

        $processed = count($ids);
        (new JobRepository())->updateProgressAndCursor($jobId, [
            'processed_count' => ((int)($cursor['processed'] ?? 0)) + $processed,
            'success_count' => ((int)($cursor['success'] ?? 0)) + $exported,
        ], [
            'page' => $page + 1,
            'processed' => ((int)($cursor['processed'] ?? 0)) + $processed,
            'success' => ((int)($cursor['success'] ?? 0)) + $exported,
        ]);

        return ['done' => $processed < $limit, 'processed' => $processed];
    }

    /**
     * 不匯出的原因：not_published（草稿、待審、私密、排程）、expired（到期日已過）、excluded_by_option（列在 exclude_codes）、
     * duplicate_code_not_applied（同代碼有別張，結帳會套用的是 applied_coupon_id 那張）。要匯出回 null。
     *
     * @return array{code: string, context: array<string, int>}|null
     */
    public function skipReason(object $coupon, array $options): ?array
    {
        $id = (int)$coupon->get_id();
        if ((string)get_post_status($id) !== 'publish') {
            return ['code' => 'not_published', 'context' => []];
        }
        // 和 WooCommerce 套用時的判斷相同：現在晚於到期時間才算過期。
        $expires = $coupon->get_date_expires();
        if (is_object($expires) && method_exists($expires, 'getTimestamp') && ($this->now ?? time()) > (int)$expires->getTimestamp()) {
            return ['code' => 'expired', 'context' => []];
        }
        $code = self::codeKey((string)$coupon->get_code());
        $excluded = array_map(static fn (string $c): string => self::codeKey($c), is_array($options['exclude_codes'] ?? null) ? $options['exclude_codes'] : []);
        if (in_array($code, $excluded, true)) {
            return ['code' => 'excluded_by_option', 'context' => []];
        }
        $applied = (int)wc_get_coupon_id_by_code((string)$coupon->get_code());
        if ($applied !== $id) {
            return ['code' => 'duplicate_code_not_applied', 'context' => ['applied_coupon_id' => $applied]];
        }

        return null;
    }

    public function serializeCoupon(object $coupon, array $options = []): array
    {
        $id = (int)$coupon->get_id();
        $meta = $this->meta($id);
        $autoIds = array_map('intval', is_array($options['auto_apply_ids'] ?? null) ? $options['auto_apply_ids'] : []);
        $autoSource = in_array($id, $autoIds, true) ? 'option' : self::flagSource($meta, self::AUTO_APPLY_META);
        $silentSource = self::flagSource($meta, self::SILENT_META);
        // 角色清單照完整的值讀：清單長過 META_MAX 時 meta 那一筆記 too_long，角色仍然全部列出。
        [$roles, $unreadableRoles] = self::roles($this->meta($id, false));
        $amount = (string)$coupon->get_amount();
        $record = [
            'source_id' => (string)$id,
            'code' => (string)$coupon->get_code(),
            // 說明去掉 HTML（不解實體，匯入端解一次）。
            'description' => YSCwciPlainName::clean((string)$coupon->get_description(), $kept, false),
            'discount_type' => (string)$coupon->get_discount_type(),
            'amount' => $amount,
            'free_shipping' => (bool)$coupon->get_free_shipping(),
            'date_created' => self::date($coupon->get_date_created()),
            'date_expires' => self::date($coupon->get_date_expires()),
            'usage_count' => (int)$coupon->get_usage_count(),
            'usage_limit' => (int)$coupon->get_usage_limit(),
            'usage_limit_per_user' => (int)$coupon->get_usage_limit_per_user(),
            'limit_usage_to_x_items' => $coupon->get_limit_usage_to_x_items() === null ? null : (int)$coupon->get_limit_usage_to_x_items(),
            'individual_use' => (bool)$coupon->get_individual_use(),
            'exclude_sale_items' => (bool)$coupon->get_exclude_sale_items(),
            'product_ids' => self::ids($coupon->get_product_ids()),
            'excluded_product_ids' => self::ids($coupon->get_excluded_product_ids()),
            // 每個指定商品在舊站是商品、規格（附母商品）、沒匯出（附原因）還是已經沒有（YSCwciProductRefs）。
            'product_refs' => $this->refs()->list(self::ids($coupon->get_product_ids())),
            'excluded_product_refs' => $this->refs()->list(self::ids($coupon->get_excluded_product_ids())),
            'product_categories' => self::terms($coupon->get_product_categories()),
            'excluded_product_categories' => self::terms($coupon->get_excluded_product_categories()),
            'minimum_amount' => (string)$coupon->get_minimum_amount(),
            'maximum_amount' => (string)$coupon->get_maximum_amount(),
            'email_restrictions' => array_values(array_filter(array_map(
                static fn (mixed $e): string => is_string($e) ? strtolower(trim($e)) : '',
                (array)$coupon->get_email_restrictions()
            ), static fn (string $e): bool => $e !== '')),
            'used_by' => self::usedBy((array)$coupon->get_used_by()),
            'auto_apply' => $autoSource !== '',
            'auto_apply_source' => $autoSource,
            'apply_silently' => $silentSource !== '',
            // 限定角色（ROLE_META）：訪客沒有角色，所以限定角色的券（角色認不認得都算）至少是「只限登入會員」。
            'customer_roles' => $roles,
            'customer_roles_unreadable' => $unreadableRoles,
            'members_only' => $roles !== [] || $unreadableRoles !== [],
            'attribution_only' => (float)$amount == 0.0 && !(bool)$coupon->get_free_shipping(),
            'meta' => $meta,
        ];
        $record['conditions'] = self::conditions($record);

        return $record;
    }

    /**
     * 這張券用到的條件（新站對照核心欄位時逐條看）：free_shipping、amount、minimum_amount、maximum_amount、products、
     * excluded_products、categories、excluded_categories、exclude_sale_items、email_restrictions、usage_limit、usage_limit_per_user、
     * limit_usage_to_x_items、individual_use、date_expires、auto_apply、apply_silently、attribution_only，再加 meta:<key>（其他外掛的設定；
     * 只列有設的，見 metaSet()：外掛常把沒用到的設定存成空白、no、0 或空清單，這些不算條件）。
     *
     * @return list<string>
     */
    public static function conditions(array $record): array
    {
        $checks = [
            'free_shipping' => ($record['free_shipping'] ?? false) === true,
            'amount' => (float)($record['amount'] ?? 0) > 0,
            'minimum_amount' => (float)($record['minimum_amount'] ?? 0) > 0,
            'maximum_amount' => (float)($record['maximum_amount'] ?? 0) > 0,
            'products' => ($record['product_ids'] ?? []) !== [],
            'excluded_products' => ($record['excluded_product_ids'] ?? []) !== [],
            'categories' => ($record['product_categories'] ?? []) !== [],
            'excluded_categories' => ($record['excluded_product_categories'] ?? []) !== [],
            'exclude_sale_items' => ($record['exclude_sale_items'] ?? false) === true,
            'email_restrictions' => ($record['email_restrictions'] ?? []) !== [],
            'usage_limit' => (int)($record['usage_limit'] ?? 0) > 0,
            'usage_limit_per_user' => (int)($record['usage_limit_per_user'] ?? 0) > 0,
            'limit_usage_to_x_items' => (int)($record['limit_usage_to_x_items'] ?? 0) > 0,
            'individual_use' => ($record['individual_use'] ?? false) === true,
            'date_expires' => (string)($record['date_expires'] ?? '') !== '',
            'auto_apply' => ($record['auto_apply'] ?? false) === true,
            'apply_silently' => ($record['apply_silently'] ?? false) === true,
            'attribution_only' => ($record['attribution_only'] ?? false) === true,
        ];
        $out = array_keys(array_filter($checks));
        foreach (is_array($record['meta'] ?? null) ? $record['meta'] : [] as $entry) {
            $key = is_array($entry) ? (string)($entry['key'] ?? '') : '';
            if ($key !== '' && self::metaSet((string)($entry['value'] ?? ''))) {
                $out[] = 'meta:' . $key;
            }
        }

        return $out;
    }

    /** 外掛的設定值算不算有設：空白、no、0、false、null、空清單（[]、{}）不算；其他（含 too_long）算。 */
    public static function metaSet(string $value): bool
    {
        return !in_array(strtolower(trim($value)), ['', 'no', '0', 'false', 'null', '[]', '{}'], true);
    }

    /** 角色代號的寫法，同 YSCwciCustomerRoles::ROLE_PATTERN（英數、底線、連字號，中間可以有空白，1～50 字；大小寫照原樣）。 */
    public const ROLE_PATTERN = '/^[A-Za-z0-9_-](?:[A-Za-z0-9 _-]{0,48}[A-Za-z0-9_-])?\z/';

    /**
     * 限定的會員角色（ROLE_META）：存成清單的照清單，存成字串的照逗號拆；去頭尾空白、去重複。
     * 角色代號照會員角色的寫法認（ROLE_PATTERN，大小寫照原樣，WordPress 照寫的比），券上的代號就是會員匯到新站拿到的那一個。
     * 認不得的另外列出（去掉控制字元與角括號，最多 64 字），券的角色條件照留（meta 那一筆），匯入時整張停用。
     *
     * @param list<array{key: string, value: string}> $meta
     * @return array{0: list<string>, 1: list<string>} [認得的, 認不得的]
     */
    private static function roles(array $meta): array
    {
        $roles = [];
        $unreadable = [];
        foreach ($meta as $entry) {
            if (!in_array($entry['key'], self::ROLE_META, true)) {
                continue;
            }
            $list = json_decode($entry['value'], true);
            foreach (is_array($list) ? $list : explode(',', $entry['value']) as $role) {
                $role = is_string($role) ? trim($role) : '';
                if (preg_match(self::ROLE_PATTERN, $role) === 1) {
                    if (!in_array($role, $roles, true)) {
                        $roles[] = $role;
                    }
                    continue;
                }
                $shown = preg_match('/^.{0,64}/us', (string)preg_replace('/[\x00-\x1F\x7F<>]/u', '', $role), $cut) === 1 ? $cut[0] : '';
                if ($shown !== '' && !in_array($shown, $unreadable, true)) {
                    $unreadable[] = $shown;
                }
            }
        }

        return [$roles, $unreadable];
    }

    /** 代碼比對照 WooCommerce：去頭尾空白、轉小寫。 */
    public static function codeKey(string $code): string
    {
        $code = trim($code);

        return function_exists('wc_format_coupon_code') && function_exists('wc_strtolower')
            ? wc_strtolower(wc_format_coupon_code($code))
            : strtolower($code);
    }

    /**
     * _used_by 一次使用一筆：會員編號或 Email（訪客）。會員編號換成那個會員現在的 Email（新站照 Email 對到會員），
     * 同一個人合併、記次數；會員已刪掉的只留編號。
     *
     * @param list<mixed> $usedBy
     * @return list<array{user_id: string, email: string, count: int}>
     */
    public static function usedBy(array $usedBy): array
    {
        $people = [];
        foreach ($usedBy as $entry) {
            $entry = is_scalar($entry) ? trim((string)$entry) : '';
            if ($entry === '') {
                continue;
            }
            if (ctype_digit($entry)) {
                $user = function_exists('get_userdata') ? get_userdata((int)$entry) : false;
                $email = is_object($user) ? strtolower(trim((string)($user->user_email ?? ''))) : '';
                $key = 'user:' . $entry;
                $people[$key] ??= ['user_id' => $entry, 'email' => $email, 'count' => 0];
            } else {
                $key = 'email:' . strtolower($entry);
                $people[$key] ??= ['user_id' => '', 'email' => strtolower($entry), 'count' => 0];
            }
            $people[$key]['count']++;
        }

        return array_values($people);
    }

    /**
     * 券上其他外掛的 meta（WooCommerce 標準欄位與編輯紀錄除外）：值是文字就原樣、陣列或物件轉 JSON；超過長度的記 too_long
     * （$cap＝false 時不換，給讀角色清單用，不寫進套件）。
     *
     * @return list<array{key: string, value: string}>
     */
    private function meta(int $id, bool $cap = true): array
    {
        $all = get_post_meta($id);
        $out = [];
        foreach (is_array($all) ? $all : [] as $key => $values) {
            $key = (string)$key;
            if (in_array($key, self::STANDARD_META, true) || preg_match(self::SECRET_KEY, $key) === 1 || preg_match(self::HELD_META, $key) === 1) {
                continue;
            }
            foreach ((array)$values as $value) {
                $value = function_exists('maybe_unserialize') ? maybe_unserialize($value) : $value;
                $text = is_scalar($value) || $value === null ? (string)$value : (string)wp_json_encode($value);
                $out[] = ['key' => $key, 'value' => $cap && strlen($text) > self::META_MAX ? 'too_long' : $text];
            }
        }

        return $out;
    }

    /** meta 裡第一個值是 yes 的 key（記成 meta:<key>）；都不是回空字串。 */
    private static function flagSource(array $meta, array $keys): string
    {
        foreach ($meta as $entry) {
            if (in_array($entry['key'], $keys, true) && strtolower(trim($entry['value'])) === 'yes') {
                return 'meta:' . $entry['key'];
            }
        }

        return '';
    }

    /** @return list<string> */
    private static function ids(mixed $ids): array
    {
        return array_values(array_map('strval', array_filter(array_map('intval', (array)$ids), static fn (int $id): bool => $id > 0)));
    }

    /**
     * 分類 id 與 slug（新站照 slug 對分類）。
     *
     * @return list<array{id: string, slug: string}>
     */
    private static function terms(mixed $ids): array
    {
        $out = [];
        foreach (self::ids($ids) as $id) {
            $term = function_exists('get_term') ? get_term((int)$id, 'product_cat') : null;
            $out[] = ['id' => $id, 'slug' => is_object($term) ? (string)($term->slug ?? '') : ''];
        }

        return $out;
    }

    private static function date(mixed $date): string
    {
        if (is_object($date) && method_exists($date, 'getTimestamp')) {
            $timestamp = (int)$date->getTimestamp();
            return $timestamp > 0 ? gmdate(DATE_ATOM, $timestamp) : '';
        }

        return '';
    }
}
