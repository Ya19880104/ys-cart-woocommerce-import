<?php
/**
 * Table checks take the table name literally. In `SHOW TABLES LIKE`, `_` matches any one character and `%` any run, so the
 * name has to be escaped first; otherwise another table that sorts first and only matches through a wildcard comes back,
 * and a table that is there looks missing (download permissions not exported, imported orders not found, deleted orders'
 * source rows left behind). Fake wpdb only; it answers SHOW TABLES LIKE the way MySQL does.
 *   php -n tests/unit/table-lookup-literal.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('ARRAY_A', 'ARRAY_A');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');

    final class LikeDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        /** @var list<string> tables on this site */
        public array $tables = [];
        /** @var array<int, list<array<string, mixed>>> download permission rows by order id */
        public array $permissions = [];
        /** @var array<string, int> YS order id by source order id */
        public array $sources = [];
        public array $deletes = [];
        public array $reads = [];
        /** Names compared without letter case, as MySQL does with lower_case_table_names=2. */
        public bool $caseless = false;
        /** As wpdb: `_`, `%` and the backslash are escaped for LIKE. */
        public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }
        public function prepare(string $sql, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            foreach ($args as $arg) {
                $sql = preg_replace_callback('/%[sdf]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1);
            }
            return $sql;
        }
        /** SHOW TABLES LIKE as MySQL answers it (first match in name order), and the order source lookup. */
        public function get_var(string $sql): ?string {
            $this->reads[] = $sql;
            if (preg_match("/^SHOW TABLES LIKE '([^']*)'\z/", $sql, $t) === 1) {
                $regex = '';
                for ($i = 0, $n = strlen($t[1]); $i < $n; $i++) {
                    $c = $t[1][$i];
                    if ($c === '\\' && $i + 1 < $n) { $regex .= preg_quote($t[1][++$i], '/'); continue; }
                    $regex .= $c === '_' ? '.' : ($c === '%' ? '.*' : preg_quote($c, '/'));
                }
                $names = $this->tables;
                sort($names, SORT_STRING);
                foreach ($names as $name) {
                    if (preg_match('/^' . $regex . '\z/s' . ($this->caseless ? 'i' : ''), $name) === 1) { return $name; }
                }
                return null;
            }
            if (preg_match("/^SELECT order_id FROM wp_ys_ec_order_sources WHERE .* source_order_id = '([^']*)' LIMIT 1\z/s", $sql, $s) === 1) {
                return isset($this->sources[$s[1]]) ? (string)$this->sources[$s[1]] : null;
            }
            throw new \RuntimeException('unexpected read ' . $sql);
        }
        public function get_results(string $sql, mixed $output = null): array {
            $this->reads[] = $sql;
            if (preg_match('/FROM wp_woocommerce_downloadable_product_permissions\s+WHERE order_id = ([0-9]+)/', $sql, $o) !== 1) {
                throw new \RuntimeException('unexpected read ' . $sql);
            }
            return $this->permissions[(int)$o[1]] ?? [];
        }
        public function delete(string $table, array $where, array $format = []): int|false {
            $this->deletes[] = [$table, $where];
            return 1;
        }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Woo\DownloadPermissionExporter;
    use YangSheep\YsCartWooImport\YsCart\OrderSourceRepository;

    $root = dirname(__DIR__, 2);
    foreach (['Woo/DownloadPermissionExporter.php', 'YsCart/OrderSourceRepository.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function likeDb(array $tables): LikeDb {
        $db = $GLOBALS['wpdb'] = new LikeDb();
        $db->tables = $tables;
        // OrderSourceRepository remembers the answer for the request; each case starts without it.
        (new \ReflectionProperty(OrderSourceRepository::class, 'tableExists'))->setValue(null, null);
        return $db;
    }

    $permissions = 'wp_woocommerce_downloadable_product_permissions';
    $lookAlike = 'wp1woocommerce_downloadable_product_permissions';
    $row = ['permission_id' => '7', 'download_id' => 'd-1', 'product_id' => '40', 'order_id' => '55', 'downloads_remaining' => '',
        'access_granted' => '2026-06-01 00:00:00', 'access_expires' => '', 'download_count' => '2'];

    // ── download permissions of an order ──
    $db = likeDb([$permissions]); $db->permissions[55] = [$row];
    check(((new DownloadPermissionExporter())->forOrder(55)[0]['source_permission_id'] ?? '') === '7', 'TL1 an order with download permissions exports them');
    $db = likeDb([$lookAlike, $permissions]); $db->permissions[55] = [$row];
    $out = (new DownloadPermissionExporter())->forOrder(55);
    check(count($out) === 1 && ($out[0]['download_id'] ?? '') === 'd-1',
        'TL2 a table that sorts first and only matches with `_` as a wildcard does not hide the permissions table');
    $db = likeDb([$lookAlike]); $db->permissions[55] = [$row];
    check((new DownloadPermissionExporter())->forOrder(55) === [] && count($db->reads) === 1,
        'TL3 without the permissions table nothing is read, even when a look-alike table is there');
    $db = likeDb(['WP_woocommerce_downloadable_product_permissions']); $db->caseless = true; $db->permissions[55] = [$row];
    check((new DownloadPermissionExporter())->forOrder(55) === [] && count($db->reads) === 1,
        'TL3b a table whose name differs only in letter case is not taken for the permissions table');

    // ── the order source table: find an imported order, clean up after a deleted one ──
    $sources = 'wp_ys_ec_order_sources';
    $sourcesLookAlike = 'wp1ys_ec_order_sources';
    $db = likeDb([$sources]); $db->sources['1044'] = 900;
    check((new OrderSourceRepository())->findOrderId('fp', '1044') === 900, 'TL4 an imported order is found by its source order id');
    $db = likeDb([$sourcesLookAlike, $sources]); $db->sources['1044'] = 900;
    check((new OrderSourceRepository())->findOrderId('fp', '1044') === 900,
        'TL5 a look-alike table that sorts first does not make the order source table look missing (the order is found, not imported twice)');
    $db = likeDb([$sourcesLookAlike, $sources]);
    check((new OrderSourceRepository())->deleteByYsOrderId(900) === 1 && ($db->deletes[0] ?? null) === [$sources, ['order_id' => 900]],
        'TL6 deleting a YS order still removes its source row (and the email kept in it)');
    $db = likeDb([$sourcesLookAlike]); $db->sources['1044'] = 900;
    check((new OrderSourceRepository())->findOrderId('fp', '1044') === null && count($db->reads) === 1,
        'TL7 without the order source table nothing else is read, even when a look-alike table is there');
    $db = likeDb(['WP_ys_ec_order_sources']); $db->caseless = true; $db->sources['1044'] = 900;
    check((new OrderSourceRepository())->findOrderId('fp', '1044') === null && count($db->reads) === 1,
        'TL7b a table whose name differs only in letter case is not taken for the order source table');

    // ── every table check in src/ escapes the name it asks LIKE about ──
    $unescaped = [];
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') { continue; }
        $lines = file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [];
        foreach ($lines as $i => $line) {
            if (stripos($line, 'SHOW TABLES LIKE') === false) { continue; }
            // The escaped name is built on the same line or in the three lines before it.
            $near = implode("\n", array_slice($lines, max(0, $i - 3), min(4, $i + 1)));
            if (!str_contains($near, 'esc_like(')) {
                $unescaped[] = substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $root)) + 1) . ':' . ($i + 1);
            }
        }
    }
    sort($unescaped);
    check($unescaped === [], 'TL8 every SHOW TABLES LIKE in src/ escapes the name with esc_like()' . ($unescaped === [] ? '' : ': ' . implode(', ', $unescaped)));

    echo "Table lookup literal: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
