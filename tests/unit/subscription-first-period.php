<?php
/**
 * 首期還沒滿一期、舊站就排了下一次扣款的訂閱：匯入、再匯、放行之後，照舊站那一天扣款，只扣一次。
 *   P 規則：三類（差不到 1 分鐘、不到 1 天、1 天以上）、首期長度怎麼記、時區差一天的月計、說明文字。
 *   I 匯入：首期單記下長度、不到 1 天的改成開始日＋1 天、報告三類各幾筆與清單；只檢查時什麼都不寫；再匯補寫。
 *   R 放行（subscription-release）：先寫首期單才放行；寫不進去、讀不到、日期被改過都不放行，說明寫原因與下一步。
 *   S 訂閱詳情頁的「放行」：送出時先寫首期單；舊站與新站的時間寫在按鈕上方；沒有權限、不是這個送出時不做事。
 * 假核心照核心的規則：付清的首期涵蓋「開始日＋首期單記的長度（沒有就一期）」；下次扣款日落在裡面時排程把日期往後改、不扣款。
 * 不連 WordPress、不連資料庫。
 *   php -n tests/unit/subscription-first-period.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return $GLOBALS['clock'] ?? '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function wp_timezone(): \DateTimeZone { return new \DateTimeZone('Asia/Taipei'); }
    function current_user_can(string $capability): bool { return $capability === 'manage_options' && ($GLOBALS['admin'] ?? true); }
    function wp_verify_nonce(string $nonce, string $action): int|false { return $nonce === 'nonce:' . $action ? 1 : false; }
    function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
    function wp_unslash(string $value): string { return stripslashes($value); }
    function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function wp_print_inline_script_tag(string $code): void { echo '<script>' . $code . '</script>'; }

    final class WP_CLI {
        public static array $out = [];
        public static function log(string $m): void { self::$out[] = $m; }
        public static function success(string $m): void { self::$out[] = 'success:' . $m; }
        public static function confirm(string $m, array $assoc = []): void { self::$out[] = 'confirm:' . substr($m, 0, 9); }
        public static function error(string $m): never { self::$out[] = 'error:' . $m; throw new \RuntimeException($m); }
    }

    final class FirstPeriodDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        /** @var array<string, object> */
        public array $maps = [];
        public array $errors = [];
        public bool $failMapWrite = false;
        /** 讀訂單的對應會失敗（查詢出錯）。 */
        public bool $failOrderMap = false;
        private int $mapId = 100;
        public function prepare(string $sql, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            foreach ($args as $arg) {
                $sql = preg_replace_callback('/%[sdf]/', static fn (): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1);
            }
            return $sql;
        }
        public function get_row(string $sql, mixed $output = null): ?object {
            $this->last_error = '';
            if (preg_match("/source_fingerprint = '([^']*)' AND entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) === 1) {
                return $this->maps[$m[1] . '|' . $m[2] . '|' . $m[3]] ?? null;
            }
            return $this->get_results($sql)[0] ?? null;
        }
        public function get_results(string $sql, mixed $output = null): array {
            $this->last_error = '';
            $rows = array_values($this->maps);
            if (preg_match("/WHERE source_fingerprint = '([^']*)' AND entity = '([^']*)' AND id > ([0-9]+) /", $sql, $l) === 1) {
                return array_values(array_filter($rows, static fn (object $r): bool => $r->source_fingerprint === $l[1] && $r->entity === $l[2] && (int)$r->id > (int)$l[3]));
            }
            if (preg_match("/WHERE entity = '([^']*)' AND target_type = '([^']*)' AND target_id = ([0-9]+) /", $sql, $t) === 1) {
                if ($this->failOrderMap && $t[1] === 'order') { $this->last_error = 'SQLSTATE order-secret'; return []; }
                return array_values(array_filter($rows, static fn (object $r): bool => $r->entity === $t[1] && $r->target_type === $t[2] && (int)$r->target_id === (int)$t[3]));
            }
            throw new \RuntimeException('unexpected read ' . $sql);
        }
        public function insert(string $table, array $data): int|false {
            $this->last_error = '';
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; return 1; }
            if ($this->failMapWrite) { return false; }
            $this->maps[$data['source_fingerprint'] . '|' . $data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => ++$this->mapId]);
            return 1;
        }
        public function update(string $table, array $data, array $where): int|false {
            $this->last_error = '';
            if ($table !== 'wp_ys_wc_migration_maps') { return 1; }
            if ($this->failMapWrite) { return false; }
            foreach ($this->maps as $key => $row) {
                if ((int)$row->id === (int)$where['id']) { $this->maps[$key] = (object)array_merge((array)$row, $data); }
            }
            return 1;
        }
        public function seed(string $entity, string $sourceId, int $target, array $extra = []): void {
            $this->maps['fp|' . $entity . '|' . $sourceId] = (object)['id' => ++$this->mapId, 'source_fingerprint' => 'fp', 'entity' => $entity,
                'source_id' => $sourceId, 'target_id' => $target, 'target_type' => $entity === 'order' ? 'ys_order' : 'x', 'extra_json' => json_encode($extra)];
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        /** @var array<int, array{status: string, payment_detail: string}> */
        public static array $rows = [];
        public static bool $unreadable = false;
        public static int $reads = 0;
        public static function forget(int $id): void {}
        public static function find_checked(int $id): array {
            self::$reads++;
            if (self::$unreadable) { return ['status' => 'error', 'order' => null]; }
            return isset(self::$rows[$id]) ? ['status' => 'found', 'order' => (object)(['id' => $id] + self::$rows[$id])] : ['status' => 'missing', 'order' => null];
        }
    }

    final class YSSubscription {
        /** @var array<int, object> */
        public static array $rows = [];
        public static int $nextId = 700;
        public static bool $refuseUpdate = false;
        /** 讀這一列會失敗（查詢出錯）：$failFind 每次都失敗；$failFindAt 是再讀第幾次時失敗一次。 */
        public static bool $failFind = false;
        public static int $failFindAt = 0;
        public static function find(int $id): ?object {
            $failed = self::$failFind || (self::$failFindAt > 0 && --self::$failFindAt === 0);
            $GLOBALS['wpdb']->last_error = $failed ? 'SQLSTATE find-secret' : '';
            return !$failed && isset(self::$rows[$id]) ? clone self::$rows[$id] : null;
        }
        public static function find_by_order_and_product(int $orderId, int $productId, ?int $variantId = null): ?object {
            foreach (self::$rows as $row) {
                if ((int)$row->initial_order_id === $orderId && (int)$row->product_id === $productId) { return clone $row; }
            }
            return null;
        }
        public static function create(array $data): int|false {
            $id = ++self::$nextId;
            self::$rows[$id] = (object)($data + ['id' => $id, 'soft_deleted_at' => null, 'pause_source' => null, 'pause_actor_id' => null, 'trial_end_date' => null,
                'fulfillment_contract_kind' => 'physical', 'renewal_shipping_total' => '160.00']);
            return $id;
        }
        /** 這次寫入之前，別的請求先做完的事（只做一次） */
        public static ?\Closure $beforeUpdate = null;
        /** 帶前像時，核心把這些欄位「還是讀到時的樣子」寫進同一句的條件，不同就不寫。 */
        private const PREIMAGE = ['product_id', 'product_title', 'billing_period', 'billing_interval', 'amount', 'next_amount', 'initial_order_id', 'status', 'current_period_key'];
        public static function update(int $id, array $data, ?object $preflight = null): bool {
            if (self::$beforeUpdate !== null) { [$first, self::$beforeUpdate] = [self::$beforeUpdate, null]; $first(); }
            if (self::$refuseUpdate) { return false; }
            foreach ($preflight === null ? [] : self::PREIMAGE as $key) {
                if (property_exists(self::$rows[$id], $key) && self::$rows[$id]->$key !== ($preflight->$key ?? null)) { return false; }
            }
            foreach ($data as $key => $value) { self::$rows[$id]->$key = $value; }
            return true;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Payment {
    use YangSheep\Ecommerce\Models\YSOrder;

    final class YSPaymentDetailStore {
        public static int $writes = 0;
        public static bool $refuse = false;
        public static bool $throw = false;
        /** 別的請求在這次寫入之前先改了同一張單 */
        public static ?\Closure $before = null;
        public static function mutate(int $order_id, callable $mutator): object {
            if (self::$throw) { throw new \RuntimeException('SQLSTATE store-secret'); }
            if (self::$before !== null) { (self::$before)(); self::$before = null; }
            $decision = null;
            $next = $mutator((array)json_decode(YSOrder::$rows[$order_id]['payment_detail'], true), 1, $decision);
            if ($next !== null && !self::$refuse) {
                YSOrder::$rows[$order_id]['payment_detail'] = (string)json_encode($next, JSON_UNESCAPED_UNICODE);
                self::$writes++;
            }
            return (object)[];
        }
    }
}

namespace YangSheep\Ecommerce\Services\Subscription {
    use YangSheep\Ecommerce\Models\YSOrder;
    use YangSheep\Ecommerce\Models\YSSubscription;

    final class YSSubscriptionSettlementSchedule {
        /** 訂閱設定：續約訂單產生時機（提前幾天）、自動扣款延遲（建單後幾天）；兩個都沒存過時扣款錨定到期日。 */
        public static mixed $lead = '3';
        public static mixed $delay = '3';
        public static bool $anchored = true;
        public static function timing(mixed $lead = '3', mixed $delay = '3', bool $anchored = true): void { [self::$lead, self::$delay, self::$anchored] = [$lead, $delay, $anchored]; }
        public static function renewal_days_before_setting(?object $ec = null): mixed { return self::$lead; }
        public static function charge_days_after_setting(?object $ec = null): mixed { return self::$delay; }
        public static function charge_anchored_to_due(?object $ec = null): bool { return self::$anchored; }
        public static function advance(string $date, string $period, int $interval): string {
            $at = new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
            if ($period === 'day' || $period === 'week') { return $at->modify('+' . $interval * ($period === 'week' ? 7 : 1) . ' days')->format('Y-m-d H:i:s'); }
            $first = $at->modify('first day of this month')->modify('+' . $interval * ($period === 'year' ? 12 : 1) . ' months');
            $last = (int)$first->format('t');
            $day = $at->format('j') === $at->format('t') ? $last : min((int)$at->format('j'), $last);
            return $first->format('Y-m-') . sprintf('%02d ', $day) . $at->format('H:i:s');
        }
        public static function paid_through(int $subscription_id, mixed $start_date, mixed $trial_end_date, string $billing_period, int $billing_interval,
            array $settled_orders, ?array $initial_order, int $days_before = 0): array {
            $ends = array_map(static fn (string $anchor): string => self::advance($anchor, $billing_period, $billing_interval), $settled_orders);
            $unprovable = [];
            if ($initial_order !== null && in_array($initial_order['status'], ['paid', 'processing', 'completed', 'awaiting_ship', 'shipping', 'shipped'], true)) {
                $detail = is_array($initial_order['payment_detail']) ? $initial_order['payment_detail'] : (array)json_decode((string)$initial_order['payment_detail'], true);
                $map = $detail['initial_cycle_snapshots'] ?? [];
                $one = is_array($map) ? ($map['sub_' . $subscription_id] ?? ['billing_period' => $billing_period, 'billing_interval' => $billing_interval]) : null;
                if (!is_array($one) || count($one) !== 2 || !is_int($one['billing_interval'] ?? null) || $one['billing_interval'] < 1 || $one['billing_interval'] > 52
                    || !in_array($one['billing_period'] ?? null, ['day', 'week', 'month', 'year'], true)) {
                    $unprovable[] = 'initial:' . $initial_order['id'];
                } else {
                    $ends[] = self::advance((string)$start_date, $one['billing_period'], $one['billing_interval']);
                }
            }
            return ['paid_through' => $ends === [] ? null : max($ends), 'unprovable_keys' => $unprovable];
        }
    }

    final class YSSubscriptionImportGate {
        public static array $released = [];
        /** @var array<int, string> hold() 記下的匯入參照 */
        public static array $refs = [];
        /** 放進閘門了，匯入參照卻沒有記下來 */
        public static bool $loseRef = false;
        public static function has_recorded_import(int $id): bool { return isset(self::$refs[$id]); }
        public static function is_held(object $row): bool {
            return $row->pause_source === 'import' && $row->status === 'suspended' && $row->hold_reason === 'paused' && $row->pause_actor_id === null;
        }
        public static function hold(int $id, array $context): array {
            YSSubscription::$rows[$id]->pause_source = 'import';
            if (self::$loseRef) { return ['success' => false, 'code' => 'import_gate_ref_unrecorded', 'message' => '匯入參照沒有記下來', 'facts' => []]; }
            self::$refs[$id] = $context['import_ref'];
            return ['success' => true, 'code' => 'import_gate_held', 'message' => 'held', 'facts' => []];
        }
        /** 核心放行：日期要和帶進來的一樣、外掛沒有擋，才放行。 */
        public static function release(int $id, array $context): array {
            $row = YSSubscription::$rows[$id];
            if ($row->next_payment_date !== $context['expected_next_payment_date']) {
                return ['success' => false, 'code' => 'import_gate_next_payment_changed', 'message' => '下次扣款日已改變', 'facts' => []];
            }
            $blockers = \YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate::releaseBlockers([], $id, ['recorded_import_ref' => self::$refs[$id] ?? null, 'next_payment_date' => $row->next_payment_date,
                'renewal_shipping_total' => $row->renewal_shipping_total, 'fulfillment_contract_kind' => $row->fulfillment_contract_kind, 'product_id' => $row->product_id]);
            if ($blockers !== []) { return ['success' => false, 'code' => 'import_gate_release_blocked', 'message' => $blockers[0]['message'], 'facts' => []]; }
            $row->status = 'active'; $row->hold_reason = null; $row->pause_source = null;
            self::$released[] = $id;
            return ['success' => true, 'code' => 'import_gate_released', 'message' => '已放行', 'facts' => ['decision' => 'on_schedule']];
        }
    }

    /** 核心的續約排程：到期的才看；日期落在已付的期間裡就往後改、不扣款。 */
    final class CoreRun {
        /** @var array<int, list<string>> 每筆訂閱扣過款的那幾期（扣款日） */
        public static array $charged = [];
        public static function tick(int $id, string $now): string {
            $row = YSSubscription::$rows[$id];
            if ($row->status !== 'active' || strcmp($row->next_payment_date, $now) > 0) { return 'not_due'; }
            $order = YSOrder::$rows[(int)$row->initial_order_id];
            $paid = YSSubscriptionSettlementSchedule::paid_through($id, $row->start_date, $row->trial_end_date, $row->billing_period, (int)$row->billing_interval,
                self::$charged[$id] ?? [], ['id' => (int)$row->initial_order_id] + $order);
            if ($paid['unprovable_keys'] !== []) { return 'unprovable'; }
            if ($paid['paid_through'] !== null && strcmp($paid['paid_through'], $row->next_payment_date) > 0) {
                $row->next_payment_date = $paid['paid_through'];
                return 'moved';
            }
            self::$charged[$id][] = $row->next_payment_date;
            $row->next_payment_date = YSSubscriptionSettlementSchedule::advance($row->next_payment_date, $row->billing_period, (int)$row->billing_interval);
            return 'charged';
        }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public function streamJsonLines(string $path, string $entry): \Generator { foreach (self::$rows as $row) { yield $row; } }
        public function readManifest(string $path): array { return ['entities' => ['subscriptions' => count(self::$rows)]]; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSOrder as Order;
    use YangSheep\Ecommerce\Models\YSSubscription as Sub;
    use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore as Store;
    use YangSheep\Ecommerce\Services\Subscription\CoreRun;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate as CoreGate;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionSettlementSchedule as Schedule;
    use YangSheep\YsCartWooImport\Admin\YSCwciReleaseScreen as Screen;
    use YangSheep\YsCartWooImport\Database\YSCwciReportText as ReportText;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciFirstPeriod as First;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate as Adapter;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionImporter as Importer;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionMapper as Mapper;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php', 'Database/YSCwciFieldReport.php',
        'Database/YSCwciShownTime.php', 'Database/YSCwciReportCodes.php', 'Database/YSCwciReportRecurring.php', 'Database/YSCwciReportText.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciLineOptions.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php',
        'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/YSCwciDeliveryTime.php', 'Subscriptions/YSCwciSubscriptionMapper.php',
        'Subscriptions/YSCwciFirstPeriod.php', 'Subscriptions/YSCwciImportGate.php', 'Subscriptions/YSCwciSourceChanges.php', 'Subscriptions/YSCwciPackageTimes.php',
        'Subscriptions/YSCwciSubscriptionNote.php', 'Subscriptions/YSCwciSubscriptionImporter.php', 'Cli/YSCwciTokenCommand.php', 'Admin/YSCwciReleaseScreen.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    /** 一筆週計訂閱；時間用站台時間（Asia/Taipei）寫，換成套件裡的 GMT。 */
    function subRow(string $start, string $next, array $over = []): array {
        $gmt = static fn (string $site): string => (new \DateTimeImmutable($site, wp_timezone()))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s+00:00');
        return array_replace([
            'source_id' => '501', 'status' => 'active', 'currency' => 'TWD', 'customer_id' => '31', 'billing_email' => 'buyer@example.invalid',
            'billing_period' => 'week', 'billing_interval' => 1,
            'schedule' => ['start' => $gmt($start), 'next_payment' => $gmt($next), 'end' => '', 'trial_end' => ''],
            'parent_order_id' => '900', 'parent_paid' => true, 'payment_method' => 'cwtpfw', 'requires_manual_renewal' => false,
            'woo_token_id' => '77', 'token_source' => 'parent_order',
            'items' => [['source_item_id' => '1', 'source_product_id' => '40', 'source_variation_id' => '41', 'name' => '【YS測試】', 'quantity' => 1,
                'subtotal' => '600', 'total' => '600', 'tax_total' => '0']],
            'totals' => ['total' => '760', 'shipping_total' => '160', 'shipping_tax' => '0', 'discount_total' => '0', 'total_tax' => '0'],
            'fees_count' => 0, 'coupons_count' => 0, 'sign_up_fee' => '0', 'billing' => [], 'renewals' => [],
        ], $over);
    }
    function fresh(array ...$rows): FirstPeriodDb {
        $db = $GLOBALS['wpdb'] = new FirstPeriodDb();
        $db->seed('customer', '31', 12, ['user_id' => 34]);
        $db->seed('product', '40', 400);
        $db->seed('variant', '41', 410);
        $db->seed('order', '900', 9000);
        $db->seed('order', '901', 9001);
        $db->seed('order', '902', 9002);
        $db->seed('payment_token', '77', 55, ['last4' => '4242', 'gateway_id' => 'cwtpfw']);
        Order::$unreadable = false; Order::$reads = 0;
        Order::$rows = array_fill_keys([9000, 9001, 9002], ['status' => 'completed', 'payment_detail' => '{"source":"woocommerce","woo_order_id":"900"}']);
        Sub::$rows = []; Sub::$nextId = 700; Sub::$refuseUpdate = false; Sub::$failFind = false; Sub::$failFindAt = 0; Sub::$beforeUpdate = null;
        Schedule::timing();
        Store::$writes = 0; Store::$refuse = false; Store::$throw = false; Store::$before = null;
        CoreGate::$released = []; CoreGate::$refs = []; CoreGate::$loseRef = false; CoreRun::$charged = [];
        PackageReader::$rows = $rows;
        unset($GLOBALS['clock']); $GLOBALS['admin'] = true; $_GET = []; $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET';
        return $db;
    }
    function import(bool $dryRun = false): array {
        $GLOBALS['wpdb']->errors = [];
        return (new Importer())->importBatch(41, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'dry_run' => $dryRun], [], ['max_rows' => 50]);
    }
    function messages(string $entity = 'subscription'): array {
        return array_values(array_map(static fn (array $row): string => (string)$row['message'],
            array_filter($GLOBALS['wpdb']->errors, static fn (array $row): bool => $row['entity'] === $entity)));
    }
    /** 報告裡寫的每一句（後台與 CSV 看到的）。 */
    function report(): string { return implode("\n", array_map(static fn (array $row): string => ReportText::line($row), $GLOBALS['wpdb']->errors)); }
    function extra(): array { return (array)json_decode((string)($GLOBALS['wpdb']->maps['fp|subscription|501']->extra_json ?? ''), true); }
    function putExtra(array $extra): void { $GLOBALS['wpdb']->maps['fp|subscription|501']->extra_json = json_encode($extra); }
    function recorded(int $orderId = 9000, int $id = 701): ?array { return json_decode(Order::$rows[$orderId]['payment_detail'], true)['initial_cycle_snapshots']['sub_' . $id] ?? null; }
    /** 先前的版本匯入的樣子：日期照舊站、首期單什麼都沒記。 */
    function asEarlierVersion(string $next): void {
        Sub::$rows[701]->next_payment_date = $next;
        Order::$rows[9000]['payment_detail'] = '{"source":"woocommerce","woo_order_id":"900"}';
        $extra = extra(); unset($extra['first_period'], $extra['source_next_payment_date']);
        putExtra(['next_payment_date' => $next] + $extra);
        Store::$writes = 0;
    }
    $day = static fn (int $n, string $unit = 'day'): array => ['billing_period' => $unit, 'billing_interval' => $n];
    $start = '2026-12-10 09:00:00';
    $short = '2026-12-16 10:30:00';

    // ── P 規則 ──
    $rules = method_exists(Mapper::class, 'firstPeriodPlan');
    check($rules, 'P0 the rule exists');
    if ($rules) {
        $plan = static fn (string $next, string $period = 'week', int $interval = 1, string $from = '2026-12-10 09:00:00'): ?array => Mapper::firstPeriodPlan($from, $next, $period, $interval);
        $moved = '2026-12-11 09:00:00';
        foreach (['2026-12-10 09:00:00' => 'same_time', '2026-12-10 09:00:59' => 'same_time', '2026-12-10 08:59:01' => 'same_time', '2026-12-10 09:01:00' => 'under_day',
            '2026-12-10 13:05:00' => 'under_day', '2026-12-11 08:59:59' => 'under_day', '2026-12-09 20:00:00' => 'under_day'] as $next => $kind) {
            check($plan($next) === ['kind' => $kind, 'next_payment_date' => $moved, 'cycle' => $day(1)], "P1 {$next}: {$kind}, charged one day after the start");
        }
        check($plan('2026-12-11 09:00:00') === ['kind' => 'short', 'next_payment_date' => '2026-12-11 09:00:00', 'cycle' => $day(1)], 'P2 exactly one day: the date stays');
        check($plan('2026-12-17 08:59:59') === ['kind' => 'short', 'next_payment_date' => '2026-12-17 08:59:59', 'cycle' => $day(6)], 'P2 one second short of a week: six days');
        check($plan('2026-12-17 09:00:00') === null && $plan('2026-12-24 09:00:00') === null, 'P3 a full period or later: nothing to do');
        check($plan('2027-01-31 09:00:00', 'month', 3)['cycle'] === $day(52) && $plan('2027-02-01 09:00:00', 'month', 3)['cycle'] === $day(7, 'week'), 'P4 more than 52 days: whole weeks');
        check($plan('2028-06-01 09:00:00', 'year', 2)['cycle'] === $day(52, 'week'), 'P4 more than a year: at most 52 weeks');
        check($plan('not a date') === null && $plan('2026-12-12 09:00:00', 'fortnight') === null, 'P5 a date or a period that cannot be read: nothing to do');
        $early = 0; $pushed = 0;
        foreach (['day' => 30, 'week' => 6, 'month' => 6, 'year' => 2] as $period => $interval) {
            foreach (['2026-01-31 00:10:00', '2026-02-28 23:50:00', '2026-12-10 09:00:00', '2027-12-31 03:00:00', '2028-02-29 12:00:00'] as $from) {
                for ($hours = -30; $hours < 24 * 760; $hours += 7) {
                    $next = (new \DateTimeImmutable($from, new \DateTimeZone('UTC')))->modify($hours . ' hours')->format('Y-m-d H:i:s');
                    $one = $plan($next, $period, $interval, $from);
                    $through = Schedule::advance($from, $one['cycle']['billing_period'] ?? $period, $one['cycle']['billing_interval'] ?? $interval);
                    $early += $one !== null ? 1 : 0;
                    $pushed += strcmp($through, $one['next_payment_date'] ?? $next) > 0 ? 1 : 0;
                }
            }
        }
        check($early > 1000 && $pushed === 0, "P6 {$early} early dates over four kinds of period: the recorded length never reaches past the date charged ({$pushed} would be moved)");
        // 舊站照 UTC 加一個月，站台凌晨 0～8 點開始的訂閱在站台時間裡會早一天。
        $month = $plan('2026-12-31 03:00:00', 'month', 1, '2026-12-01 03:00:00');
        check($month === ['kind' => 'short', 'next_payment_date' => '2026-12-31 03:00:00', 'cycle' => $day(30)], 'P7 a month counted in UTC (one day early in site time): the date stays, 30 days are recorded');
        check(Mapper::laterBy('2026-12-10 13:05:00', $moved) === '晚 19 小時 55 分' && Mapper::laterBy('2026-12-10 09:00:30', $moved) === '晚 23 小時 59 分'
            && Mapper::laterBy('2026-12-09 20:00:00', $moved) === '晚 1 天 13 小時' && Mapper::laterBy('2026-12-11 08:59:59', $moved) === '晚不到 1 分鐘', 'P8 how much later is written in days, hours and minutes');
        check(Mapper::firstPeriodNote(['start' => $start, 'from' => '2026-12-10 13:05:00', 'next_payment_date' => $moved])
            === '舊站的下次扣款時間是 2026-12-10 13:05:00，新站的是 2026-12-11 09:00:00（晚 19 小時 55 分）：舊站的時間離開始日 2026-12-10 09:00:00 不到 1 天，首期已經付清，新站的下次扣款時間最早只能排在開始日滿 1 天。金額不變，只扣一次。'
                . '實際哪一天扣款，照新站訂閱設定的「續約訂單產生時機」與「自動扣款延遲」。',
            'P9 the note gives both times and the reason; the settings cannot be read: it names them and promises no day');
        check(str_contains(Mapper::firstPeriodNote(['start' => $start, 'from' => '2026-12-09 20:00:00', 'next_payment_date' => $moved]), '舊站的時間比開始日 2026-12-10 09:00:00 早'), 'P9 a date before the start says so');
        $said = static fn (string $now, ?array $timing, string $from = '2026-12-10 09:00:00'): string => Mapper::firstPeriodNote(['start' => $from, 'from' => '2026-12-16 10:30:00', 'next_payment_date' => '2026-12-16 10:30:00'], $timing, $now);
        $lead = '下次扣款時間 2026-12-16 10:30:00 離開始日 2026-12-10 09:00:00 還沒滿一期（舊站把日期改早）：新站照舊站的日期，沒有改，只扣一次。照新站現在的訂閱設定，';
        $saved = static fn (int $before, int $after): array => ['lead' => $before, 'delay' => $after, 'anchored' => false];
        $unsaved = ['lead' => 3, 'delay' => 3, 'anchored' => true];
        foreach ([
            'neither setting saved, released in time' => ['2026-12-15 14:00:00', $unsaved, '2026-12-16 10:30:00 之後一小時內扣款；在那之後才放行，就在放行後一小時內扣款。'],
            'neither setting saved, released late' => ['2026-12-17 14:00:00', $unsaved, '放行後一小時內扣款。'],
            '3 days before, charged at once, released earlier than that' => ['2026-12-12 14:00:00', $saved(3, 0), '2026-12-13 10:30:00 之後一小時內建續約訂單並扣款；在那之後才放行，就在放行後一小時內建單並扣款。'],
            '3 days before, charged at once, those days have begun' => ['2026-12-15 14:00:00', $saved(3, 0), '放行後一小時內建續約訂單並扣款。'],
            '3 days before, charged 5 days later' => ['2026-12-12 14:00:00', $saved(3, 5), '2026-12-13 10:30:00 之後一小時內建續約訂單、2026-12-18 10:30:00 之後一小時內扣款；在 2026-12-13 10:30:00 之後才放行，就在放行後一小時內建單、再過 5 天扣款。'],
            '3 days before, charged 5 days later, those days have begun' => ['2026-12-15 14:00:00', $saved(3, 5), '放行後一小時內建續約訂單，再過 5 天扣款。'],
            'on the day, charged at once' => ['2026-12-15 14:00:00', $saved(0, 0), '2026-12-16 10:30:00 之後一小時內建續約訂單並扣款；在那之後才放行，就在放行後一小時內建單並扣款。'],
        ] as $what => [$now, $timing, $rest]) {
            check($said($now, $timing) === $lead . $rest, "P12 {$what}: the note says when it is charged: " . $said($now, $timing));
        }
        check(str_ends_with($said('2026-12-15 20:00:00', $saved(3, 0), '2026-12-15 09:00:00'), '放行後一小時內建續約訂單並扣款。付首期的當天不會再扣款，最早 2026-12-16。')
            && !str_contains($said('2026-12-15 20:00:00', $saved(3, 0)), '當天'), 'P13 the first period was paid today: not charged again today, the earliest day is named');
        check(Mapper::nextPaymentPlan(null, $short, '2026-12-15 14:00:00', 'week', 1) === ['rule' => 'on_schedule', 'next_payment_date' => $short, 'first' => null], 'P10 an unpaid first period is left alone');
        $past = Mapper::nextPaymentPlan('2026-12-14 20:00:00', '2026-12-15 10:00:00', '2026-12-15 14:00:00', 'week', 1);
        check($past['rule'] === 'on_schedule' && $past['next_payment_date'] === '2026-12-15 20:00:00' && $past['first']['from'] === '2026-12-15 10:00:00', 'P11 a date that has passed and is moved past now is on schedule again');
    }

    // ── I 匯入 ──
    $db = fresh(subRow($start, $short)); import();
    check(messages() === ['created'] && Sub::$rows[701]->next_payment_date === $short && recorded() === $day(6), 'I1 six days after the start: the date stays and the first order records six days');
    check((extra()['first_period'] ?? null) === ['cycle' => $day(6)] && (json_decode(Order::$rows[9000]['payment_detail'], true)['woo_order_id'] ?? '') === '900', 'I1 the map remembers it and the rest of the first order stays');
    check(Adapter::release(701)['success'] && CoreRun::tick(701, $short) === 'charged' && CoreRun::tick(701, $short) === 'not_due' && CoreRun::$charged[701] === [$short],
        'I2 released: charged on the date of the source site, once');
    check(CoreRun::tick(701, '2026-12-23 10:30:00') === 'charged' && Sub::$rows[701]->next_payment_date === '2026-12-30 10:30:00', 'I2 the next period follows one week later');

    $db = fresh(subRow('2026-12-15 09:00:00', '2026-12-15 15:30:00')); import();
    check(messages() === ['created:first_period_moved'] && Sub::$rows[701]->next_payment_date === '2026-12-16 09:00:00' && recorded() === $day(1), 'I3 six hours after the start: charged one day after the start');
    check((extra()['next_payment_date'] ?? '') === '2026-12-16 09:00:00' && (extra()['source_next_payment_date'] ?? '') === '2026-12-15 15:30:00', 'I3 the map keeps the time of the source site too');
    check(str_contains(report(), '舊站的下次扣款時間是 2026-12-15 15:30:00，新站的是 2026-12-16 09:00:00（晚 17 小時 30 分）'), 'I3 the report writes both times');
    check(Adapter::release(701)['success'] && CoreRun::tick(701, '2026-12-15 15:30:00') === 'not_due' && CoreRun::tick(701, '2026-12-16 09:00:00') === 'charged'
        && count(CoreRun::$charged[701]) === 1, 'I4 released: charged at the new time, once');

    $db = fresh(subRow($start, '2026-12-17 09:00:00')); import();
    check(messages() === ['created'] && recorded() === null && Store::$writes === 0 && !isset(extra()['first_period']), 'I5 a full first period: nothing is written to the first order');
    check(Adapter::release(701)['success'] && CoreRun::tick(701, '2026-12-17 09:00:00') === 'charged', 'I5 and it is charged as before');

    $three = [subRow('2026-12-15 13:59:30', '2026-12-15 14:00:10'), subRow('2026-12-15 09:00:00', '2026-12-15 15:30:00', ['source_id' => '502', 'parent_order_id' => '901']),
        subRow($start, $short, ['source_id' => '503', 'parent_order_id' => '902'])];
    $db = fresh(...$three); $maps = $db->maps; import(true);
    $counts = '和開始日差不到 1 分鐘 1 筆、離開始日不到 1 天 1 筆、1 天以上 1 筆';
    check(str_contains(report(), $counts) && $db->maps === $maps && Sub::$rows === [] && Store::$writes === 0, 'I6 a check run counts the three kinds and writes nothing');
    $lists = array_values(array_filter(array_map(static fn (array $row): ?array => method_exists(ReportText::class, 'folded') ? ReportText::folded($row) : null, $db->errors)));
    check(count($lists) === 3 && $lists[0]['items'] === ['#501（舊站 2026-12-15 14:00:10，新站 2026-12-16 13:59:30，晚 23 小時 59 分）']
        && $lists[2]['items'] === ['#503（開始 2026-12-10 09:00:00，下次扣款 2026-12-16 10:30:00）'] && !str_contains($lists[0]['lead'], '#501'), 'I6 three lists name the subscriptions and their times, each folded to one line');
    import();
    check(str_contains(report(), $counts) && recorded(9002, 703) === $day(6), 'I7 the import counts them the same way');
    import();
    check(str_contains(report(), $counts) && messages() === ['existing', 'existing', 'existing'], 'I7 a rerun counts them again and changes nothing');
    $db = fresh(subRow($start, '2026-12-17 09:00:00')); import(true);
    check(str_contains(report(), '和開始日差不到 1 分鐘 0 筆、離開始日不到 1 天 0 筆、1 天以上 0 筆'), 'I8 none of them: the three zeros are written');
    $db = fresh(subRow($start, $short)); unset($db->maps['fp|payment_token|77']); import(true);
    check(str_contains(report(), '1 天以上 0 筆') && str_contains(report(), '另有 1 筆也是這種'), 'I8 one that cannot be imported yet is counted apart');

    $db = fresh(subRow($start, $short)); Store::$refuse = true; import();
    check(messages() === ['created:first_period_not_recorded'] && str_contains(report(), '放行時會自動再寫一次'), 'I9 the first order cannot be written: reported with the next step');
    Store::$refuse = false; import();
    check(recorded() === $day(6) && str_contains(report(), '照舊站的日期，沒有改，只扣一次。照新站現在的訂閱設定，2026-12-16 10:30:00 之後一小時內扣款') && Adapter::release(701)['success'] && CoreRun::tick(701, $short) === 'charged', 'I9 a rerun writes it');

    $db = fresh(subRow('2026-12-15 09:00:00', '2026-12-15 15:30:00')); import(); asEarlierVersion('2026-12-15 15:30:00');
    import(true);
    check(Sub::$rows[701]->next_payment_date === '2026-12-15 15:30:00' && Store::$writes === 0 && str_contains(report(), '新站的是 2026-12-16 09:00:00'), 'I10 imported by an earlier version: a check run says what will change');
    import();
    check(messages() === ['existing:first_period_moved'] && Sub::$rows[701]->next_payment_date === '2026-12-16 09:00:00' && recorded() === $day(1)
        && Adapter::release(701)['success'] && CoreRun::tick(701, '2026-12-16 09:00:00') === 'charged', 'I10 a rerun moves it, and it is charged once released');

    $db = fresh(subRow($start, '2026-12-15 20:00:00')); import();
    check(recorded() === $day(5), 'I11 five days after the start');
    PackageReader::$rows = [subRow($start, $short)]; import();
    check(Sub::$rows[701]->next_payment_date === $short && recorded() === $day(6) && (extra()['first_period']['cycle'] ?? null) === $day(6), 'I11 the source site moves it later inside the first period: the length follows');
    PackageReader::$rows = [subRow($start, '2026-12-17 09:00:00')]; import();
    check(Sub::$rows[701]->next_payment_date === '2026-12-17 09:00:00' && recorded() === null && !isset(extra()['first_period']), 'I12 back to a full period: what was written is taken away');

    // 存過計時設定的站：報告照那個站的設定寫，已過的那一句也一樣。
    $db = fresh(subRow($start, $short)); Schedule::timing('3', '0', false); import();
    check(str_contains(report(), '照新站現在的訂閱設定，放行後一小時內建續約訂單並扣款。') && !str_contains(report(), '2026-12-16 10:30:00 之後'), 'I13 a site that charges when the renewal order is created: the report says so');
    $db = fresh(subRow('2026-12-12 09:00:00', '2026-12-15 10:00:00')); Schedule::timing('3', '5', false); import();
    check(str_contains(report(), '放行後一小時內建續約訂單，再過 5 天扣款。') && str_contains(report(), '放行後一小時內會建這一期的訂單，再過 5 天扣款，只扣這一期'), 'I14 a date that has passed and a charge 5 days later: both sentences say 5 days later');
    $db = fresh(subRow('2026-12-12 09:00:00', '2026-12-15 10:00:00')); import();
    check(str_contains(report(), '放行後一小時內會建這一期的訂單並扣款，只扣這一期') && str_contains(report(), '照新站現在的訂閱設定，放行後一小時內扣款。'), 'I14 neither setting saved: both say the next hourly run');
    import(true);
    $lists = implode('', array_map(static fn (array $row): string => (string)(ReportText::folded($row)['lead'] ?? ''), $db->errors));
    check(str_contains($lists, '實際哪一天扣款，照新站訂閱設定的「續約訂單產生時機」與「自動扣款延遲」，每一筆寫在訂閱頁「放行」的上方') && str_contains($lists, '新站照舊站的日期，沒有改'), 'I15 the list promises no day: it names the two settings and where each one is written');
    $left = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
        $text = (string)file_get_contents($file->getPathname());
        foreach (['最快滿 1 天才能再扣款', '照這個時間扣款', '照舊站的時間扣款', 'charges after one day at the earliest', 'they are charged on the date shown',
            'the target site charges a paid first period after one day', '整點'] as $old) {
            if (str_contains($text, $old)) { $left[] = $file->getFilename() . '：' . $old; }
        }
    }
    check($left === [], 'I16 no sentence still promises a charge day without the settings, or a run on the hour: ' . implode('、', $left));

    // 下次扣款時間沒有寫進新站：報告寫從哪天改成哪天、這筆在哪裡、下一步。
    $db = fresh(subRow('2026-12-15 09:00:00', '2026-12-15 15:30:00')); import(); asEarlierVersion('2026-12-15 15:30:00'); Sub::$refuseUpdate = true; import();
    check(messages() === ['existing:first_period_not_recorded'] && str_contains(report(), '從 2026-12-15 15:30:00 改成 2026-12-16 09:00:00') && str_contains(report(), '留在匯入閘門')
        && str_contains(report(), '用「忽略已匯入」把同一份套件再匯一次') && str_contains(report(), '訂閱詳情頁核對下次扣款時間') && !str_contains(report(), '放行時會自動再寫一次'),
        'I17 the date could not be moved: the report says from when to when, where the row is and what to do next: ' . report());
    Sub::$refuseUpdate = false; import();
    check(messages() === ['existing:first_period_moved'] && Sub::$rows[701]->next_payment_date === '2026-12-16 09:00:00', 'I17 importing again moves it');

    // ── R 放行 ──
    $db = fresh(subRow($start, $short)); import(); asEarlierVersion($short);
    $result = Adapter::release(701);
    check($result['success'] && recorded() === $day(6) && CoreRun::tick(701, $short) === 'charged' && count(CoreRun::$charged[701]) === 1, 'R1 imported by an earlier version: releasing writes the first order first, charged on the date, once');
    $db = fresh(subRow('2026-12-15 09:00:00', '2026-12-15 15:30:00')); import(); asEarlierVersion('2026-12-15 15:30:00');
    $result = Adapter::release(701);
    check($result['success'] && Sub::$rows[701]->next_payment_date === '2026-12-16 09:00:00' && (extra()['source_next_payment_date'] ?? '') === '2026-12-15 15:30:00'
        && CoreRun::tick(701, '2026-12-16 09:00:00') === 'charged', 'R2 less than one day: moved, recorded, then released');

    foreach (['refuse', 'throw'] as $how) {
        $db = fresh(subRow($start, $short)); import(); asEarlierVersion($short);
        Store::${$how} = true;
        $result = Adapter::release(701);
        check(!$result['success'] && $result['code'] === 'first_period_not_recorded' && CoreGate::$released === [] && CoreGate::is_held(Sub::$rows[701])
            && str_contains($result['message'], '#9000') && !str_contains($result['message'], 'store-secret'), "R3 the first order cannot be written ({$how}): not released, the message names the order");
    }
    $db = fresh(subRow($start, $short)); import(); asEarlierVersion($short); $db->failMapWrite = true;
    $result = Adapter::release(701);
    check($result['code'] === 'first_period_map_not_updated' && CoreGate::$released === [], 'R4 the map cannot be written: not released');
    $db->failMapWrite = false;
    check(Adapter::release(701)['success'], 'R4 releasing again writes it and releases');
    $db = fresh(subRow($start, $short)); import(); asEarlierVersion($short); Order::$unreadable = true;
    check(Adapter::release(701)['code'] === 'first_period_unreadable' && CoreGate::$released === [], 'R5 the first order cannot be read: not released');
    $db = fresh(subRow($start, $short)); import(); asEarlierVersion($short); Order::$rows[9000]['payment_detail'] = '{broken';
    check(Adapter::release(701)['code'] === 'first_period_unreadable' && Order::$rows[9000]['payment_detail'] === '{broken', 'R5 a record that is not readable is not overwritten');
    $db = fresh(subRow('2026-12-15 09:00:00', '2026-12-15 15:30:00')); import(); asEarlierVersion('2026-12-15 15:30:00'); Sub::$refuseUpdate = true;
    $result = Adapter::release(701);
    check($result['code'] === 'first_period_under_one_day' && CoreGate::$released === [] && str_contains($result['message'], '選「忽略已匯入」') && str_contains($result['message'], '2026-12-16 09:00:00'),
        'R6 the date cannot be moved: not released, the message says which button to press and what will happen');

    $db = fresh(subRow($start, $short)); import();
    Sub::$rows[701]->next_payment_date = '2026-12-13 09:00:00';
    $blocked = Adapter::releaseBlockers([], 701, ['next_payment_date' => '2026-12-13 09:00:00', 'renewal_shipping_total' => '160.00']);
    check(array_column($blocked, 'code') === ['first_period_covers_next_payment'] && str_contains($blocked[0]['message'], '2026-12-16 09:00:00') && recorded() === $day(6),
        'R7 moved into the paid days on the new site: blocked as before, nothing is written');
    Sub::$rows[701]->next_payment_date = '2026-12-17 08:00:00';
    check(Adapter::releaseBlockers([], 701, ['next_payment_date' => '2026-12-17 08:00:00', 'renewal_shipping_total' => '160.00']) === [] && recorded() === $day(6), 'R8 moved later on the new site, still inside the first period: not blocked, the first order stays');
    $db = fresh(subRow($start, '2026-12-17 09:00:00')); import();
    Sub::$rows[701]->next_payment_date = $short;
    check(array_column(Adapter::releaseBlockers([], 701, ['next_payment_date' => $short, 'renewal_shipping_total' => '160.00']), 'code') === ['first_period_covers_next_payment'] && Store::$writes === 0,
        'R9 a full first period on the source site and an earlier date typed on the new site: blocked, nothing is written');

    $db = fresh(subRow($start, $short)); import(); asEarlierVersion($short);
    Order::$rows[9000]['payment_detail'] = '{"initial_cycle_snapshots":{"sub_701":{"billing_period":"week","billing_interval":2},"sub_9":{"billing_period":"day","billing_interval":3}}}';
    check(Adapter::release(701)['code'] === 'first_period_covers_next_payment' && recorded() === $day(2, 'week') && recorded(9000, 9) === $day(3), 'R10 a length the new site recorded itself is not overwritten');
    Order::$rows[9000]['payment_detail'] = '{"initial_cycle_snapshots":{"sub_701":{"billing_period":"week","billing_interval":1},"sub_9":{"billing_period":"day","billing_interval":3}}}';
    check(Adapter::release(701)['success'] && recorded() === $day(6) && recorded(9000, 9) === $day(3), 'R11 the plain period is replaced, another subscription on the same order stays');
    $db = fresh(subRow($start, $short)); import(); asEarlierVersion($short);
    Store::$before = static function (): void { Order::$rows[9000]['payment_detail'] = '{"initial_cycle_snapshots":{"sub_701":{"billing_period":"month","billing_interval":1}}}'; };
    check(!Adapter::release(701)['success'] && recorded() === $day(1, 'month') && CoreGate::$released === [], 'R12 another request changes it just before the write: not overwritten, not released');

    $db = fresh(subRow($start, $short)); import(); Order::$rows[9000]['status'] = 'refunded';
    check(Adapter::release(701)['success'] && CoreRun::tick(701, $short) === 'charged', 'R13 a first order that no longer counts as paid covers nothing: released and charged');
    $db = fresh(subRow($start, '2026-12-15 20:00:00')); import(); PackageReader::$rows = [subRow($start, $short)]; Store::$refuse = true; import();
    check(messages() === ['existing:next_payment_moved'] || str_starts_with(messages()[0] ?? '', 'existing'), 'R14 the length cannot follow a later date: the rerun still reads as imported');
    check(recorded() === $day(5) && Adapter::release(701)['success'] && CoreRun::tick(701, $short) === 'charged', 'R14 the shorter length does no harm: released and charged on the date');

    // ── A 已經放行的那一筆再放行一次：首期單、對應表、訂閱都不動，之後那一期照樣扣得到 ──
    /** 核心扣款前的守門：這一期的應扣時間早於「已付到哪一刻」就不扣。 */
    $chargeable = static fn (string $from, string $due): bool => strcmp($due, (string)Schedule::paid_through(701, $from, null, 'week', 1, [], ['id' => 9000] + Order::$rows[9000])['paid_through']) >= 0;
    $late = ['2026-12-15 09:00:00', '2026-12-15 15:30:00', '2026-12-16 09:00:00'];
    foreach ([
        'A1 the renewal order is waiting for its charge day' => [[$start, $short, $short], ['3', '3', true], []],
        'A2 less than one day after the start' => [$late, ['3', '3', true], []],
        'A3 a site that charges 0 days after the order is created' => [[$start, $short, $short], ['3', '0', false], []],
        'A4 the charge failed and is being tried again' => [[$start, $short, $short], ['3', '3', true], ['retry_count' => 1, 'last_retry_date' => '2026-12-16 11:00:00']],
        'A5 the charge failed and the subscription is on hold for it' => [$late, ['3', '0', false], ['status' => 'suspended', 'hold_reason' => 'payment_failed', 'retry_count' => 2, 'last_retry_date' => '2026-12-16 11:00:00']],
    ] as $what => [[$from, $source, $due], $timing, $state]) {
        $db = fresh(subRow($from, $source)); Schedule::timing(...$timing); import();
        $first = Adapter::release(701)['success'];
        // 核心建好這一期的續約單，下次扣款日先推到下一期；這一期還沒收到錢。
        foreach ($state + ['next_payment_date' => Schedule::advance($due, 'week', 1)] as $key => $value) { Sub::$rows[701]->$key = $value; }
        $GLOBALS['clock'] = '2026-12-16 12:00:00';
        $before = [recorded(), extra(), Store::$writes, (array)Sub::$rows[701]];
        $ok = $chargeable($from, $due); $reads = Order::$reads;
        $again = Adapter::release(701);
        check($first && $ok && $before[0] !== null && [recorded(), extra(), Store::$writes, (array)Sub::$rows[701]] === $before, "{$what}: releasing again changes nothing");
        check($chargeable($from, $due) && Order::$reads === $reads && !str_starts_with($again['code'], 'first_period'), "{$what}: that period can still be charged, and the first order was not even read");
    }
    $released = static function () use ($start, $short): void {
        fresh(subRow($start, $short)); import(); asEarlierVersion($short);
        Sub::$rows[701]->status = 'active'; Sub::$rows[701]->hold_reason = null; Sub::$rows[701]->pause_source = null;
        Order::$reads = 0;
    };
    $released(); $extra = extra();
    Adapter::release(701);
    check(Store::$writes === 0 && recorded() === null && extra() === $extra, 'A6 released by an earlier version: releasing again writes nothing');
    $released(); $row = Sub::find(701);
    $done = First::prepare(701, $row, ['next_payment_date' => $short] + extra());
    check($done['row'] === $row && $done['extra'] === ['next_payment_date' => $short] + extra() && $done['moved'] === false && First::blocker($row, $done) === null && Store::$writes === 0 && Order::$reads === 0,
        'A7 the step itself leaves a released subscription alone, whoever calls it');
    $released(); Sub::$rows[701]->status = 'suspended'; Sub::$rows[701]->hold_reason = 'paused'; Sub::$rows[701]->pause_source = 'import'; Sub::$rows[701]->soft_deleted_at = '2026-12-15 13:00:00';
    First::prepare(701, Sub::find(701), extra());
    check(Store::$writes === 0 && Order::$reads === 0, 'A8 nor one in the trash');
    $released();
    Adapter::prepareFirstPeriod(701, $short);
    check(Store::$writes === 0 && Order::$reads === 0, 'A9 the release button pressed on a page left open, after it was released: nothing is read or written');
    $released();
    check(Adapter::moveNextPayment(701, $short, '2026-12-20 10:30:00') === ['moved' => false, 'code' => 'not_held'] && Sub::$rows[701]->next_payment_date === $short, 'A10 the next payment date of a released subscription is never changed');

    // 讀不到就不放行：改好日期之後剛好讀不到那一列。
    $db = fresh(subRow('2026-12-15 09:00:00', '2026-12-15 15:30:00')); import(); asEarlierVersion('2026-12-15 15:30:00'); Sub::$failFindAt = 4;
    $result = Adapter::release(701);
    check($result['code'] === 'first_period_unreadable' && CoreGate::$released === [] && Sub::$rows[701]->next_payment_date === '2026-12-16 09:00:00' && str_contains($result['message'], '下次扣款時間 2026-12-16 09:00:00'),
        'R15 the row cannot be read back after the date was moved: not released');
    check(Adapter::release(701)['success'] && recorded() === $day(1) && CoreRun::tick(701, '2026-12-16 09:00:00') === 'charged', 'R15 releasing again records it and releases, charged on the date');

    // ── U 匯入到一半、留在閘門的那一筆（沒有對應表，首期長度也還沒寫）：再匯一次之前，兩條放行路都擋 ──
    $half = static function () use ($start, $short): void { fresh(subRow($start, $short)); CoreGate::$loseRef = true; import(); CoreGate::$loseRef = false; };
    $press = static fn (): array => CoreGate::release(701, ['expected_next_payment_date' => '2026-12-16 10:30:00']);
    $half();
    check(messages() === ['hold_rejected:import_gate_ref_unrecorded'] && !isset($GLOBALS['wpdb']->maps['fp|subscription|501']) && recorded() === null && CoreGate::is_held(Sub::$rows[701]),
        'U1 (the case) held, not in the map, the length of the first period not written');
    $answer = $press(); $said = (string)$answer['message'];
    check(!$answer['success'] && CoreGate::$released === [] && CoreGate::is_held(Sub::$rows[701]) && Sub::$rows[701]->next_payment_date === $short && Store::$writes === 0,
        'U2 release pressed on its page before importing again: not released, nothing is written');
    check(str_contains($said, '匯入到一半') && str_contains($said, '新站訂單 #9000') && str_contains($said, '選「忽略已匯入」，把同一份訂閱套件再匯入一次') && str_contains($said, '匯好再回來按「放行」')
        && str_contains($said, '訂閱垃圾桶') && preg_match('/[a-z]+_[a-z]+/', $said) !== 1, 'U2 the sentence says why and what to press, no code in it: ' . $said);
    $cli = Adapter::release(701);
    check($cli['code'] === 'import_not_finished' && $cli['message'] === $said && !str_contains($cli['message'], '詳情頁') && CoreGate::$released === [], 'U3 the command refuses with the same sentence and does not send the store to that page');
    import();
    check(count(Sub::$rows) === 1 && str_starts_with(messages()[0] ?? '', 'adopted') && (int)($GLOBALS['wpdb']->maps['fp|subscription|501']->target_id ?? 0) === 701 && recorded() === $day(6),
        'U4 importing the same package again goes on with that row and writes the length');
    check($press()['success'] && CoreRun::tick(701, $short) === 'charged' && CoreRun::tick(701, $short) === 'not_due' && CoreRun::$charged[701] === [$short], 'U4 then it can be released, and is charged on the date, once');

    $db = fresh(subRow($start, $short)); $db->failMapWrite = true; import(); $db->failMapWrite = false;
    check(str_starts_with(messages()[0] ?? '', 'blocked:map_write_failed') && !isset($db->maps['fp|subscription|501']) && recorded() === $day(6) && CoreGate::has_recorded_import(701), 'U5 (control) the reference is recorded, only the map row is missing');
    $cli = Adapter::release(701);
    check($cli['code'] === 'not_imported' && str_contains($cli['message'], '匯入報告裡有這一筆的，照那一列寫的下一步做') && CoreGate::$released === [], 'U5 the command points to the report row: ' . $cli['message']);
    check($press()['success'] && CoreRun::tick(701, $short) === 'charged', 'U5 released from its page as before, charged on the date');

    $ask = static fn (array $facts = ['recorded_import_ref' => null], array $earlier = []): array => array_column((array)Adapter::releaseBlockers($earlier, 701, $facts + ['next_payment_date' => '2026-12-16 10:30:00']), 'code');
    $half();
    check($ask() === ['import_not_finished'] && $ask(['recorded_import_ref' => null], [['code' => 'other', 'message' => 'x']]) === ['other', 'import_not_finished'], 'U6 what another plugin said stays first');
    check($ask([]) === [], 'U7 a core that does not say whether the reference is recorded: not blocked');
    check($ask(['recorded_import_ref' => 'job41:woo-sub:501']) === [], 'U7 the reference is recorded: not blocked');
    foreach (['released' => ['status' => 'active', 'hold_reason' => null, 'pause_source' => null], 'in the trash' => ['soft_deleted_at' => '2026-12-15 13:00:00'], 'without a first order' => ['initial_order_id' => 0]] as $what => $state) {
        $half(); foreach ($state as $key => $value) { Sub::$rows[701]->$key = $value; }
        check($ask() === [], "U7 {$what}: not blocked");
    }
    $half(); unset($GLOBALS['wpdb']->maps['fp|order|900']);
    check($ask() === [], 'U7 a first order this plugin did not import: not blocked');
    $half(); Sub::$rows = [];
    check($ask() === [], 'U7 no such subscription: not blocked');
    $half(); Sub::$failFind = true;
    check($ask() === ['subscription_unreadable'], 'U8 the subscription cannot be read: not released');
    $half(); $GLOBALS['wpdb']->failOrderMap = true;
    $answer = $press();
    check($ask() === ['import_map_unreadable'] && !$answer['success'] && !str_contains($answer['message'], 'order-secret') && CoreGate::is_held(Sub::$rows[701]), 'U8 the map of the first order cannot be read: not released');
    $GLOBALS['wpdb']->failOrderMap = false;
    check($ask() === ['import_not_finished'], 'U8 readable again: the reason is back');

    // ── T 再匯正要改下次扣款時間，指令剛好先放行完：不改已放行的那一筆，對應表留著放行時記的，報告寫已放行 ──
    $db = fresh(subRow('2026-12-15 09:00:00', '2026-12-15 15:30:00')); import(); asEarlierVersion('2026-12-15 15:30:00');
    $won = null; $kept = null;
    Sub::$beforeUpdate = static function () use (&$won, &$kept): void { $won = Adapter::release(701)['success']; $kept = [extra(), (array)Sub::$rows[701], recorded()]; };
    import();
    check($won === true && messages() === ['existing:released_kept'] && [extra(), (array)Sub::$rows[701], recorded()] === $kept, 'T1 the row, the map and the length stay as the release left them: ' . implode('|', messages()));
    check(str_contains(report(), '已放行') && !str_contains(report(), '不能放行') && !str_contains(report(), '留在匯入閘門') && CoreRun::tick(701, '2026-12-16 09:00:00') === 'charged' && count(CoreRun::$charged[701]) === 1,
        'T1 the report says it was released, and it is charged once: ' . report());

    // ── S 訂閱詳情頁 ──
    $screen = class_exists(Screen::class);
    check($screen, 'S0 the release screen exists');
    if ($screen) {
        $post = static function (array $over = [], string $method = 'POST'): void {
            $_SERVER['REQUEST_METHOD'] = $method;
            $_GET = ['page' => 'ys-ec-subscriptions', 'id' => '701'];
            $_POST = $over + ['ys_ec_sub_action' => 'import_release', 'subscription_id' => '701', '_wpnonce' => 'nonce:ys_ec_subscription_action', 'expected_next_payment_date' => '2026-12-16 10:30:00'];
            Screen::beforeRelease();
        };
        $core = static fn (string $next = '2026-12-16 10:30:00'): array => CoreGate::release(701, ['expected_next_payment_date' => $next]);
        $early = static function () use ($start, $short): void { fresh(subRow($start, $short)); import(); asEarlierVersion($short); };

        $early(); $post();
        check(recorded() === $day(6) && CoreGate::$released === [] && $core()['success'] && CoreRun::tick(701, $short) === 'charged', 'S1 pressing release once: written first, then the core releases it, charged on the date');
        foreach (['nonce' => [['_wpnonce' => 'nonce:other']], 'action' => [['ys_ec_sub_action' => 'pause']], 'date on the page' => [['expected_next_payment_date' => '2026-12-17 10:30:00']],
            'id' => [['subscription_id' => '701 or 1']], 'method' => [[], 'GET']] as $what => $args) {
            $early(); $post(...$args);
            check(Store::$writes === 0 && CoreGate::$released === [], "S2 another {$what}: nothing is written");
        }
        $early(); $GLOBALS['admin'] = false; $post();
        check(Store::$writes === 0, 'S2 without the permission: nothing is written');
        $GLOBALS['admin'] = true;
        $early(); $post([], 'GET'); $answer = $core();
        check(!$answer['success'] && str_contains($answer['message'], '還沒記下') && CoreGate::is_held(Sub::$rows[701]), 'S3 released by another way before it is written: the core is told not to');
        $early(); Store::$refuse = true; $post(); $answer = $core();
        check(!$answer['success'] && str_contains($answer['message'], '再按一次「放行」') && CoreGate::is_held(Sub::$rows[701]), 'S4 the write fails: not released, the reason is what the core shows');

        $early(); Sub::$failFind = true; $post(); $answer = $core();
        check(!$answer['success'] && CoreGate::is_held(Sub::$rows[701]) && recorded() === null && str_contains($answer['message'], '讀不到這筆訂閱') && str_contains($answer['message'], '重新整理')
            && str_contains($answer['message'], '再按一次「放行」') && !str_contains($answer['message'], 'find-secret'), 'B1 the subscription cannot be read when the button is pressed: not released, the message says to reload and press again');
        Sub::$failFind = false; $post();
        check($core()['success'] && recorded() === $day(6) && CoreRun::tick(701, $short) === 'charged', 'B1 pressing again releases it, charged on the date');
        $blocked = static function (array $earlier): array { Sub::$failFind = true; $list = Adapter::releaseBlockers($earlier, 701, ['next_payment_date' => '2026-12-16 10:30:00', 'renewal_shipping_total' => '999.00']); Sub::$failFind = false; return array_column($list, 'code'); };
        $early();
        check($blocked([['code' => 'other', 'message' => 'x']]) === ['other', 'subscription_unreadable', 'shipping_diff_unconfirmed'], 'B2 what another plugin said stays first, the other checks still run');

        $note = static function (array $get = []): string {
            $_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = [];
            $_GET = $get + ['page' => 'ys-ec-subscriptions', 'id' => '701'];
            ob_start(); Screen::note(); return (string)ob_get_clean();
        };
        fresh(subRow('2026-12-15 09:00:00', '2026-12-15 15:30:00')); import();
        $html = $note();
        check(str_contains($html, '舊站的下次扣款時間是 2026-12-15 15:30:00，新站的是 2026-12-16 09:00:00（晚 17 小時 30 分）') && str_contains($html, '新站的下次扣款時間最早只能排在開始日滿 1 天')
            && str_contains($html, '照新站現在的訂閱設定，2026-12-16 09:00:00 之後一小時內扣款'), 'S5 above the button: both times, how much later and why');
        check(str_contains($html, 'id="ys-cwci-release-note"') && str_contains($html, 'import_release'), 'S5 the script moves it above the release form');
        Schedule::timing('3', '0', false);
        check(str_contains($note(), '放行後一小時內建續約訂單並扣款。付首期的當天不會再扣款，最早 2026-12-16。') && !str_contains($note(), '2026-12-16 09:00:00 之後'), 'S5 a site that charges when the order is created: the same place says so');
        Schedule::timing();
        check($note(['id' => '999']) === '' && $note(['page' => 'other']) === '' && $note(['id' => '']) === '', 'S6 other pages and other subscriptions: nothing');
        Adapter::release(701);
        check($note() === '', 'S6 released: nothing');
        asEarlierVersion('2026-12-15 15:30:00'); Sub::$rows[701]->status = 'suspended'; Sub::$rows[701]->hold_reason = 'paused'; Sub::$rows[701]->pause_source = 'import';
        check(str_contains($note(), '把這份訂閱套件再匯入一次') && str_contains($note(), '2026-12-16 09:00:00'), 'S7 imported by an earlier version and not moved yet: what to press and what will happen');
        fresh(subRow($start, '2026-12-17 09:00:00')); import();
        check($note() === '', 'S8 a full first period: nothing');

        fresh(subRow($start, $short)); import();
        $listed = static fn (?array $timing): array => (new \ReflectionMethod(\YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand::class, 'firstPeriodLines'))->invoke(null, [701 => Adapter::firstPeriodShown(701),
            702 => ['kind' => 'under_day', 'start' => '2026-12-15 09:00:00', 'from' => '2026-12-15 15:30:00', 'next_payment_date' => '2026-12-16 09:00:00', 'pending' => false]], 5, $timing);
        $lines = $listed(Adapter::renewalTiming());
        check(count($lines) === 3 && str_contains($lines[0], '2 of 5') && str_contains($lines[1], '#701 starts 2026-12-10 09:00:00, next payment date 2026-12-16 10:30:00 as on the source site: charged on the first hourly run after 2026-12-16 10:30:00.')
            && str_contains($lines[2], 'source site 2026-12-15 15:30:00, target site 2026-12-16 09:00:00 (17h 30m later') && str_ends_with($lines[2], 'charged on the first hourly run after 2026-12-16 09:00:00.'), 'S9 the command lists them before asking, with the time each is charged');
        check(str_ends_with($listed(['lead' => 3, 'delay' => 0, 'anchored' => false])[1], 'source site: renewal order created and charged on the first hourly run after release.')
            && str_ends_with($listed(['lead' => 3, 'delay' => 5, 'anchored' => false])[1], 'source site: renewal order created on the first hourly run after release, charged 5 day(s) later.')
            && str_ends_with($listed(['lead' => 0, 'delay' => 2, 'anchored' => false])[1], 'source site: renewal order created on the first hourly run after 2026-12-16 10:30:00, charged 2 day(s) later.')
            && str_ends_with($listed(null)[1], 'source site: the YS CART subscription settings decide the day it is charged.'), 'S9 the line follows the settings of the site');

        // 整支指令：問之前就寫哪時候扣款；同一行再跑一次，首期的紀錄還在。
        $command = static function (): array { \WP_CLI::$out = []; (new \YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand())->subscription_release(['701'], ['yes' => true]); return \WP_CLI::$out; };
        fresh(subRow($start, $short)); import(); asEarlierVersion($short);
        $out = $command();
        $line = array_search('  #701 starts 2026-12-10 09:00:00, next payment date 2026-12-16 10:30:00 as on the source site: charged on the first hourly run after 2026-12-16 10:30:00.', $out, true);
        check(is_int($line) && $line < array_search('confirm:Release 1', $out, true) && end($out) === 'success:1 subscription(s) released.' && recorded() === $day(6), 'S10 the whole command: when it is charged comes before the question, then it is released');
        Sub::$rows[701]->next_payment_date = '2026-12-23 10:30:00'; $GLOBALS['clock'] = '2026-12-16 12:00:00';
        try { $command(); } catch (\RuntimeException) {}
        check(recorded() === $day(6), 'S10 the same command again while that period waits to be charged: the length of the first period stays');
    }

    echo "Subscription first period: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
