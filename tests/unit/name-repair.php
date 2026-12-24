<?php
/**
 * Name order repair (YSCwciNameRepair and `wp ys-wc-import name-order`) with fake core models, fake wpdb and fake WP-CLI.
 * Made-up names only. Run: php tests/unit/name-repair.php
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Models {
    final class YSOrder
    {
        public static array $rows = [];
        public static array $updates = [];
        public static bool $refuse = false;
        public static bool $drop = false;
        public static function table(): string { return 'wp_ys_ec_orders'; }
        public static function find(int $id): ?object { return isset(self::$rows[$id]) ? (object)self::$rows[$id] : null; }
        public static function update(int $id, array $data): bool
        {
            self::$updates[] = [$id, $data];
            if (self::$refuse) { return false; }
            if (!self::$drop) { self::$rows[$id] = $data + self::$rows[$id]; }
            return true;
        }
    }
    final class YSCustomer
    {
        public static array $rows = [];
        public static array $updates = [];
        public static bool $drop = false;
        public static function find(int $id): ?object { return isset(self::$rows[$id]) ? (object)self::$rows[$id] : null; }
        public static function update(int $id, array $data): bool
        {
            self::$updates[] = [$id, $data];
            if (!self::$drop) { self::$rows[$id] = $data + self::$rows[$id]; }
            return true;
        }
    }
    final class YSInvoice
    {
        public static array $rows = [];
        public static array $updates = [];
        public static function find(int $id): ?object { return isset(self::$rows[$id]) ? (object)self::$rows[$id] : null; }
        public static function find_by_order(int $orderId): array
        {
            return array_values(array_map(static fn (array $r): object => (object)$r, array_filter(self::$rows, static fn (array $r): bool => $r['order_id'] === $orderId)));
        }
        public static function update(int $id, array $data): bool { self::$updates[] = [$id, $data]; self::$rows[$id] = $data + self::$rows[$id]; return true; }
    }
    final class YSSubscription
    {
        public static array $rows = [];
        public static function find(int $id): ?object { return isset(self::$rows[$id]) ? (object)self::$rows[$id] : null; }
    }
}

namespace YangSheep\Ecommerce\Services\Shipping {
    use YangSheep\Ecommerce\Models\YSOrder;

    final class YSShippingDispatchAuthority
    {
        public static array $calls = [];
        public static bool $busy = false;
        public static function with_order_serialization(int $id, callable $fn): array
        {
            self::$calls[] = ['serial', $id];
            return self::$busy ? ['guard' => false, 'reason' => 'busy', 'result' => null] : ['guard' => true, 'result' => $fn()];
        }
        public static function with_order_guard(int $id, callable $fn): array
        {
            self::$calls[] = ['guard', $id];
            $before = YSOrder::$rows;
            try {
                return ['guard' => true, 'result' => $fn()];
            } catch (\Throwable $e) {
                YSOrder::$rows = $before;   // the transaction rolls back
                throw $e;
            }
        }
    }
    final class YSOrderDestinationRevision
    {
        /** order ids that have a shipping label or have shipped */
        public static array $locked = [];
        public static array $applied = [];
        public static function recipient_refusal(object $row, bool $checkLabel = true): ?array
        {
            return in_array((int)$row->id, self::$locked, true) ? ['code' => 'x', 'message' => 'locked', 'status' => 409] : null;
        }
        public static function mismatch_refusal(object $row, bool $customer = false): ?array { return null; }
        public static function apply_locked(object $row, array $patch): array
        {
            self::$applied[] = [(int)$row->id, $patch];
            YSOrder::$rows[(int)$row->id]['shipping_name'] = $patch['recipient_name'];
            return ['ok' => true, 'needs_write' => true];
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSCustomer;
    use YangSheep\Ecommerce\Models\YSInvoice;
    use YangSheep\Ecommerce\Models\YSOrder;
    use YangSheep\Ecommerce\Models\YSSubscription;
    use YangSheep\Ecommerce\Services\Shipping\YSOrderDestinationRevision as Revision;
    use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority as Authority;
    use YangSheep\YsCartWooImport\YsCart\YSCwciNameRepair as Repair;

    define('ABSPATH', __DIR__ . '/');
    final class CliStop extends \RuntimeException {}
    final class WP_CLI
    {
        public static array $out = [];
        public static function log(string $m): void { self::$out[] = 'log:' . $m; }
        public static function success(string $m): void { self::$out[] = 'success:' . $m; }
        public static function warning(string $m): void { self::$out[] = 'warning:' . $m; }
        public static function error(string $m): void { self::$out[] = 'error:' . $m; throw new CliStop($m); }
    }
    final class WP_Error {}
    function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }
    function do_action(string $hook, mixed ...$args): void { $GLOBALS['actions'][] = [$hook, $args]; }
    function get_userdata(int $id): object|false { return isset($GLOBALS['users'][$id]) ? (object)$GLOBALS['users'][$id] : false; }
    function wp_update_user(array $data): int|WP_Error { $GLOBALS['user_updates'][] = $data; $GLOBALS['users'][$data['ID']]['display_name'] = $data['display_name']; return $data['ID']; }

    final class RepairDb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $maps = [];
        public array $reads = [];
        public function prepare(string $sql, mixed ...$args): string
        {
            foreach ($args as $arg) { $sql = preg_replace_callback('/%[sd]/', static fn (): string => is_int($arg) ? (string)$arg : "'" . $arg . "'", $sql, 1); }
            return $sql;
        }
        public function get_results(string $sql): array
        {
            if (preg_match("/FROM wp_ys_wc_migration_maps WHERE entity = '([a-z_]+)' AND target_type = '([a-z_]+)' AND id > (\\d+) ORDER BY id ASC LIMIT (\\d+)/", $sql, $m) !== 1) {
                throw new \RuntimeException('unexpected read ' . $sql);
            }
            $rows = array_filter($this->maps, static fn (array $r): bool => $r['entity'] === $m[1] && $r['target_type'] === $m[2] && $r['id'] > (int)$m[3]);
            usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
            return array_map(static fn (array $r): object => (object)$r, array_slice($rows, 0, (int)$m[4]));
        }
        public function get_row(string $sql): ?object
        {
            $this->reads[] = $sql;
            if (preg_match('/FROM wp_ys_ec_orders WHERE id = (\d+)/', $sql, $m) !== 1) { throw new \RuntimeException('unexpected row read'); }
            return YSOrder::find((int)$m[1]);
        }
    }

    $pass = 0;
    $fail = 0;
    function check(bool $ok, string $label): void
    {
        global $pass, $fail;
        if ($ok) { $pass++; return; }
        $fail++;
        echo "FAIL {$label}\n";
    }

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciNameRepair.php'] as $file) {
        require $root . '/src/' . $file;
    }
    $cliSource = (string)file_get_contents($root . '/src/Cli/YSCwciTokenCommand.php');

    $fresh = static function (): RepairDb {
        global $wpdb;
        $wpdb = new RepairDb();
        YSOrder::$rows = [
            11 => ['id' => 11, 'order_number' => 'A11', 'status' => 'processing', 'billing_name' => '小明 王', 'orderer_name' => '小明 王', 'shipping_name' => '美 張簡'],
            12 => ['id' => 12, 'order_number' => 'A12', 'status' => 'completed', 'billing_name' => '怡君 林', 'orderer_name' => '怡君 林', 'shipping_name' => '怡君 林'],
            13 => ['id' => 13, 'order_number' => 'A13', 'status' => 'processing', 'billing_name' => '王小明', 'orderer_name' => 'Amy Lin', 'shipping_name' => 'Lin 小明'],
            14 => ['id' => 14, 'order_number' => 'A14', 'status' => 'processing', 'billing_name' => '修 歐陽', 'orderer_name' => '修 歐陽', 'shipping_name' => ''],
            99 => ['id' => 99, 'order_number' => 'N99', 'status' => 'processing', 'billing_name' => '小華 陳', 'orderer_name' => '小華 陳', 'shipping_name' => '小華 陳'],
        ];
        YSOrder::$updates = []; YSOrder::$refuse = false; YSOrder::$drop = false;
        YSCustomer::$rows = [
            21 => ['id' => 21, 'user_id' => 301, 'billing_name' => '小明 王', 'shipping_name' => '', 'display_name' => '小明 王'],
            22 => ['id' => 22, 'user_id' => 302, 'billing_name' => 'Amy Lin', 'shipping_name' => '王小明', 'display_name' => 'amy'],
            23 => ['id' => 23, 'user_id' => 303, 'billing_name' => '淑芬 陳', 'shipping_name' => '淑芬 陳', 'display_name' => '淑芬 陳'],
        ];
        YSCustomer::$updates = []; YSCustomer::$drop = false;
        $GLOBALS['users'] = [301 => ['display_name' => '小明 王'], 302 => ['display_name' => 'amy'], 303 => ['display_name' => 'shufen']];
        $GLOBALS['user_updates'] = []; $GLOBALS['actions'] = [];
        YSInvoice::$rows = [
            31 => ['id' => 31, 'order_id' => 12, 'buyer_type' => 'personal', 'buyer_name' => '怡君 林', 'raw_response' => '{"source":"woocommerce"}'],
            32 => ['id' => 32, 'order_id' => 12, 'buyer_type' => 'company', 'buyer_name' => '好 公司', 'raw_response' => '{"source":"woocommerce"}'],
            33 => ['id' => 33, 'order_id' => 11, 'buyer_type' => 'personal', 'buyer_name' => '小明 王', 'raw_response' => '{"provider":"giveme"}'],
        ];
        YSInvoice::$updates = [];
        YSSubscription::$rows = [
            41 => ['id' => 41, 'fulfillment_profile' => json_encode(['billing' => ['name' => '小明 王']], JSON_UNESCAPED_UNICODE)],
            42 => ['id' => 42, 'fulfillment_profile' => json_encode(['billing' => ['name' => '王小明']], JSON_UNESCAPED_UNICODE)],
            43 => ['id' => 43, 'fulfillment_profile' => null],
        ];
        Revision::$locked = [12]; Revision::$applied = [];
        Authority::$calls = []; Authority::$busy = false;
        $id = 0;
        foreach ([[12, 'order'], [11, 'order'], [13, 'order'], [14, 'order'], [11, 'order'], [21, 'customer'], [22, 'customer'], [23, 'customer'],
            [41, 'subscription'], [42, 'subscription'], [43, 'subscription']] as [$target, $entity]) {
            $wpdb->maps[] = ['id' => ++$id, 'entity' => $entity, 'target_type' => 'ys_' . $entity, 'target_id' => $target];
        }
        $wpdb->maps[] = ['id' => ++$id, 'entity' => 'order', 'target_type' => 'ys_refund', 'target_id' => 99];
        return $wpdb;
    };

    // ── plan: read only ──
    $db = $fresh();
    $before = [YSOrder::$rows, YSCustomer::$rows, YSInvoice::$rows];
    $plan = Repair::plan();
    check([YSOrder::$rows, YSCustomer::$rows, YSInvoice::$rows] === $before && YSOrder::$updates === [] && YSCustomer::$updates === [] && Revision::$applied === [],
        'P1 the plan writes nothing');
    check(array_column($plan['orders'], 'id') === [11, 14, 12], 'P2 only imported orders, each once; not shipped first, then by id (order 13 is already fine, 99 is not an order map)');
    check(($plan['orders'][0]['changes'] ?? null) === ['billing_name' => ['小明 王', '王小明'], 'orderer_name' => ['小明 王', '王小明'], 'shipping_name' => ['美 張簡', '張簡美']]
        && ($plan['orders'][0]['unshipped'] ?? null) === true, 'P3 an unshipped order changes billing, orderer and recipient');
    check(($plan['orders'][2]['changes'] ?? null) === ['billing_name' => ['怡君 林', '林怡君'], 'orderer_name' => ['怡君 林', '林怡君']]
        && ($plan['orders'][2]['kept'] ?? null) === ['shipping_name'] && ($plan['orders'][2]['unshipped'] ?? null) === false,
        'P4 a shipped order keeps its recipient (listed as kept) and changes billing and orderer');
    check(($plan['orders'][1]['changes'] ?? null) === ['billing_name' => ['修 歐陽', '歐陽修'], 'orderer_name' => ['修 歐陽', '歐陽修']], 'P5 compound surname; an empty recipient is left alone');
    check(array_column($plan['customers'], 'id') === [21, 23] && ($plan['customers'][0]['changes'] ?? null) === ['billing_name' => ['小明 王', '王小明'], 'display_name' => ['小明 王', '王小明']]
        && ($plan['customers'][1]['user_id'] ?? 0) === 303, 'P6 members: only names still in the old form; English and already joined ones stay');
    check(array_column($plan['invoices'], 'id') === [31] && ($plan['invoices'][0]['changes'] ?? null) === ['buyer_name' => ['怡君 林', '林怡君']],
        'P7 invoice records: only imported personal ones (a company title and a record made on this site stay)');
    check($plan['subscriptions'] === [['id' => 41, 'from' => '小明 王', 'to' => '王小明']], 'P8 subscriptions with an old-form recipient in the bound details are listed only');

    // ── apply ──
    $writable = array_values(array_filter($plan['orders'], static fn (array $o): bool => $o['changes'] !== []));
    $done = Repair::apply(['orders' => $writable, 'customers' => $plan['customers'], 'invoices' => $plan['invoices']]);
    check($done === ['written' => ['orders' => 3, 'customers' => 2, 'invoices' => 1], 'refused' => []], 'A1 everything planned is written');
    check(YSOrder::$rows[11]['billing_name'] === '王小明' && YSOrder::$rows[11]['orderer_name'] === '王小明' && YSOrder::$rows[11]['shipping_name'] === '張簡美'
        && YSOrder::$rows[12]['shipping_name'] === '怡君 林' && YSOrder::$rows[12]['billing_name'] === '林怡君' && YSOrder::$rows[14]['billing_name'] === '歐陽修',
        'A2 order names written; the shipped recipient untouched');
    check(Revision::$applied === [[11, ['recipient_name' => '張簡美']]] && !in_array('shipping_name', array_merge(...array_map(static fn (array $u): array => array_keys($u[1]), YSOrder::$updates)), true),
        'A3 the recipient goes only through the controlled recipient write, never the plain order write');
    check(Authority::$calls === [['serial', 11], ['guard', 11], ['serial', 14], ['guard', 14], ['serial', 12], ['guard', 12]]
        && count(array_filter($db->reads, static fn (string $q): bool => str_contains($q, 'FOR UPDATE'))) === 3, 'A4 each order is written under the order lock, read FOR UPDATE');
    check(($GLOBALS['actions'] ?? []) === [['ys_ec_order_destination_revised', [11, 'import_name_order', ['recipient_name' => '美 張簡'], ['recipient_name' => '張簡美']]]],
        'A5 a changed recipient sends the same notice as the admin recipient change; billing-only changes do not');
    check(YSCustomer::$rows[21]['billing_name'] === '王小明' && YSCustomer::$rows[21]['display_name'] === '王小明' && YSCustomer::$rows[23]['shipping_name'] === '陳淑芬'
        && $GLOBALS['user_updates'] === [['ID' => 301, 'display_name' => '王小明']], 'A6 members written; the account display name only where it was the same old value');
    check(YSInvoice::$rows[31]['buyer_name'] === '林怡君' && YSInvoice::$rows[32]['buyer_name'] === '好 公司' && YSInvoice::$rows[33]['buyer_name'] === '小明 王', 'A7 invoice record written');
    $again = Repair::plan();
    check(array_filter($again['orders'], static fn (array $o): bool => $o['changes'] !== []) === [] && $again['customers'] === [] && $again['invoices'] === [],
        'A8 a second run finds nothing to change');

    // ── guards ──
    $db = $fresh();
    $plan = Repair::plan();
    YSOrder::$rows[11]['billing_name'] = '王大明';   // changed after the list was made
    $done = Repair::apply(['orders' => [$plan['orders'][0]], 'customers' => [], 'invoices' => []]);
    check($done['refused'] === ['order #A11 changed_meanwhile'] && YSOrder::$updates === [] && Revision::$applied === [] && YSOrder::$rows[11]['shipping_name'] === '美 張簡',
        'G1 a value changed after the list is not written (nothing in that order)');
    $db = $fresh();
    $plan = Repair::plan();
    Revision::$locked = [11];   // a shipping label made after the list
    $done = Repair::apply(['orders' => [$plan['orders'][0]], 'customers' => [], 'invoices' => []]);
    check($done['refused'] === ['order #A11 recipient_locked'] && YSOrder::$updates === [] && YSOrder::$rows[11]['billing_name'] === '小明 王', 'G2 a recipient locked meanwhile stops the whole order');
    $db = $fresh();
    $plan = Repair::plan();
    YSOrder::$refuse = true;
    $done = Repair::apply(['orders' => [$plan['orders'][0]], 'customers' => [], 'invoices' => []]);
    check($done['refused'] === ['order #A11 write_failed'] && YSOrder::$rows[11]['shipping_name'] === '美 張簡' && ($GLOBALS['actions'] ?? []) === [],
        'G3 a refused order write rolls back the recipient too and sends no notice');
    $db = $fresh();
    $plan = Repair::plan();
    YSOrder::$drop = true;
    $done = Repair::apply(['orders' => [$plan['orders'][1]], 'customers' => [], 'invoices' => []]);
    check($done['refused'] === ['order #A14 write_failed'] && YSOrder::$rows[14]['billing_name'] === '修 歐陽', 'G6 an order write that does not read back is reported');
    $db = $fresh();
    $plan = Repair::plan();
    Authority::$busy = true;
    $done = Repair::apply(['orders' => [$plan['orders'][0]], 'customers' => [], 'invoices' => []]);
    check($done['refused'] === ['order #A11 order_busy'] && YSOrder::$updates === [], 'G4 an order busy with another action is skipped');
    $db = $fresh();
    $plan = Repair::plan();
    YSCustomer::$drop = true;
    $done = Repair::apply(['orders' => [], 'customers' => [$plan['customers'][0]], 'invoices' => []]);
    check($done['refused'] === ['customer 21 read_back_mismatch'] && $GLOBALS['user_updates'] === [], 'G5 a member write that does not read back is reported; the account is not touched');

    // ── command wiring ──
    check(str_contains($cliSource, '@subcommand name-order') && str_contains($cliSource, "if ((\$assoc['yes'] ?? false) !== true) {")
        && str_contains($cliSource, '$done = YSCwciNameRepair::apply(') && strpos($cliSource, 'YSCwciNameRepair::plan()') < strpos($cliSource, 'YSCwciNameRepair::apply('),
        'W1 the command lists first and writes only with --yes');

    echo "Name repair: {$pass} PASS / {$fail} FAIL\n";
    exit($fail === 0 ? 0 : 1);
}
