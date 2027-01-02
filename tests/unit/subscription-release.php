<?php
/** `wp ys-wc-import subscription-release`: releases imported subscriptions through the core import gate only. */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('WP_CLI', true);
    function current_time(string $kind): string { return '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    /** A test switches it on to read the multisite wording. */
    function is_multisite(): bool { return !empty($GLOBALS['ysTestMultisite']); }

    final class ReleaseDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        /** @var array<int, object> */
        public array $maps = [];
        public array $writes = [];
        public function prepare(string $sql, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            foreach ($args as $arg) {
                $sql = preg_replace_callback('/%[sdf]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1);
            }
            return $sql;
        }
        /** Every map query, so the fixed order can be checked. */
        public array $sqls = [];
        /** No map table on this site: a map read fails with the error wpdb gives for a missing table. */
        public bool $noTable = false;
        /** The table check fails as well. */
        public bool $failShow = false;
        /** The table check throws instead of answering. */
        public bool $throwShow = false;
        /** Other tables on this site (the map table is there unless $noTable). */
        public array $otherTables = [];
        /** Map reads of these targets fail; with any listed, each read clears the last error first, as wpdb does. */
        public array $failTargets = [];
        /** As wpdb: `_`, `%` and the backslash are escaped for LIKE. */
        public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }
        /**
         * The table check, as wpdb and MySQL run it: the last error is cleared first; LIKE takes `_` as any one character and `%` as
         * any run unless escaped with a backslash; the first match in name order is the answer, no match is no row.
         */
        public function get_var(string $sql): ?string {
            if (preg_match("/^SHOW TABLES LIKE '([^']*)'\z/", $sql, $t) !== 1) { throw new \RuntimeException('unexpected read ' . $sql); }
            if ($this->throwShow) { throw new \RuntimeException('SQLSTATE show-secret'); }
            $this->last_error = $this->failShow ? 'Lost connection' : '';
            if ($this->failShow) { return null; }
            $regex = '';
            for ($i = 0, $n = strlen($t[1]); $i < $n; $i++) {
                $c = $t[1][$i];
                if ($c === '\\' && $i + 1 < $n) { $regex .= preg_quote($t[1][++$i], '/'); continue; }
                $regex .= $c === '_' ? '.' : ($c === '%' ? '.*' : preg_quote($c, '/'));
            }
            $names = array_merge($this->noTable ? [] : [$this->prefix . 'ys_wc_migration_maps'], $this->otherTables);
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                if (preg_match('/^' . $regex . '\z/s', $name) === 1) { return $name; }
            }
            return null;
        }
        public function get_row(string $sql, mixed $output = null): ?object {
            return $this->get_results($sql)[0] ?? null;
        }
        /** Map rows of one target in id order; only the query the plugin sends is understood. */
        public function get_results(string $sql, mixed $output = null): array {
            $this->sqls[] = $sql;
            if ($this->noTable) { $this->last_error = "Table 'wp.wp_ys_wc_migration_maps' doesn't exist"; return []; }
            if (preg_match("/WHERE entity = '([^']*)' AND target_type = '([^']*)' AND target_id = ([0-9]+) ORDER BY id ASC LIMIT ([0-9]+)\z/", $sql, $t) !== 1) {
                throw new \RuntimeException('unexpected read ' . $sql);
            }
            if ($this->failTargets !== []) {
                $this->last_error = in_array((int)$t[3], $this->failTargets, true) ? 'Lost connection' : '';
                if ($this->last_error !== '') { return []; }
            }
            $found = array_values(array_filter($this->maps, static fn (object $row): bool => $row->entity === $t[1] && $row->target_type === $t[2] && (int)$row->target_id === (int)$t[3]));
            usort($found, static fn (object $a, object $b): int => (int)$a->id <=> (int)$b->id);

            return array_slice($found, 0, (int)$t[4]);
        }
        public function insert(string $table, array $data): int { $this->writes[] = [$table, $data]; return 1; }
        /** A map write that fails (the release must not go on without its record). */
        public bool $failUpdate = false;
        /** Rows the next update reports as changed (0: the row was gone). */
        public int $updateRows = 1;
        /** Each write also notes how many releases the gate had seen by then; the map row takes the new extra, as the table would. */
        public function update(string $table, array $data, array $where): int|false {
            $this->writes[] = [$table, $data, $where, count(\YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate::$releases)];
            if ($this->failUpdate) { return false; }
            foreach ($this->maps as $row) {
                if ((int)$row->id === (int)($where['id'] ?? 0) && $this->updateRows > 0 && isset($data['extra_json'])) { $row->extra_json = $data['extra_json']; }
            }
            return $this->updateRows;
        }
        public function add(int $target, array $extra, ?string $source = null, string $fingerprint = 'fp', int $job = 41): void {
            $this->maps[] = (object)['id' => count($this->maps) + 1, 'job_id' => $job, 'source_fingerprint' => $fingerprint, 'entity' => 'subscription',
                'source_id' => $source ?? (string)($target - 200), 'target_id' => $target, 'target_type' => 'ys_subscription', 'extra_json' => json_encode($extra)];
        }
    }

    final class CliStop extends \RuntimeException {}
    final class WP_CLI {
        public static array $out = [];
        public static array $confirmAssoc = [];
        public static function log(string $m): void { self::$out[] = 'log:' . $m; }
        public static function success(string $m): void { self::$out[] = 'success:' . $m; }
        public static function warning(string $m): void { self::$out[] = 'warning:' . $m; }
        public static function confirm(string $m, array $assoc = []): void { self::$out[] = 'confirm:' . $m; self::$confirmAssoc[] = $assoc; }
        public static function error(string $m): never { self::$out[] = 'error:' . $m; throw new CliStop($m); }
    }
}

