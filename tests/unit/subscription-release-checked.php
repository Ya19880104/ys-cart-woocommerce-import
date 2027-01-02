<?php
/** Release on a core whose subscription model tells a missing row from a failed query (find_fresh_checked()). */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $kind): string { return '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }

    final class CheckedDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        /** @var array<int, object> */
        public array $maps = [];
        public function prepare(string $sql, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            foreach ($args as $arg) {
                $sql = preg_replace_callback('/%[sdf]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1);
            }
            return $sql;
        }
        public function get_results(string $sql, mixed $output = null): array {
            if (preg_match('/target_id = ([0-9]+) ORDER BY id ASC LIMIT [0-9]+\z/', $sql, $t) !== 1) { throw new \RuntimeException('unexpected read ' . $sql); }
            return array_values(array_filter($this->maps, static fn (object $row): bool => (int)$row->target_id === (int)$t[1]));
        }
        public function update(string $table, array $data, array $where): int { return 1; }
    }
}

namespace YangSheep\Ecommerce\Services\Subscription {
    final class YSSubscriptionImportGate {
        public static array $releases = [];
        public static function hold(int $id, array $context): array { return ['success' => true, 'code' => 'import_gate_held']; }
        public static function release(int $id, array $context): array {
            self::$releases[] = $id;
            return ['success' => true, 'code' => 'import_gate_released', 'message' => '已放行', 'facts' => ['decision' => 'on_schedule']];
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSSubscription {
        /** @var array<int, mixed> answers of find_fresh_checked() by id */
        public static array $checked = [];
        public static int $finds = 0;
        public static function find(int $id): ?object { self::$finds++; return (object)['id' => $id, 'fulfillment_contract_kind' => 'physical', 'renewal_shipping_total' => '160.00']; }
        public static function find_fresh_checked(int $id): mixed {
            return array_key_exists($id, self::$checked) ? self::$checked[$id] : ['status' => 'missing', 'subscription' => null, 'error' => ''];
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSSubscription as Row;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate as Gate;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate as Adapter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'Subscriptions/YSCwciSubscriptionMapper.php', 'Subscriptions/YSCwciFirstPeriod.php', 'Subscriptions/YSCwciImportGate.php',
        'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/YSCwciDeliveryTime.php', 'Subscriptions/YSCwciSubscriptionNote.php', 'Subscriptions/YSCwciSubscriptionImporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function fresh(): void {
        $db = $GLOBALS['wpdb'] = new CheckedDb();
        $db->maps[] = (object)['id' => 1, 'source_fingerprint' => 'fp', 'entity' => 'subscription', 'source_id' => '501', 'target_id' => 701, 'target_type' => 'ys_subscription',
            'extra_json' => json_encode(['import_gate' => 'held', 'import_ref' => 'job41:woo-sub:501', 'next_payment_date' => '2027-01-05 10:30:00',
                'fulfillment_bind' => ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => '120.00', 'woo_shipping_total' => '160.00']])];
        Gate::$releases = []; Row::$checked = []; Row::$finds = 0;
    }
    $found = static fn (string $total): array => ['status' => 'found', 'subscription' => (object)['id' => 701, 'fulfillment_contract_kind' => 'physical', 'renewal_shipping_total' => $total], 'error' => ''];

    fresh(); Row::$checked[701] = $found('160.00');
    check(Adapter::release(701)['code'] === 'import_gate_released' && Gate::$releases === [701], 'K1 a row that was read is checked and released');
    check(Row::$finds === 0, 'K2 find() is not used when the core can tell a missing row from a failed query');
    fresh(); Row::$checked[701] = $found('120.00');
    check(Adapter::release(701)['code'] === 'renewal_shipping_changed' && Gate::$releases === [], 'K3 its renewal shipping is compared');
    fresh(); Row::$checked[701] = ['status' => 'error', 'subscription' => null, 'error' => 'lookup_sql_error'];
    check(Adapter::release(701)['code'] === 'fulfillment_unknown' && Gate::$releases === [], 'K4 a failed query is not released');
    fresh();
    check(Adapter::release(701)['code'] === 'import_gate_released' && Gate::$releases === [701], 'K5 a missing row is left to the gate, which answers for it');
    foreach (['yes', null, ['status' => 'found', 'subscription' => 'row'], ['status' => 'found', 'subscription' => null], ['status' => 'other']] as $i => $answer) {
        fresh(); Row::$checked[701] = $answer;
        check(Adapter::release(701)['code'] === 'fulfillment_unknown' && Gate::$releases === [], "K6.{$i} an answer that cannot be read is not released");
    }

    echo "Subscription release checked: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