namespace YangSheep\Ecommerce\Services\Subscription {
    final class YSSubscriptionImportGate {
        public static array $releases = [];
        /** @var array<int, mixed> */
        public static array $answers = [];
        public static bool $throw = false;
        public static function hold(int $id, array $context): array { return ['success' => true, 'code' => 'import_gate_held']; }
        public static function release(int $id, array $context): array {
            self::$releases[] = [$id, $context];
            if (self::$throw) { throw new \RuntimeException('SQLSTATE secret-detail'); }
            return self::$answers[$id] ?? ['success' => true, 'code' => 'import_gate_released', 'message' => '已放行：保留原下次扣款日 ' . ($context['expected_next_payment_date'] ?? ''), 'facts' => ['decision' => 'on_schedule']];
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    /** Core subscription rows: fulfillment kind and product (the release reads them before asking the gate). */
    final class YSSubscription {
        /** @var array<int, object|null> */
        public static array $rows = [];
        public static bool $throw = false;
        /** The query fails the way find() reports it: null with the database error left on $wpdb. */
        public static bool $failQuery = false;
        public static array $finds = [];
        public static function find(int $id): ?object {
            self::$finds[] = $id;
            if (self::$throw) { throw new \RuntimeException('SQLSTATE row-secret'); }
            if (self::$failQuery) { $GLOBALS['wpdb']->last_error = 'Query execution was interrupted'; return null; }
            return array_key_exists($id, self::$rows) ? self::$rows[$id]
                : (object)['id' => $id, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'physical'];
        }
    }
}

namespace YangSheep\Ecommerce {
    /** Core settings, as get_setting() reads them (a missing key gives the default the caller passes). The list before release reads two. */
    final class YSEcommerce {
        /** @var array<string, mixed> */
        public static array $settings = [];
        /** Reading fails (an older core, a broken settings table). */
        public static bool $throw = true;
        public static array $reads = [];
        public static function get_instance(): self {
            if (self::$throw) { throw new \RuntimeException('SQLSTATE settings-secret'); }
            return new self();
        }
        public function get_setting(string $key, mixed $default = null): mixed {
            self::$reads[] = [$key, $default];
            return array_key_exists($key, self::$settings) ? self::$settings[$key] : $default;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Checkout {
    /** Product 40 ships; product 60 is a download. */
    final class YSCartFulfillmentClassifier {
        public static array $calls = [];
        public static bool $throw = false;
        public static mixed $answer = null;
        public static function classify_cart_items(array $items): mixed {
            self::$calls[] = $items;
            if (self::$throw) { throw new \RuntimeException('classifier broke'); }
            if (self::$answer !== null) { return self::$answer; }
            $physical = [];
            foreach ($items as $key => $item) { if ((int)$item['product_id'] !== 60) { $physical[$key] = $item; } }
            return ['requires_shipping' => $physical !== [], 'has_physical' => $physical !== [], 'has_digital' => $physical === [], 'digital_items' => [], 'physical_items' => $physical];
        }
    }
}

namespace YangSheep\YsCartWooImport\Jobs {
    /** Stand-in for the job runner: job-run prints what one batch returned. */
    final class JobRunner {
        public static array $result = [];
        public function runNext(int $jobId): array { return self::$result; }
        public static function holdForCli(int $jobId): void {}
        public static function releaseCliHold(int $jobId): void {}
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate as Gate;
    use YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand as Command;
    use YangSheep\YsCartWooImport\Jobs\JobRunner;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'Subscriptions/YSCwciSubscriptionMapper.php', 'Subscriptions/YSCwciFirstPeriod.php', 'Subscriptions/YSCwciImportGate.php',
        'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/YSCwciDeliveryTime.php', 'Subscriptions/YSCwciSubscriptionNote.php', 'Subscriptions/YSCwciSubscriptionImporter.php', 'Cli/YSCwciTokenCommand.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function fresh(): ReleaseDb {
        $db = $GLOBALS['wpdb'] = new ReleaseDb();
        $db->add(701, ['import_gate' => 'held', 'import_ref' => 'job41:woo-sub:501', 'next_payment_date' => '2027-01-05 10:30:00']);
        $db->add(702, ['import_gate' => 'held', 'import_ref' => 'job41:woo-sub:502', 'next_payment_date' => '2026-12-15 17:00:00']);
        Gate::$releases = []; Gate::$answers = []; Gate::$throw = false; WP_CLI::$out = []; WP_CLI::$confirmAssoc = [];
        \YangSheep\Ecommerce\Models\YSSubscription::$rows = []; \YangSheep\Ecommerce\Models\YSSubscription::$throw = false; \YangSheep\Ecommerce\Models\YSSubscription::$finds = [];
        \YangSheep\Ecommerce\Models\YSSubscription::$failQuery = false;
        \YangSheep\Ecommerce\YSEcommerce::$settings = []; \YangSheep\Ecommerce\YSEcommerce::$throw = true; \YangSheep\Ecommerce\YSEcommerce::$reads = [];
        \YangSheep\Ecommerce\Services\Checkout\YSCartFulfillmentClassifier::$calls = []; \YangSheep\Ecommerce\Services\Checkout\YSCartFulfillmentClassifier::$throw = false;
        \YangSheep\Ecommerce\Services\Checkout\YSCartFulfillmentClassifier::$answer = null;
        return $db;
    }
    /** Runs the subcommand; returns 'ok' or 'error'. */
    function release(array $args, array $assoc = ['yes' => true]): string {
        try { (new Command())->subscription_release($args, $assoc); return 'ok'; } catch (CliStop) { return 'error'; } catch (\Throwable $e) { echo 'THROWN ' . get_class($e) . "\n"; return 'thrown'; }
    }
    function out(): string { return implode("\n", WP_CLI::$out); }
    function firstIndex(string $prefix): int {
        foreach (WP_CLI::$out as $i => $line) { if (str_starts_with($line, $prefix)) { return $i; } }
        return -1;
    }

    $db = fresh();
    check(release(['701']) === 'ok', 'C1 one imported subscription is released');
    check(Gate::$releases === [[701, ['source' => 'import', 'import_ref' => 'job41:woo-sub:501', 'expected_next_payment_date' => '2027-01-05 10:30:00']]],
        'C2 the gate gets source import, the stored import_ref and the stored next payment date');
    check(str_contains(out(), 'log:#701 import_gate_released') && str_contains(out(), '2027-01-05 10:30:00') && firstIndex('success:') > firstIndex('log:#701'),
        'C3 each subscription gets one line with the code and the core message, then success');
    $confirm = firstIndex('confirm:');
    check($confirm >= 0 && $confirm < firstIndex('log:#701') && (WP_CLI::$confirmAssoc[0]['yes'] ?? null) === true,
        'C4 it asks before releasing (skipped with --yes)');
    check(str_contains(WP_CLI::$out[$confirm] ?? '', 'source site') && str_contains(WP_CLI::$out[$confirm] ?? '', 'charged'),
        'C5 the question says to check the source site has not charged these periods');
    check($db->writes === [], 'C6 the command writes nothing itself');

    fresh(); Gate::$answers[702] = ['success' => false, 'code' => 'import_gate_next_payment_changed', 'message' => '下次扣款日和匯入時不同，這次沒有放行', 'facts' => []];
    check(release(['702', '701']) === 'error', 'C7 a refused subscription makes the command fail');
    check(array_column(Gate::$releases, 0) === [702, 701] && str_contains(out(), 'log:#702 import_gate_next_payment_changed 下次扣款日和匯入時不同'),
        'C8 every id is tried and the refusal is printed with the core message');
    check(str_contains(out(), 'error:1 of 2'), 'C9 the error counts the subscriptions not released');

    fresh();
    check(release(['703']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#703 not_imported') && str_contains(out(), '匯入報告裡有這一筆的，照那一列寫的下一步做'),
        'C10 a subscription that is not in the map is not sent to the gate; the line points to the import report first');
    fresh();
    check(release(['701', '701']) === 'ok' && count(Gate::$releases) === 1, 'C11 a repeated id is released once');
    foreach (['abc', '0', '-1', '1.5', '7e2', ' 701'] as $bad) {
        fresh();
        check(release([$bad]) === 'error' && Gate::$releases === [] && firstIndex('confirm:') === -1, "C12 bad id '{$bad}' stops before asking or releasing");
    }
    fresh();
    check(release([]) === 'error' && Gate::$releases === [], 'C13 no id stops');
    fresh(); Gate::$throw = true;
    check(release(['701']) === 'error' && str_contains(out(), 'log:#701 import_gate_exception') && !str_contains(out(), 'secret-detail'),
        'C14 a gate exception prints its code only');
    fresh(); Gate::$answers[701] = ['success' => true, 'code' => 'import_gate_already_released', 'message' => '這筆訂閱已經是啟用中，下次扣款日 2027-01-05 10:30:00 沒變', 'facts' => []];
    check(release(['701']) === 'ok' && str_contains(out(), 'log:#701 import_gate_already_released') && str_contains(out(), 'success:'),
        'C15 a subscription another request already released counts as released');

    // ── a shipped product needs its delivery details bound first ──
    $Row = \YangSheep\Ecommerce\Models\YSSubscription::class;
    $Classifier = \YangSheep\Ecommerce\Services\Checkout\YSCartFulfillmentClassifier::class;
    fresh(); $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'legacy'];
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 fulfillment_missing') && str_contains(out(), '收件資料'),
        'F1 a shipped subscription still on the legacy contract is not released and the line says why');
    check(($Classifier::$calls[0] ?? null) === [['product_id' => 40, 'variant_id' => 41]], 'F2 the core classifier decides from the subscription product and variant');
    fresh(); $Row::$rows[701] = (object)['id' => 701, 'product_id' => 60, 'variant_id' => 0, 'fulfillment_contract_kind' => 'legacy'];
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1, 'F3 a download subscription on the legacy contract is released');
    fresh(); $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'hybrid'];
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1 && $Classifier::$calls === [], 'F4 a bound subscription is released without asking the classifier');
    fresh(); $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41];
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1, 'F5 a core without delivery contracts releases as before');
    fresh(); $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'legacy']; $Classifier::$throw = true;
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 fulfillment_unknown') && !str_contains(out(), 'classifier broke'),
        'F6 a classifier failure refuses with a code only');
    fresh(); $Row::$throw = true;
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 fulfillment_unknown') && !str_contains(out(), 'row-secret'),
        'F7 a subscription that cannot be read is not released');
    fresh(); $Row::$rows[701] = null;
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1, 'F8 a row the model cannot find is left to the gate, which refuses on its own');
    fresh(); $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'legacy'];
    check(release(['703', '701']) === 'error' && array_values(array_unique($Row::$finds)) === [701], 'F9 a subscription this plugin did not import is not read at all');
    // This stand-in core has no bind_fulfillment(): the refusal says to update the core, then import again in skip mode.
    fresh(); $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'legacy'];
    release(['701']);
    check(str_contains(out(), '核心版本沒有') && str_contains(out(), '忽略已匯入'), 'F10 on a core that cannot bind, the refusal says to update the core and import again');
    $db = fresh(); $db->maps[0]->extra_json = json_encode(json_decode((string)$db->maps[0]->extra_json, true) + ['fulfillment_bind' => ['status' => 'core_missing', 'code' => 'core_bind_missing']]);
    $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'legacy'];
    release(['701']);
    check(str_contains(out(), 'core_bind_missing'), 'F11 the refusal names the last bind result stored at import');
    $db = fresh(); $db->maps[0]->extra_json = json_encode(json_decode((string)$db->maps[0]->extra_json, true) + ['fulfillment_bind' => ['status' => 'failed', 'code' => "x\n<b>"]]);
    $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'legacy'];
    release(['701']);
    check(!str_contains(out(), '<b>') && !str_contains(out(), '上次匯入'), 'F12 a stored result that is not a plain code is not printed');
    foreach ([['physical_items' => 'x'], 'yes', ['digital_items' => []]] as $i => $answer) {
        fresh(); $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'legacy']; $Classifier::$answer = $answer;
        check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 fulfillment_unknown'), "F13.{$i} a classifier answer that cannot be read refuses as unknown");
    }

    // ── renewal shipping: each period charges the amount plus the core row's renewal_shipping_total ──
    $bound = static fn (string $woo): array => ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => '120.00', 'woo_shipping_total' => $woo];
    $withExtra = static function (ReleaseDb $db, array $more): void {
        $db->maps[0]->extra_json = json_encode(json_decode((string)$db->maps[0]->extra_json, true) + $more);
    };
    $shipRow = static fn (mixed $total): object => (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'physical', 'renewal_shipping_total' => $total];
    $accept = ['yes' => true, 'accept-shipping-diff' => true];
    $savedExtra = static fn (ReleaseDb $db): array => json_decode((string)($db->writes[0][1]['extra_json'] ?? ''), true) ?? [];

    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('120.00')]); $Row::$rows[701] = $shipRow('120.00');
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1 && $db->writes === [], 'R1 the same renewal shipping as Woo is released as before, nothing written');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('120.00')]); $Row::$rows[701] = $shipRow('120');
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1, 'R1b the amounts are compared as money, not as text');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00');
    check(release(['701']) === 'error' && Gate::$releases === [] && $db->writes === [] && str_contains(out(), 'log:#701 renewal_shipping_changed'),
        'R2 a renewal shipping that differs from Woo is not released by default');
    check(str_contains(out(), '120.00') && str_contains(out(), '160.00') && str_contains(out(), '少 40.00') && str_contains(out(), '--accept-shipping-diff'),
        'R3 the line lists both totals, the difference each period and how to confirm');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.50');
    release(['701']);
    check(str_contains(out(), '少 39.50'), 'R3b the difference keeps its cents');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('200.00');
    release(['701']);
    check(str_contains(out(), '多 40.00') && Gate::$releases === [], 'R4 a higher new shipping says the customer pays more each period');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00');
    check(release(['701'], $accept) === 'ok' && count(Gate::$releases) === 1, 'R5 with --accept-shipping-diff the subscription is released');
    $saved = $savedExtra($db);
    check(count($db->writes) === 1 && ($db->writes[0][3] ?? null) === 0 && ($db->writes[0][2] ?? null) === ['id' => 1]
        && ($saved['shipping_diff_accepted'] ?? null) === ['core_shipping_total' => '120.00', 'woo_shipping_total' => '160.00', 'accepted_at' => '2026-12-15 14:00:00', 'via' => 'cli'],
        'R6 the confirmation (both totals, time, how) is written to that map row before the release');
    check(($saved['import_ref'] ?? '') === 'job41:woo-sub:501' && ($saved['fulfillment_bind'] ?? null) === $bound('160.00'), 'R7 the rest of the map row is kept');
    $confirm = firstIndex('confirm:');
    check(str_contains(WP_CLI::$out[$confirm] ?? '', 'shipping'), 'R8 with the flag the question says a different shipping is charged as it is');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00'); $db->failUpdate = true;
    check(release(['701'], $accept) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 shipping_accept_not_recorded'),
        'R9 a confirmation that cannot be written is not released');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00'), 'shipping_diff_accepted' => ['core_shipping_total' => '120.00', 'woo_shipping_total' => '160.00', 'accepted_at' => '2026-12-14 09:00:00', 'via' => 'cli']]);
    $Row::$rows[701] = $shipRow('120.00');
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1 && $db->writes === [], 'R10 a difference already confirmed with the same totals is released without the flag');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00'), 'shipping_diff_accepted' => ['core_shipping_total' => '120.00', 'woo_shipping_total' => '160.00', 'accepted_at' => '2026-12-14 09:00:00', 'via' => 'cli']]);
    $Row::$rows[701] = $shipRow('130.00');
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 renewal_shipping_changed'), 'R11 a total changed after the confirmation needs a new one');
    $db = fresh(); $Row::$rows[701] = $shipRow('120.00');
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 renewal_shipping_unknown') && str_contains(out(), '新站 120.00'),
        'R12 without the Woo shipping in the map the amount cannot be checked: not released');
    check(release(['701'], $accept) === 'error' && Gate::$releases === [] && $db->writes === [] && str_contains(out(), '忽略已匯入') && str_contains(out(), '不能用 --accept-shipping-diff'),
        'R12b the flag does not release a total that cannot be read; the line says how to record it');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('120.00')]); $Row::$rows[701] = $shipRow('12x');
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 renewal_shipping_unknown'), 'R13 a core total that cannot be read is not released');
    $db = fresh(); $Row::$rows[701] = $shipRow('12x');
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 renewal_shipping_unknown'), 'R13b neither total readable is not released either');
    // Each side gets a next step the shop can actually take: nothing in the core admin edits the renewal shipping.
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('120.00')]); $Row::$rows[701] = $shipRow('12x');
    $line = release(['701']) === 'error' ? (WP_CLI::$out[firstIndex('log:#701')] ?? '') : '';
    check(str_contains($line, '取消') && str_contains($line, '重新訂閱') && !str_contains($line, '修正') && !str_contains($line, '重新匯出'),
        'U1 an unreadable new-site total says to cancel and have the customer subscribe again, not to edit it');
    $db = fresh(); $Row::$rows[701] = $shipRow('120.00');
    $line = release(['701']) === 'error' ? (WP_CLI::$out[firstIndex('log:#701')] ?? '') : '';
    check(str_contains($line, '重新匯出') && str_contains($line, '忽略已匯入') && !str_contains($line, '取消') && !str_contains($line, '修正'),
        'U2 an unreadable Woo total says to check it on the source site, export again and rerun in skip mode');
    $db = fresh(); $Row::$rows[701] = $shipRow('12x');
    $line = release(['701']) === 'error' ? (WP_CLI::$out[firstIndex('log:#701')] ?? '') : '';
    check(str_contains($line, '重新匯出') && str_contains($line, '重新訂閱'), 'U3 neither readable gives both next steps');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]);
    $said = (string)(\YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate::releaseBlockers([], 701, ['subscription_id' => 701, 'renewal_shipping_total' => '', 'fulfillment_contract_kind' => 'physical'])[0]['message'] ?? '');
    check(str_contains($said, '重新訂閱') && !str_contains($said, '修正'), 'U4 the core release check says the same');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('0.00')]); $Row::$rows[701] = $shipRow(null);
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1, 'R14 no core total is no shipping, as the core charges it');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00');
    $Row::$rows[702] = (object)['id' => 702, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'physical', 'renewal_shipping_total' => '0.00'];
    $db->maps[1]->extra_json = json_encode(json_decode((string)$db->maps[1]->extra_json, true) + ['fulfillment_bind' => $bound('0.00')]);
    check(release(['702', '701']) === 'error' && array_column(Gate::$releases, 0) === [702] && str_contains(out(), 'error:1 of 2')
        && str_contains((string)(WP_CLI::$out[firstIndex('error:')] ?? ''), '1 would be charged a different renewal shipping') && str_contains((string)(WP_CLI::$out[firstIndex('error:')] ?? ''), '--accept-shipping-diff'),
        'R15 in one run the same shipping is released, the different one is listed and the error says how to confirm');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]);
    $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'legacy', 'renewal_shipping_total' => '120.00'];
    check(release(['701'], $accept) === 'error' && str_contains(out(), 'log:#701 fulfillment_missing') && $db->writes === [], 'R16 missing delivery details are refused first, nothing confirmed');
    $Row::$finds = [];
    check(\YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate::release(701)['code'] === 'fulfillment_missing' && $Row::$finds === [701],
        'R17 the row is read once per release');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00');
    check(release(['701'], ['yes' => true, 'accept-shipping-diff' => 'no']) === 'error' && Gate::$releases === [], 'R18 only the plain flag confirms');

    // ── a failed read of the core row is not "not found": nothing is compared, nothing is released ──
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00'); $Row::$failQuery = true;
    $db->failTargets = [999]; // the list before the question reads the row too; as wpdb does, the next map read clears the error it left
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 fulfillment_unknown'), 'FA1 a core row whose query failed is not released');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00'); $Row::$failQuery = true;
    check(release(['701'], $accept) === 'error' && Gate::$releases === [] && $db->writes === [], 'FA2 nor confirmed with the flag');
    // ── a confirmation that changed no row is not written ──
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00'); $db->updateRows = 0;
    check(release(['701'], $accept) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 shipping_accept_not_recorded'), 'R9b a write that changed no map row is not a confirmation');
    // ── the confirmation is tied to both totals ──
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00'), 'shipping_diff_accepted' => ['core_shipping_total' => '120.00', 'woo_shipping_total' => '150.00', 'accepted_at' => '2026-12-14 09:00:00', 'via' => 'cli']]);
    $Row::$rows[701] = $shipRow('120.00');
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 renewal_shipping_changed'), 'R10b a Woo total that changed after the confirmation needs a new one');
    // ── what the shop sees ──
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00');
    release(['701'], $accept);
    check(str_contains(out(), 'log:#701 import_gate_released') && str_contains(out(), 'Renewal shipping confirmed: new 120.00, Woo 160.00'), 'R5b the released line shows the totals that were confirmed');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00');
    Gate::$answers[701] = ['success' => false, 'code' => 'import_gate_next_payment_changed', 'message' => '下次扣款日和匯入時不同', 'facts' => []];
    release(['701'], $accept);
    $errorLine = (string)(WP_CLI::$out[firstIndex('error:')] ?? '');
    check(count($db->writes) === 1 && $errorLine !== '' && !str_contains($errorLine, 'nothing else was changed') && str_contains($errorLine, 'not changed'),
        'R15b when a confirmation was written and the core then refused, the error does not claim nothing changed');

    // ── the core asks this plugin before every release (its own button too) ──
    $Adapter = \YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate::class;
    $facts = static fn (string $total): array => ['subscription_id' => 701, 'renewal_shipping_total' => $total, 'fulfillment_contract_kind' => 'physical'];
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]);
    $said = $Adapter::releaseBlockers([], 701, $facts('120.00'));
    check(count($said) === 1 && ($said[0]['code'] ?? '') === 'shipping_diff_unconfirmed' && str_contains($said[0]['message'] ?? '', '120.00') && str_contains($said[0]['message'] ?? '', '160.00')
        && str_contains($said[0]['message'] ?? '', '少 40.00') && str_contains($said[0]['message'] ?? '', '--accept-shipping-diff'),
        'FB1 a different renewal shipping without a confirmation blocks with the totals, the difference and the next step');
    check($Adapter::releaseBlockers([], 701, $facts('160.00')) === [] && $Adapter::releaseBlockers([], 701, $facts('160')) === [], 'FB2 the same renewal shipping does not block');
    $other = [['code' => 'other_plugin', 'message' => '別的外掛擋下']];
    check($Adapter::releaseBlockers($other, 701, $facts('120.00')) === array_merge($other, [$said[0]]), 'FB3 blockers from other plugins are kept, ours comes after them');
    check($Adapter::releaseBlockers($other, 799, $facts('120.00')) === $other && $Adapter::releaseBlockers('x', 701, $facts('120.00')) === 'x',
        'FB4 a subscription this plugin did not import, or an answer that is not a list, is passed on unchanged');
    check($Adapter::releaseBlockers(['code' => 'x'], 701, $facts('120.00')) === ['code' => 'x'], 'FB4b a keyed array is not a list either');
    $Row::$rows[701] = $shipRow('120.00');
    release(['701'], $accept);
    check(count(Gate::$releases) === 1 && $Adapter::releaseBlockers([], 701, $facts('120.00')) === [], 'FB5 after the CLI confirmation the same totals no longer block');
    check(($Adapter::releaseBlockers([], 701, $facts('130.00'))[0]['code'] ?? '') === 'shipping_diff_unconfirmed', 'FB6 a total changed after the confirmation blocks again');
    $db = fresh();
    $unknown = $Adapter::releaseBlockers([], 701, $facts('120.00'));
    check(($unknown[0]['code'] ?? '') === 'renewal_shipping_unknown' && str_contains($unknown[0]['message'] ?? '', '忽略已匯入'), 'FB7 without the Woo shipping in the map the release is blocked, with how to record it');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]);
    check(($Adapter::releaseBlockers([], 701, $facts(''))[0]['code'] ?? '') === 'renewal_shipping_unknown', 'FB8 a core total that cannot be read blocks');
    $db = fresh(); $db->last_error = 'Lost connection';
    $broken = $Adapter::releaseBlockers([], 701, $facts('120.00'));
    check(($broken[0]['code'] ?? '') === 'import_map_unreadable' && !str_contains(json_encode($broken) ?: '', 'Lost connection'), 'FB9 a map that cannot be read blocks, without the database error');
    foreach ($Adapter::releaseBlockers([], 701, $facts('120.00')) as $item) {
        check(is_string($item['code'] ?? null) && preg_match('/^[a-z0-9_]{1,64}$/', $item['code']) === 1 && trim((string)($item['message'] ?? '')) !== '', 'FB10 each blocker has the shape the core accepts');
    }

    // ── a product that ships nothing on the new site, while the subscription carries shipping ──
    $notNeeded = static fn (string $woo): array => ['status' => 'not_needed', 'code' => 'not_needed', 'shipping_total' => '', 'woo_shipping_total' => $woo];
    $dlRow = static fn (mixed $total, string $kind = 'legacy', int $product = 60): object
        => (object)['id' => 701, 'product_id' => $product, 'variant_id' => 0, 'fulfillment_contract_kind' => $kind, 'renewal_shipping_total' => $total];
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $notNeeded('160.00')]); $Row::$rows[701] = $dlRow('160.00');
    check(release(['701'], $accept) === 'error' && Gate::$releases === [] && $db->writes === [] && str_contains(out(), 'log:#701 fulfillment_mismatch_shipping'),
        'O1a a download with shipping is not released, not even with the flag');
    $line = WP_CLI::$out[firstIndex('log:#701')] ?? '';
    check(str_contains($line, '不用出貨') && str_contains($line, 'Woo 原運費 160.00') && str_contains($line, '新站續約運費 160.00') && str_contains($line, '不會建立')
        && str_contains($line, '忽略已匯入') && str_contains($line, '取消'), 'O1b the line has both totals, why the renewal would fail and what to do');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $notNeeded('160.00')]); $Row::$rows[701] = $dlRow('0.00');
    $line = release(['701']) === 'error' ? (WP_CLI::$out[firstIndex('log:#701')] ?? '') : '';
    check(str_contains($line, 'fulfillment_mismatch_shipping') && str_contains($line, '重新匯出') && !str_contains($line, '取消'),
        'O1c shipping charged in Woo only is not released either; the line says how to correct the Woo record');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $notNeeded('0.00')]); $Row::$rows[701] = $dlRow('0.00');
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1, 'O1d a download without shipping on either side is released');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $notNeeded('0.00')]); $Row::$rows[701] = $dlRow('60.00');
    check(release(['701']) === 'error' && str_contains(out(), 'log:#701 fulfillment_mismatch_shipping'), 'O1e a new-site renewal shipping that is not zero is not released');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $notNeeded('60.00')]); $Row::$rows[701] = $dlRow('60.00', 'digital', 40);
    check(release(['701']) === 'error' && str_contains(out(), 'log:#701 fulfillment_mismatch_shipping') && $Classifier::$calls === [],
        'O1f a row on the digital contract is checked without the classifier');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $notNeeded('60.00')]); $Row::$rows[701] = $dlRow('60.00', 'physical');
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1, 'O1g a bound row is compared as before, not as a download');
    $db = fresh(); $Row::$rows[701] = $dlRow('0.00');
    check(release(['701']) === 'error' && str_contains(out(), 'log:#701 renewal_shipping_unknown'), 'O1h a download without a Woo total on record falls to the unknown-total refusal');
    $dlFacts = static fn (string $total, string $kind = 'legacy'): array
        => ['subscription_id' => 701, 'product_id' => 60, 'variant_id' => 0, 'renewal_shipping_total' => $total, 'fulfillment_contract_kind' => $kind];
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $notNeeded('160.00')]);
    $blocked = $Adapter::releaseBlockers([], 701, $dlFacts('160.00'));
    check(count($blocked) === 1 && ($blocked[0]['code'] ?? '') === 'fulfillment_mismatch_shipping' && str_contains($blocked[0]['message'] ?? '', '160.00'),
        'O1i the core release check is blocked the same way');
    check($Adapter::releaseBlockers([], 701, $dlFacts('160.00', 'physical')) === [], 'O1j a bound row is not taken for a download by the release check');
    $Classifier::$throw = true;
    check($Adapter::releaseBlockers([], 701, $dlFacts('160.00')) === [], 'O1k when the classifier fails, the release check leaves the delivery question to the core');
    $Classifier::$throw = false;

    // ── a row imported as not needed whose product ships now: the refusal says what happened and that the rerun binds it ──
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $notNeeded('160.00')]); $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'legacy'];
    $line = release(['701']) === 'error' ? (WP_CLI::$out[firstIndex('log:#701')] ?? '') : '';
    check(str_contains($line, 'fulfillment_missing') && str_contains($line, '匯入時商品不用出貨') && str_contains($line, '忽略已匯入'), 'O2c the refusal says the product changed after import and the rerun binds it');

    // ── two map rows for one subscription ──
    $db = fresh(); $db->add(701, ['import_gate' => 'held', 'import_ref' => 'job52:woo-sub:601', 'next_payment_date' => '2027-01-05 10:30:00'], '601', 'fp2', 52);
    $line = release(['701']) === 'error' ? (WP_CLI::$out[firstIndex('log:#701')] ?? '') : '';
    check(str_contains($line, 'import_map_duplicate') && Gate::$releases === [] && $db->writes === [], 'O4a two map rows for one subscription refuse the release');
    check(str_contains($line, 'Woo 訂閱 501') && str_contains($line, 'Woo 訂閱 601') && str_contains($line, '匯入工作 #52') && str_contains($line, 'wp_ys_wc_migration_maps'),
        'O4b the line lists each row and the table to clean up');
    $dup = $Adapter::releaseBlockers([], 701, $facts('120.00'));
    check(count($dup) === 1 && ($dup[0]['code'] ?? '') === 'import_map_duplicate' && str_contains($dup[0]['message'] ?? '', '601'), 'O4c the core release check is blocked too');
    check($db->sqls !== [] && array_filter($db->sqls, static fn (string $q): bool => !str_contains($q, 'ORDER BY id ASC')) === [], 'O4d map rows are always read in id order');
    $db = fresh();
    check(release(['702']) === 'ok' && count(Gate::$releases) === 1, 'O4e one map row per subscription releases as before');

    // ── another plugin's earlier blockers are kept on every path, ours come after ──
    $earlier = [['code' => 'other_plugin_hold', 'message' => '別的外掛先擋下了。']];
    $keeps = static fn (mixed $answer, string $code): bool => is_array($answer) && array_is_list($answer) && count($answer) === 2
        && ($answer[0] ?? null) === $earlier[0] && (($answer[1]['code'] ?? '') === $code);
    $db = fresh(); $db->add(701, ['import_gate' => 'held', 'import_ref' => 'job52:woo-sub:601', 'next_payment_date' => '2027-01-05 10:30:00'], '601', 'fp2', 52);
    check($keeps($Adapter::releaseBlockers($earlier, 701, $facts('120.00')), 'import_map_duplicate'), 'KB1 an earlier blocker is kept before import_map_duplicate');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $notNeeded('160.00')]);
    check($keeps($Adapter::releaseBlockers($earlier, 701, $dlFacts('160.00')), 'fulfillment_mismatch_shipping'), 'KB2 an earlier blocker is kept before fulfillment_mismatch_shipping');
    $db = fresh(); $db->last_error = 'Lost connection';
    check($keeps($Adapter::releaseBlockers($earlier, 701, $facts('120.00')), 'import_map_unreadable'), 'KB3 an earlier blocker is kept before import_map_unreadable');
    $db = fresh();
    check($keeps($Adapter::releaseBlockers($earlier, 701, $facts('120.00')), 'renewal_shipping_unknown'), 'KB4 an earlier blocker is kept before renewal_shipping_unknown');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('120.00')]);
    check($Adapter::releaseBlockers($earlier, 701, $facts('120.00')) === $earlier && $Adapter::releaseBlockers($earlier, 799, $facts('120.00')) === $earlier,
        'KB5 with nothing of ours to add, or a subscription we did not import, the earlier blockers come back as they were');
    check($db->writes === [], 'KB6 answering the release check writes nothing');

    // ── a run whose refusals include totals that cannot be read: the closing line offers the flag only where it can release ──
    $db = fresh(); $Row::$rows[701] = $shipRow('120.00');
    $end = release(['701']) === 'error' ? (string)(WP_CLI::$out[firstIndex('error:')] ?? '') : '';
    check($end !== '' && !str_contains($end, '--accept-shipping-diff') && !str_contains($end, 'would be charged') && str_contains($end, 'cannot be read for 1'),
        'UE1 a run refused only for a total that cannot be read does not end with the flag');
    $db = fresh(); $Row::$rows[701] = $shipRow('120.00');
    $end = release(['701'], $accept) === 'error' ? (string)(WP_CLI::$out[firstIndex('error:')] ?? '') : '';
    check($end !== '' && !str_contains($end, '--accept-shipping-diff') && Gate::$releases === [] && $db->writes === [], 'UE2 nor when the flag was given');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')]); $Row::$rows[701] = $shipRow('120.00');
    $Row::$rows[702] = (object)['id' => 702, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'physical', 'renewal_shipping_total' => '0.00'];
    $end = release(['701', '702']) === 'error' ? (string)(WP_CLI::$out[firstIndex('error:')] ?? '') : '';
    check(str_contains($end, '2 of 2') && str_contains($end, '1 would be charged a different renewal shipping') && str_contains($end, '--accept-shipping-diff')
        && str_contains($end, 'cannot be read for 1') && Gate::$releases === [], 'UE3 with one different and one unreadable, the flag is offered for the different one only');

    // ── a confirmation written with a total that was not read confirms nothing (the flag once recorded those) ──
    $blank = static fn (string $core, string $woo): array => ['shipping_diff_accepted' => ['core_shipping_total' => $core, 'woo_shipping_total' => $woo, 'accepted_at' => '2026-12-14 09:00:00', 'via' => 'cli']];
    $db = fresh(); $withExtra($db, $blank('120.00', '')); $Row::$rows[701] = $shipRow('120.00');
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 renewal_shipping_unknown'),
        'UC1 a confirmation with an empty Woo total does not release a row whose Woo total is not on record');
    check(release(['701'], $accept) === 'error' && Gate::$releases === [] && $db->writes === [], 'UC2 nor with the flag');
    check(($Adapter::releaseBlockers([], 701, $facts('120.00'))[0]['code'] ?? '') === 'renewal_shipping_unknown', 'UC3 the core release check blocks it too');
    $db = fresh(); $withExtra($db, ['fulfillment_bind' => $bound('160.00')] + $blank('', '160.00')); $Row::$rows[701] = $shipRow('12x');
    check(release(['701']) === 'error' && Gate::$releases === [] && str_contains(out(), 'log:#701 renewal_shipping_unknown'),
        'UC4 a confirmation with an empty new-site total does not release a total that cannot be read');
    check(($Adapter::releaseBlockers([], 701, $facts(''))[0]['code'] ?? '') === 'renewal_shipping_unknown', 'UC5 nor does the core release check');
    $db = fresh(); $withExtra($db, $blank('', '')); $Row::$rows[701] = $shipRow('12x');
    check(release(['701'], $accept) === 'error' && Gate::$releases === [] && $db->writes === [] && str_contains(out(), 'log:#701 renewal_shipping_unknown'),
        'UC6 a confirmation with neither total confirms nothing');
    check(($Adapter::releaseBlockers([], 701, $facts(''))[0]['code'] ?? '') === 'renewal_shipping_unknown', 'UC7 the core release check agrees');

    // ── a map table that is not there, or a read that fails: the next step fits the cause ──
    $db = fresh(); $db->noTable = true;
    $gone = $Adapter::releaseBlockers([], 701, $facts('120.00'));
    $said = (string)($gone[0]['message'] ?? '');
    check(count($gone) === 1 && ($gone[0]['code'] ?? '') === 'import_map_unreadable' && str_contains($said, 'wp_ys_wc_migration_maps') && str_contains($said, '停用再啟用')
        && str_contains($said, '先下載') && !str_contains($said, '稍後') && !str_contains($said, '網路') && !str_contains($said, "doesn't exist"),
        'MT1 a missing map table says the plugin makes it when activated, not to try again later');
    $GLOBALS['ysTestMultisite'] = true;
    $said = (string)($Adapter::releaseBlockers([], 701, $facts('120.00'))[0]['message'] ?? '');
    $GLOBALS['ysTestMultisite'] = false;
    check(str_contains($said, '停用再啟用') && str_contains($said, '網路管理員') && str_contains($said, '各站'), 'MT2 on a multisite network it also says what to do when it was activated network-wide');
    $db = fresh(); $db->last_error = 'Lost connection';
    $said = (string)($Adapter::releaseBlockers([], 701, $facts('120.00'))[0]['message'] ?? '');
    check(str_contains($said, '再放行一次') && str_contains($said, '主機商') && !str_contains($said, '停用') && !str_contains($said, 'Lost connection'),
        'MT3 a read that failed on a table that is there says to release again and who checks the database');
    $db = fresh(); $db->noTable = true; $db->failShow = true;
    $gone = $Adapter::releaseBlockers([], 701, $facts('120.00'));
    check(($gone[0]['code'] ?? '') === 'import_map_unreadable' && str_contains((string)($gone[0]['message'] ?? ''), '再放行一次') && !str_contains((string)($gone[0]['message'] ?? ''), '停用'),
        'MT4 when the table check fails as well, the table is not said to be missing');
    $db = fresh(); $db->noTable = true;
    check($keeps($Adapter::releaseBlockers($earlier, 701, $facts('120.00')), 'import_map_unreadable') && $db->writes === [], 'MT5 an earlier blocker is kept with it, nothing written');
    // subscription-release reads the map first, so a missing table stops it there: the line gives the same next steps.
    $db = fresh(); $db->noTable = true; $Row::$rows[701] = $shipRow('120.00');
    $line = release(['701']) === 'error' ? (string)(WP_CLI::$out[firstIndex('log:#701')] ?? '') : '';
    check(str_contains($line, 'lookup_failed') && str_contains($line, 'wp_ys_wc_migration_maps') && str_contains($line, '停用再啟用') && str_contains($line, '先下載')
        && Gate::$releases === [] && $db->writes === [], 'LF1 the command line for a missing map table says how the table gets made, nothing released');
    $db = fresh(); $db->last_error = 'Lost connection'; $Row::$rows[701] = $shipRow('120.00');
    $line = release(['701']) === 'error' ? (string)(WP_CLI::$out[firstIndex('log:#701')] ?? '') : '';
    check(str_contains($line, 'lookup_failed') && str_contains($line, '再放行一次') && str_contains($line, '主機商') && !str_contains($line, '停用') && !str_contains($line, 'Lost connection')
        && Gate::$releases === [], 'LF2 a failed read says to run it again and who checks the database, without the database error');
    // The table check takes the name literally: `_` in a LIKE pattern matches any character, so another table that sorts first
    // would come back instead and the map table would look missing.
    $db = fresh(); $db->otherTables = ['wp1ys_wc_migration_maps']; $db->last_error = 'Lost connection';
    $said = (string)($Adapter::releaseBlockers([], 701, $facts('120.00'))[0]['message'] ?? '');
    check(str_contains($said, '再放行一次') && str_contains($said, '主機商') && !str_contains($said, '停用'),
        'MT6 a table that only matches with `_` as a wildcard does not make the map table look missing');
    // A table check that throws: that subscription is a lookup_failed line, the others go on, the closing line counts it.
    $db = fresh(); $db->failTargets = [701]; $db->throwShow = true;
    $ran = release(['701', '702']);
    $line = (string)(WP_CLI::$out[firstIndex('log:#701')] ?? '');
    check($ran === 'error' && str_contains($line, 'lookup_failed') && str_contains($line, '再放行一次') && !str_contains($line, '停用') && !str_contains(out(), 'show-secret'),
        'LF3 a table check that throws still leaves a lookup_failed line with the next step for a failed read');
    check(array_column(Gate::$releases, 0) === [702] && str_contains(out(), 'log:#702 import_gate_released') && str_contains(out(), 'error:1 of 2')
        && $db->writes === [], 'LF4 the other subscriptions are still released and the closing line counts the one that was not');
    $db = fresh(); $db->failTargets = [701]; $db->throwShow = true;
    try { $gone = $Adapter::releaseBlockers([], 701, $facts('120.00')); } catch (\Throwable $e) { $gone = []; unset($e); }
    check(($gone[0]['code'] ?? '') === 'import_map_unreadable' && str_contains((string)($gone[0]['message'] ?? ''), '再放行一次'),
        'LF5 the core release check blocks it as unreadable too, with the next step for a failed read');

    // ── a next payment date that has passed: kept when at most one period behind, refused when more (the gate cannot move it) ──
    $setExtra = static function (ReleaseDb $db, array $more, int $i = 0): void {
        $db->maps[$i]->extra_json = json_encode(array_merge(json_decode((string)$db->maps[$i]->extra_json, true), $more));
    };
    $lineOf = static fn (int $id): string => (string)(WP_CLI::$out[firstIndex('log:#' . $id)] ?? '');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-15 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1 && str_contains($lineOf(701), 'Next payment 2026-12-15 13:00:00')
        && str_contains($lineOf(701), 'one period'), 'NP1 an hour behind is released and the line says the next hourly run charges this one period');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-22 13:00:00', 'source_next_payment_date' => '2026-12-01 13:00:00',
        'next_payment_rule' => 'rolled_forward', 'billing_period' => 'week', 'billing_interval' => 1]);
    check(release(['701']) === 'ok' && str_contains($lineOf(701), 'moved from 2026-12-01 13:00:00 to 2026-12-22 13:00:00'),
        'NP2 a date moved at import is printed with the Woo date and the new one');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-01 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    check(release(['701', '702']) === 'error' && array_column(Gate::$releases, 0) === [702] && str_contains($lineOf(701), 'next_payment_overdue_periods')
        && str_contains($lineOf(701), '2026-12-22 13:00:00') && str_contains((string)(WP_CLI::$out[firstIndex('error:')] ?? ''), 'more than one period behind'),
        'NP3 more than a period behind is not released; the line gives the next cycle date and the closing line counts it');
    $db = fresh();
    check(release(['701']) === 'ok' && !str_contains($lineOf(701), 'Next payment'), 'NP4 a date still ahead adds nothing to the line');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-01 13:00:00']);
    $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'physical', 'billing_period' => 'week', 'billing_interval' => 1];
    check(release(['701']) === 'error' && Gate::$releases === [], 'NP5 the period is read from the core row when the map has none');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-01 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'physical', 'billing_period' => 'week', 'billing_interval' => 4];
    check(release(['701']) === 'ok' && count(Gate::$releases) === 1, 'NP6 the core row period wins over the one recorded at import');
    $db = fresh(); $setExtra($db, ['billing_period' => 'week', 'billing_interval' => 1, 'fulfillment_bind' => $bound('120.00')]);
    $said = $Adapter::releaseBlockers([], 701, $facts('120.00') + ['next_payment_date' => '2026-12-01 13:00:00']);
    check(array_column((array)$said, 'code') === ['next_payment_overdue_periods'] && str_contains((string)($said[0]['message'] ?? ''), '修改下次扣款時間'),
        'NP7 the core release check blocks it the same way, with how to move the date');
    check($Adapter::releaseBlockers($earlier, 701, $facts('120.00') + ['next_payment_date' => '2026-12-15 13:00:00']) === $earlier,
        'NP8 at most one period behind adds nothing to the release check');
    // More than a period behind and a different renewal shipping: the core release check asks for --accept-shipping-diff, so the
    // command records that confirmation before it checks the date; the date still stops it, and the line says to move the date first.
    $overdueDiff = static function () use ($setExtra, $bound, $shipRow, $Row): ReleaseDb {
        $db = fresh();
        $setExtra($db, ['next_payment_date' => '2026-12-01 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1, 'fulfillment_bind' => $bound('160.00')]);
        $Row::$rows[701] = $shipRow('120.00');
        return $db;
    };
    $db = $overdueDiff();
    $ran = release(['701'], $accept);
    $stored = json_decode((string)($db->maps[0]->extra_json ?? ''), true) ?? [];
    check($ran === 'error' && Gate::$releases === [] && str_contains($lineOf(701), 'next_payment_overdue_periods')
        && ($stored['shipping_diff_accepted']['core_shipping_total'] ?? null) === '120.00' && ($stored['shipping_diff_accepted']['woo_shipping_total'] ?? null) === '160.00',
        'NP11 a date more than a period behind is still refused, but the shipping confirmation given with the flag is recorded first');
    check(str_contains($lineOf(701), 'Renewal shipping confirmed: new 120.00, Woo 160.00') && str_contains($lineOf(701), '已確認')
        && str_contains($lineOf(701), '修改下次扣款時間') && str_contains($lineOf(701), '2026-12-22 13:00:00'),
        'NP12 the line says the confirmation was recorded and to move the next payment date first, with the next cycle date');
    $said = $Adapter::releaseBlockers([], 701, $facts('120.00') + ['next_payment_date' => '2026-12-22 13:00:00']);
    check($said === [], 'NP13 once the date is moved, the core release check no longer asks for the shipping confirmation');
    $db = $overdueDiff();
    check(release(['701']) === 'error' && Gate::$releases === [] && $db->writes === [] && str_contains($lineOf(701), 'next_payment_overdue_periods'),
        'NP14 without the flag nothing is recorded and the date refusal comes first as before');
    $db = $overdueDiff(); $db->failUpdate = true;
    check(release(['701'], $accept) === 'error' && Gate::$releases === [] && str_contains($lineOf(701), 'shipping_accept_not_recorded'),
        'NP15 a confirmation that cannot be written is said so, even when the date is behind too');
    $db = fresh();
    release(['701']);
    check(str_contains(WP_CLI::$out[firstIndex('confirm:')] ?? '', 'one period'), 'NP9 the question says how a date that has passed is handled');
    $db = fresh();
    release(['701']);
    check(str_contains($lineOf(701), 'Renewal shipping not fixed: this YS CART core cannot fix it'), 'NP10 each line says whether the renewal shipping is fixed (an old core cannot)');

    // ── the list before the question: how many are charged on the next hourly run after release, and how much ──
    $dueRow = static fn (int $id, string $amount, string $shipping, string $mode = 'automatic'): object => (object)['id' => $id, 'product_id' => 40, 'variant_id' => 41,
        'fulfillment_contract_kind' => 'physical', 'billing_period' => 'week', 'billing_interval' => 1, 'amount' => '999.00', 'next_amount' => $amount,
        'renewal_shipping_total' => $shipping, 'currency' => 'TWD', 'renewal_payment_mode' => $mode];
    $before = static function (string $needle): bool {
        $at = -1;
        foreach (WP_CLI::$out as $i => $line) { if (str_contains($line, $needle)) { $at = $i; break; } }
        return $at >= 0 && $at < firstIndex('confirm:');
    };
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-15 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $Row::$rows[701] = $dueRow(701, '1200.00', '160.00');
    release(['701', '702']);
    check($before('Due on the next hourly run after release') && $before('1 of 2 subscription(s)')
        && $before('#701 next payment 2026-12-15 13:00:00, 1360.00 TWD') && $before('Total due: 1360.00 TWD') && !$before('#702 next payment'),
        'DN1 before asking, the list counts the subscriptions charged on the next hourly run and gives each date and amount (next amount plus renewal shipping)');
    check(str_contains((string)(WP_CLI::$out[firstIndex('confirm:')] ?? ''), '1 of them'), 'DN1 the question repeats the count');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-15 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $setExtra($db, ['next_payment_date' => '2026-12-14 09:00:00', 'billing_period' => 'week', 'billing_interval' => 1], 1);
    $Row::$rows[701] = $dueRow(701, '1200.00', '160.00'); $Row::$rows[702] = $dueRow(702, '850.50', '0.00', 'manual');
    release(['701', '702']);
    check($before('2 of 2 subscription(s)') && $before('#702 next payment 2026-12-14 09:00:00, 850.50 TWD') && $before('an order to pay')
        && $before('Total due: 2210.50 TWD'), 'DN2 two due rows are both listed and added up; a manual renewal says an order to pay is created');
    $db = fresh();
    release(['701', '702']);
    check($before('0 of 2 subscription(s)') && !$before('Total due'), 'DN3 dates still ahead: the list says none is due');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-01 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $Row::$rows[701] = $dueRow(701, '1200.00', '160.00');
    release(['701']);
    check($before('0 of 1 subscription(s)'), 'DN4 more than a period behind is not counted (it is not released)');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-15 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $Row::$rows[701] = (object)['id' => 701, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'physical', 'billing_period' => 'week', 'billing_interval' => 1,
        'next_amount' => '1200.00'];
    release(['701', '703']);
    check($before('1 of 2 subscription(s)') && $before('#701 next payment 2026-12-15 13:00:00, ?, the saved card') && $before('amount cannot be read for 1')
        && array_values(array_unique($Row::$finds)) === [701], 'DN5 an amount that cannot be read shows ? and is counted apart; an id this plugin did not import is not read');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-15 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $Row::$rows[701] = $dueRow(701, '', '160.00'); $Row::$rows[701]->amount = '1000.00';
    release(['701']);
    check($before('#701 next payment 2026-12-15 13:00:00, 1160.00 TWD') && $db->writes === [], 'DN6 without a next amount the amount is used; the list writes nothing');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-15 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $db->add(701, ['import_gate' => 'held', 'import_ref' => 'job42:woo-sub:501', 'next_payment_date' => '2026-12-15 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $Row::$rows[701] = $dueRow(701, '1200.00', '160.00');
    check(release(['701']) === 'error' && $before('0 of 1 subscription(s)') && str_contains(out(), 'import_map_duplicate'),
        'DN7 a subscription claimed by two map rows is not counted (it is refused)');

    // ── dates still ahead but inside the days the core creates renewal orders ahead: the next hourly run charges them too ──
    $Ec = \YangSheep\Ecommerce\YSEcommerce::class;
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-15 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $Row::$rows[701] = $dueRow(701, '1200.00', '160.00'); $Row::$rows[702] = $dueRow(702, '850.50', '0.00');
    $Ec::$throw = false; $Ec::$settings = ['sub_renewal_days_before' => '3', 'sub_charge_days_after' => '0'];
    release(['701', '702']);
    check($before('1 of 2 subscription(s).') && $before('Due within 3 day(s) after release') && $before('charges it at once): 1 of 2 subscription(s), total 850.50 TWD.')
        && !$before('#702 next payment') && $db->writes === [], 'DN8 a date still ahead but within the days renewal orders are created ahead is counted on its own line with its amount');
    check(in_array(['sub_renewal_days_before', '3'], $Ec::$reads, true) && in_array(['sub_charge_days_after', '0'], $Ec::$reads, true),
        'DN8 the two settings are read with the core\'s own defaults');
    check(str_contains((string)(WP_CLI::$out[firstIndex('confirm:')] ?? ''), '2 of them'), 'DN8 the question counts both');
    $db = fresh(); $Row::$rows[702] = $dueRow(702, '850.50', '0.00');
    $Ec::$throw = false; $Ec::$settings = [];
    release(['701', '702']);
    check($before('Due within 3 day(s) after release') && $before('charges it at once): 1 of 2 subscription(s), total 850.50 TWD'),
        'DN9 settings never saved: the core defaults (3 days, at once) are used');
    $db = fresh(); $Row::$rows[702] = $dueRow(702, '850.50', '0.00');
    $Ec::$throw = false; $Ec::$settings = ['sub_renewal_days_before' => '3', 'sub_charge_days_after' => '2'];
    release(['701', '702']);
    check($before('charges it 2 day(s) later): 1 of 2 subscription(s), total 850.50 TWD'), 'DN10 a charge delay is named');
    $db = fresh(); $Row::$rows[702] = $dueRow(702, '850.50', '0.00');
    $Ec::$throw = false; $Ec::$settings = ['sub_renewal_days_before' => '0', 'sub_charge_days_after' => '0'];
    release(['701', '702']);
    check($before('Due within 0 day(s) after release') && $before('0 of 2 subscription(s).') && !$before('total 850.50'), 'DN11 no days ahead: a date still ahead is not counted');
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-16 14:00:00'], 1); $Row::$rows[702] = $dueRow(702, '850.50', '0.00');
    $setExtra($db, ['next_payment_date' => '2026-12-16 14:00:01']); $Row::$rows[701] = $dueRow(701, '1200.00', '160.00');
    $Ec::$throw = false; $Ec::$settings = ['sub_renewal_days_before' => '1', 'sub_charge_days_after' => '0'];
    release(['701', '702']);
    check($before('1 of 2 subscription(s), total 850.50 TWD'), 'DN12 exactly the days ahead is counted, one second later is not (as the core compares)');
    $db = fresh(); $Row::$rows[702] = (object)['id' => 702, 'product_id' => 40, 'variant_id' => 41, 'fulfillment_contract_kind' => 'physical', 'billing_period' => 'week', 'billing_interval' => 1];
    $Ec::$throw = false; $Ec::$settings = ['sub_renewal_days_before' => '3', 'sub_charge_days_after' => '0'];
    release(['701', '702']);
    check($before('1 of 2 subscription(s), total ?; the amount cannot be read for 1.'), 'DN13 an amount that cannot be read is counted apart on that line too');
    foreach (['throw' => [true, []], 'text' => [false, ['sub_renewal_days_before' => 'three']], 'negative' => [false, ['sub_charge_days_after' => '-1']]] as $how => [$throws, $set]) {
        $db = fresh(); $Row::$rows[702] = $dueRow(702, '850.50', '0.00');
        $Ec::$throw = $throws; $Ec::$settings = $set;
        release(['701', '702']);
        check($before('subscription settings cannot be read') && $before('check them on the YS CART subscription settings page before releasing') && !$before('Due within')
            && !str_contains(out(), 'settings-secret'), 'DN14 settings that cannot be read (' . $how . '): one sentence asks to check them first');
    }
    $db = fresh(); $setExtra($db, ['next_payment_date' => '2026-12-15 13:00:00', 'billing_period' => 'week', 'billing_interval' => 1]);
    $Row::$rows[701] = $dueRow(701, '1200.00', '160.00'); $Row::$rows[701]->currency = '';
    release(['701']);
    check($before('#701 next payment 2026-12-15 13:00:00, 1360.00, the saved card') && $before('Total due: 1360.00.'), 'DN15 without a currency no space is left after the amount');

    // job-run: a batch stopped by a refused hold ends with an error that says to check the report by hand, never "batch done".
    fresh(); JobRunner::$result = ['done' => false, 'stopped' => true, 'status' => 'import_gate_hold_rejected', 'processed' => 2, 'success' => 1,
        'message' => '有訂閱沒能進匯入閘門，這一批已停下（hold_rejected）。'];
    $stopped = false;
    try { (new Command())->job_run(['41'], []); } catch (CliStop) { $stopped = true; }
    check($stopped && str_contains(out(), 'hold_rejected') && str_contains(out(), 'job-run 41') && !str_contains(out(), 'Batch done') && !str_contains(out(), 'success:'),
        'C16 job-run stops on a refused hold, points to the report and says how to go on');
    // job-run: an order import held back because the Meian plugin is too old ends with that sentence as an error (exit code 1), never "batch done".
    fresh(); JobRunner::$result = ['done' => false, 'stopped' => true, 'status' => 'meian_update_required',
        'message' => "美安外掛的版本太舊，請先更新美安外掛，再匯入訂單。\n這個工作和套件都留著。"];
    $stopped = false;
    try { (new Command())->job_run(['41'], []); } catch (CliStop) { $stopped = true; }
    check($stopped && str_contains(out(), '美安外掛的版本太舊，請先更新美安外掛，再匯入訂單。 這個工作和套件都留著。') && str_contains(out(), 'job-run 41')
        && !str_contains(out(), 'Batch done') && !str_contains(out(), 'success:'),
        'C17 job-run stops on a too old Meian plugin with the reason and how to go on');
    // job-run: more batches remain — run the command again; the site schedule takes the job over 10 minutes after the command's last batch.
    fresh(); JobRunner::$result = ['done' => false, 'status' => 'running', 'processed' => 3, 'success' => 3];
    $stopped = false;
    try { (new Command())->job_run(['41'], []); } catch (CliStop) { $stopped = true; }
    check(!$stopped && str_contains(out(), 'run this command again') && str_contains(out(), '10 minutes after the last batch run by this command')
        && !str_contains(out(), 'they also run on the site schedule'), 'C18 job-run with more batches left says how they go on');

    echo "Subscription release: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
