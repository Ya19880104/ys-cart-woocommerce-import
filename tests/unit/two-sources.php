<?php
/**
 * Two old sites moved into one new site (job option allow_other_source), with the same old numbers, product code, product
 * slug and emails on both sides: each source keeps its own records, nothing of the first source is written over, and no
 * order, card or product is tied to the wrong person. Real importers and maps; a stand-in core that picks an existing
 * product the way the core does (source record, then product code, then slug). Finite wpdb, no SQL acceptance claim.
 *   php -n -d extension=mbstring tests/unit/two-sources.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    define('YS_ECOMMERCE_ENCRYPTION_KEY', 'not-a-real-key');
    function current_time(string $type): string { return '2027-01-01 10:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function is_email(string $email): bool { return str_contains($email, '@'); }
    $GLOBALS['users'] = [];
    function email_exists(string $email): int|false { return $GLOBALS['users'][$email] ?? false; }
    function sanitize_user(string $login): string { return preg_replace('/[^a-z0-9_.-]/i', '', $login) ?? ''; }
    function username_exists(string $login): int|false { return false; }
    function wp_generate_password(int $len, bool $special, bool $extra): string { return str_repeat('x', $len); }
    function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000000'; }
    function get_role(string $role): ?object { return (object)['name' => $role, 'capabilities' => ['read' => true]]; }
    function is_wp_error(mixed $thing): bool { return false; }
    $GLOBALS['userMeta'] = [];
    function update_user_meta(int $id, string $key, mixed $value): bool { $GLOBALS['userMeta'][$id][$key] = $value; return true; }
    function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['userMeta'][$id][$key] ?? ''; }
    function get_user_by(string $field, mixed $value): object|false { return false; }
    function user_can(int|object $id, string $cap): bool { return false; }
    function clean_user_cache(int $id): void {}
    function wp_password_needs_rehash(string $hash, int $userId = 0): bool { return false; }
    function wp_insert_user(array $data): int { return $GLOBALS['users'][$data['user_email']] = 901 + count($GLOBALS['users']); }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return $hook === 'ys_wc_import_token_mappers' ? ['cwtpfw' => $GLOBALS['tokenMapper']] : $value; }

    /** Maps, the core's source table and products in memory; every other write is accepted and forgotten. */
    final class TwoSourceDb {
        public string $prefix = 'wp_';
        public string $users = 'wp_users';
        public string $last_error = '';
        public int $insert_id = 0;
        /** @var array<int, array<string, mixed>> */
        public array $maps = [];
        /** @var array<int, array{fp: string, source: string, product: int}> */
        public array $sources = [];
        /** @var array<int, array<string, mixed>> */
        public array $products = [];
        /** @var list<array<string, mixed>> */
        public array $errors = [];
        /** Reads that are not understood here: none may be left over, a guess would hide a wrong query. */
        public array $unknown = [];
        public array $reads = [];
        public bool $failOwners = false;
        public function suppress_errors(bool $on = true): bool { return false; }
        public function prepare(string $sql, mixed ...$args): string { return $sql . "\n" . json_encode($args); }
        /** @return array{0: string, 1: list<mixed>} */
        private function parts(string $query): array {
            $at = strrpos($query, "\n[");
            return $at === false ? [$query, []] : [substr($query, 0, $at), (array)json_decode(substr($query, $at + 1), true)];
        }
        private function rows(string $query): array {
            [$sql, $args] = $this->parts($query);
            $this->reads[] = $sql;
            $this->last_error = '';
            if (str_contains($sql, 'wp_ys_wc_migration_maps')) {
                if (str_contains($sql, 'source_fingerprint = %s AND entity = %s AND source_id = %s')) {
                    return $this->pick($this->maps, ['source_fingerprint' => $args[0], 'entity' => $args[1], 'source_id' => $args[2]]);
                }
                if (str_contains($sql, 'entity = %s AND target_type = %s AND target_id = %d')) {
                    if ($this->failOwners) { $this->last_error = 'gone'; return []; }
                    $found = $this->pick($this->maps, ['entity' => $args[0], 'target_type' => $args[1], 'target_id' => $args[2]]);
                    return str_contains($sql, 'source_fingerprint <> %s') ? array_values(array_filter($found, static fn (array $r): bool => $r['source_fingerprint'] !== $args[3])) : $found;
                }
            }
            if (str_contains($sql, 'wp_ys_ec_product_import_sources') && str_contains($sql, 'product_id = %d') && str_contains($sql, 'source_fingerprint <> %s')) {
                return array_values(array_filter($this->sources, static fn (array $r): bool => $r['product'] === (int)$args[0] && $r['fp'] !== $args[1]));
            }
            if (preg_match('/FROM wp_ys_ec_products WHERE (sku|slug) = %s AND id <> %d/', $sql, $m) === 1) {
                return array_values(array_filter($this->products, static fn (array $r): bool => (string)($r[$m[1]] ?? '') === $args[0] && $r['id'] !== (int)$args[1]));
            }
            if (str_contains($sql, 'FROM wp_ys_ec_products WHERE id = %d')) { return $this->pick($this->products, ['id' => $args[0]]); }
            if (str_contains($sql, 'product_attributes') || str_contains($sql, 'wp_ys_wc_migration_jobs')) { return []; }
            $this->unknown[] = $sql;
            return [];
        }
        private function pick(array $rows, array $where): array {
            return array_values(array_filter($rows, static function (array $row) use ($where): bool {
                foreach ($where as $key => $value) { if ((string)($row[$key] ?? '') !== (string)$value) { return false; } }
                return true;
            }));
        }
        public function get_row(string $sql, mixed $output = null): object|array|null {
            $row = $this->rows($sql)[0] ?? null;
            return $row === null ? null : ($output === 'ARRAY_A' ? $row : (object)$row);
        }
        public function get_results(string $sql, mixed $output = null): array { $rows = $this->rows($sql); return $output === 'ARRAY_A' ? $rows : array_map(static fn (array $r): object => (object)$r, $rows); }
        public function get_var(string $sql): ?string { $row = $this->rows($sql)[0] ?? null; return $row === null ? null : (string)reset($row); }
        public function get_col(string $sql): array { return array_map(static fn (array $r): string => (string)$r['id'], $this->rows($sql)); }
        public function insert(string $table, array $data): int {
            $this->last_error = '';
            if ($table === 'wp_ys_wc_migration_maps') { $id = count($this->maps) + 1; $this->maps[$id] = ['id' => $id] + $data; $this->insert_id = $id; }
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; }
            return 1;
        }
        public function update(string $table, array $data, array $where): int {
            $this->last_error = '';
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[(int)$where['id']] = $data + $this->maps[(int)$where['id']]; }
            return 1;
        }
        public function query(string $sql): int { return 0; }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSProduct { public static function find(int $id): ?object { return isset($GLOBALS['wpdb']->products[$id]) ? (object)$GLOBALS['wpdb']->products[$id] : null; } }
    final class YSCustomer {
        public static array $rows = [];
        public static function convert_wp_user(int $userId): int {
            foreach (self::$rows as $id => $row) { if ($row->user_id === $userId) { return $id; } }
            $id = 301 + count(self::$rows);
            self::$rows[$id] = (object)['id' => $id, 'user_id' => $userId, 'email' => (string)array_search($userId, $GLOBALS['users'], true), 'birthday' => null];
            return $id;
        }
        public static function update(int $id, array $data): bool { foreach ($data as $key => $value) { self::$rows[$id]->{$key} = $value; } return true; }
        public static function find(int $id): ?object { return isset(self::$rows[$id]) ? clone self::$rows[$id] : null; }
        public static function find_by_email(string $email): ?object { foreach (self::$rows as $row) { if ($row->email === $email) { return clone $row; } } return null; }
    }
}

namespace YangSheep\Ecommerce\Services\Projection {
    final class YSCatalogMutationUncertain extends \RuntimeException {}
    final class YSProductImportPayload {
        public function __construct(public array $input) {}
        public static function from_array(array $input): ?self { return new self($input); }
    }
    final class YSProductImportSource {
        public static function tables(string $prefix): array { return [$prefix . 'ys_ec_product_import_sources', $prefix . 'ys_ec_product_attributes', $prefix . 'ys_ec_digital_files', $prefix . 'ys_ec_products']; }
        public static function find(object $db, string $namespace, string $fingerprint, string $kind, string $owner, string $item = ''): array {
            foreach ($db->sources as $row) {
                if ($kind === 'product' && $row['fp'] === $fingerprint && $row['source'] === $owner) { return ['status' => 'found', 'product_id' => $row['product'], 'target_id' => $row['product'], 'target_type' => 'ys_product']; }
            }
            return ['status' => 'missing'];
        }
    }
    /** Picks the existing product as the core does: source record, the importer's own map, then product code, then slug. */
    final class YSCatalogMutationCoordinator {
        public function __construct(private object $db) {}
        public static function unavailable(object $db): bool { return false; }
        public function import_source_product(YSProductImportPayload $payload): array {
            $in = $payload->input; $row = $in['product']; $id = 0;
            $bound = YSProductImportSource::find($this->db, 'woocommerce', $in['fingerprint'], 'product', $in['source_product_id']);
            if ($bound['status'] === 'found') { $id = $bound['product_id']; }
            elseif ($in['legacy_product_id'] !== null) { $id = $in['legacy_product_id']; }
            else {
                foreach (['sku', 'slug'] as $field) {
                    if (($row[$field] ?? '') === '') { continue; }
                    foreach ($this->db->products as $product) { if ($product[$field] === $row[$field]) { $id = $product['id']; break 2; } }
                }
            }
            $skip = $id > 0 && $in['mode'] === 'skip';
            if ($id === 0) { $id = 71 + count($this->db->products); $this->db->products[$id] = ['id' => $id, 'sku' => '', 'slug' => '']; }
            if (!$skip) {
                foreach ($this->db->products as $product) { if ($product['id'] !== $id && $product['slug'] === ($row['slug'] ?? null)) { return ['committed' => false, 'reason' => 'slug_taken']; } }
                $this->db->products[$id] = $row + $this->db->products[$id];
            }
            if ($bound['status'] !== 'found') { $this->db->sources[] = ['fp' => $in['fingerprint'], 'source' => $in['source_product_id'], 'product' => $id]; }
            return ['committed' => true, 'product_id' => $id, 'skipped' => $skip];
        }
    }
}

namespace YangSheep\Ecommerce\Services\Member {
    /** The member totals and tier of the core (3.0.7): remembers what it is given. */
    final class YSMemberImportTotals { public static function present(object $customer): bool { return isset($customer->old_spent); } }
    final class YSMemberTierImport {
        public static array $sent = [];
        public static function ready(): bool { return true; }
        public static function set_for_customer(int $id, array $row): array {
            self::$sent[] = [$id, $row];
            if (isset($row['total_spent'])) { \YangSheep\Ecommerce\Models\YSCustomer::$rows[$id]->old_spent = $row['total_spent']; }
            return ['status' => 'updated', 'problems' => []];
        }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        /** @var array<string, list<array<string, mixed>>> */
        public static array $files = [];
        public function readManifest(string $path): array { return ['entities' => [], 'files' => []]; }
        public function streamJsonLines(string $path, string $entry): \Generator { yield from self::$files[$entry] ?? []; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSCustomer;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenImporter;
    use YangSheep\YsCartWooImport\YsCart\CustomerImporter;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'Database/YSCwciOtherSource.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciMigrationFields.php',
        'YsCart/YSCwciPriceRule.php', 'YsCart/YSCwciFieldGuard.php', 'YsCart/ProductImporter.php', 'YsCart/YSCwciBirthday.php', 'YsCart/YSCwciPasswordImport.php', 'YsCart/YSCwciPersonName.php',
        'YsCart/YSCwciOrderImportPolicy.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'YsCart/CustomerMapper.php', 'YsCart/YSCwciAccountFacts.php',
        'YsCart/YSCwciCustomerRoles.php', 'YsCart/YSCwciMemberTier.php', 'YsCart/CustomerImporter.php', 'YsCart/YSCwciDeliveryTime.php', 'YsCart/OrderImporter.php',
        'Tokens/YSCwciTokenImporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void { $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; }

    $a = str_repeat('a1c3e5', 10) . 'a1c3';
    $b = str_repeat('b2d4f6', 10) . 'b2d4';
    $fresh = static function (): TwoSourceDb {
        $GLOBALS['users'] = []; $GLOBALS['userMeta'] = []; YSCustomer::$rows = [];
        return $GLOBALS['wpdb'] = new TwoSourceDb();
    };
    $run = static function (string $importer, string $fp, string $mode, string $file, array $rows, bool $other = true): array {
        PackageReader::$files = [$file => $rows];
        $GLOBALS['wpdb']->errors = [];
        return (new $importer())->importBatch(9, ['file_path' => 'finite', 'source_fingerprint' => $fp, 'mode' => $mode, 'sideload_images' => false] + ($other ? ['allow_other_source' => true] : []),
            $file === 'products.jsonl' ? ['stage' => 'products'] : [], ['max_rows' => 50]);
    };
    $lists = static function (string $importer, string $fp, string $mode, string $file, array $rows) use ($run): array {
        // the lists of a run, as kept for the end of the report
        PackageReader::$files = [$file => $rows];
        $one = new $importer();
        $one->importBatch(9, ['file_path' => 'finite', 'source_fingerprint' => $fp, 'mode' => $mode, 'sideload_images' => false, 'allow_other_source' => true],
            $file === 'products.jsonl' ? ['stage' => 'products'] : [], ['max_rows' => 50]);
        return \Closure::bind(fn (): array => $this->fields->listsWith([]), $one, $importer)();
    };
    $tee = static fn (string $name, string $sku = 'TEE', string $slug = 'tee', string $id = '401'): array
        => ['source_id' => $id, 'name' => $name, 'sku' => $sku, 'slug' => $slug, 'status' => 'publish', 'type' => 'simple', 'regular_price' => '100', 'price' => '100', 'attributes' => [], 'downloads' => []];
    $names = static fn (TwoSourceDb $db): array => array_column($db->products, 'title', 'id');

    // ── P products: the same old number, product code and slug on both old sites ──
    foreach (['skip', 'overwrite'] as $mode) {
        $db = $fresh();
        $run(ProductImporter::class, $a, $mode, 'products.jsonl', [$tee('甲站的上衣')], false);
        $first = $db->products[71] ?? [];
        check(($first['sku'] ?? '') === 'TEE' && ($first['slug'] ?? '') === 'tee' && count($db->products) === 1, "P1 {$mode}: the first source keeps its product code and slug");
        $result = $run(ProductImporter::class, $b, $mode, 'products.jsonl', [$tee('乙站的上衣')]);
        check(count($db->products) === 2 && ($db->products[71] ?? null) === $first, "P2 {$mode}: the second source makes its own product and leaves the first one as it is");
        $second = $db->products[72] ?? [];
        check(($second['title'] ?? '') === '乙站的上衣' && ($second['sku'] ?? '') === 'TEE-b2d4f6' && ($second['slug'] ?? '') === 'tee-b2d4f6' && ($result['success'] ?? 0) === 1,
            "P3 {$mode}: with the source mark behind the product code and the slug");
        $run(ProductImporter::class, $b, 'overwrite', 'products.jsonl', [$tee('乙站的上衣二')]);
        check($names($db) === [71 => '甲站的上衣', 72 => '乙站的上衣二'] && ($db->products[72]['sku'] ?? '') === 'TEE-b2d4f6' && ($db->products[72]['slug'] ?? '') === 'tee-b2d4f6',
            "P4 {$mode}: the second source again updates its own product only");
        $run(ProductImporter::class, $a, 'overwrite', 'products.jsonl', [$tee('甲站的上衣二')]);
        check($names($db) === [71 => '甲站的上衣二', 72 => '乙站的上衣二'] && $db->products[71]['sku'] === 'TEE' && $db->products[71]['slug'] === 'tee', "P5 {$mode}: the first source again updates its own product only, product code unchanged");
        check($db->unknown === [], "P6 {$mode}: every read is one this test knows: " . implode(' | ', array_unique($db->unknown)));
    }
    $db = $fresh();
    $run(ProductImporter::class, $a, 'skip', 'products.jsonl', [$tee('甲', 'AAA', 'tee'), $tee('甲二', '', 'cup', '402')], false);
    $run(ProductImporter::class, $b, 'skip', 'products.jsonl', [$tee('乙', 'BBB', 'tee'), $tee('乙二', '', 'cup', '402')]);
    check(array_column($db->products, 'slug', 'sku')['BBB'] === 'tee-b2d4f6' && count($db->products) === 4, 'P7 only the slug is the same: a product of its own, the product code stays');
    $db = $fresh();
    $db->products[71] = ['id' => 71, 'title' => '店家自己建的', 'sku' => 'TEE', 'slug' => 'shop-tee'];
    $run(ProductImporter::class, $b, 'overwrite', 'products.jsonl', [$tee('乙站的上衣')]);
    check($names($db) === [71 => '乙站的上衣'] && $db->products[71]['sku'] === 'TEE', 'P8 a product of the shop itself with the same product code is still matched, as before');
    $db = $fresh();
    $run(ProductImporter::class, $a, 'skip', 'products.jsonl', [$tee('甲')], false);
    check(array_filter($db->reads, static fn (string $sql): bool => str_contains($sql, 'product_import_sources') || str_contains($sql, 'AND id <> %d')) === [], 'P9 a site with one source asks nothing more per product');
    $listed = $lists(ProductImporter::class, $b, 'skip', 'products.jsonl', [$tee('乙')]);
    check(($listed['product_renamed_other_source']['ids'] ?? null) === ['商品 401：貨號、網址代稱'], 'P10 the report lists the product and what got the mark');
    $db->failOwners = true;
    $before = $db->products;
    $result = $run(ProductImporter::class, str_repeat('c7', 32), 'overwrite', 'products.jsonl', [$tee('丙')]);
    check($db->products === $before && ($result['success'] ?? null) === 0 && ($result['processed'] ?? null) === 1, 'P11 who made the product cannot be read: nothing is written, the row is reported');

    // ── C members: the same old number, and the same email ──
    $member = static fn (string $id, string $email, string $name, string $phone): array => ['source_id' => $id, 'email' => $email, 'display_name' => $name, 'login' => 'm' . $id,
        'billing' => ['first_name' => $name, 'phone' => $phone, 'country' => 'JP', 'city' => 'X', 'address_1' => $name . ' 1'], 'shipping' => []];
    $db = $fresh();
    $run(CustomerImporter::class, $a, 'overwrite', 'customers.jsonl', [$member('12', 'one@example.invalid', 'Ann', '0911'), $member('13', 'two@example.invalid', 'Bob', '0922')], false);
    $mine = array_map(static fn (object $row): array => (array)$row, YSCustomer::$rows);
    $listed = $lists(CustomerImporter::class, $b, 'overwrite', 'customers.jsonl', [$member('12', 'three@example.invalid', 'Cat', '0933'), $member('99', 'two@example.invalid', 'Dan', '0944')]);
    $target = static function (string $fp, string $id) use (&$db): int {
        foreach ($db->maps as $row) { if ($row['source_fingerprint'] === $fp && $row['entity'] === 'customer' && $row['source_id'] === $id) { return (int)$row['target_id']; } }
        return 0;
    };
    check($target($a, '12') > 0 && $target($b, '12') > 0 && $target($a, '12') !== $target($b, '12'), 'C1 the same old number on both sites is two members');
    check($target($b, '99') === $target($a, '13') && count(YSCustomer::$rows) === 3, 'C2 the same email is one member');
    check((array)YSCustomer::$rows[$target($a, '13')] === $mine[$target($a, '13')], 'C3 overwrite: the second source does not write over the member of the first one');
    check(($listed['customer_other_source']['ids'] ?? null) === ['會員 99'] && !isset($listed['customer_restored']), 'C4 the report lists that member');
    $run(CustomerImporter::class, $a, 'overwrite', 'customers.jsonl', [$member('13', 'two@example.invalid', 'Bob', '0955')]);
    check((YSCustomer::$rows[$target($a, '13')]->phone ?? '') === '0955', 'C5 the first source still updates its own member');
    $run(CustomerImporter::class, $b, 'overwrite', 'customers.jsonl', [$member('12', 'three@example.invalid', 'Cat', '0966')]);
    check((YSCustomer::$rows[$target($b, '12')]->phone ?? '') === '0966', 'C6 and so does the second source');
    $GLOBALS['users']['shop@example.invalid'] = 950;
    YSCustomer::$rows[350] = (object)['id' => 350, 'user_id' => 950, 'email' => 'shop@example.invalid', 'phone' => '0900', 'birthday' => null];
    $run(CustomerImporter::class, $b, 'overwrite', 'customers.jsonl', [$member('14', 'shop@example.invalid', 'Eve', '0977')]);
    check(YSCustomer::$rows[350]->phone === '0977', 'C7 a member no import made is updated as before');

    $sent = static function (array $first, array $second) use ($fresh, $run, $member, $a, $b): array {
        $fresh();
        $run(CustomerImporter::class, $a, 'overwrite', 'customers.jsonl', [$member('13', 'two@example.invalid', 'Bob', '0922') + ['member' => $first]], false);
        \YangSheep\Ecommerce\Services\Member\YSMemberTierImport::$sent = [];
        $run(CustomerImporter::class, $b, 'overwrite', 'customers.jsonl', [$member('99', 'two@example.invalid', 'Dan', '0944') + ['member' => $second]]);
        return array_column(\YangSheep\Ecommerce\Services\Member\YSMemberTierImport::$sent, 1);
    };
    check($sent(['total_spent' => '1000', 'total_orders' => 3, 'tier' => 'gold'], ['total_spent' => '50', 'total_orders' => 1, 'tier' => 'silver']) === [],
        'C8 what the first source brought (total spent, orders, tier) stays, also with overwrite');
    check($sent(['total_spent' => '1000', 'total_orders' => 3], ['total_spent' => '50', 'total_orders' => 1, 'tier' => 'silver']) === [['tier' => 'silver']],
        'C9 a tier the first source did not bring is filled in, the totals stay');

    // ── O orders without an email: the same old order number on both sites ──
    $db = $fresh();
    $buyer = static function (string $fp, string $order, bool $other): int {
        $one = (new ReflectionClass(OrderImporter::class))->newInstanceWithoutConstructor();
        \Closure::bind(function () use ($other): void { if (property_exists($this, 'otherSources')) { $this->otherSources = $other; } }, $one, OrderImporter::class)();
        return \Closure::bind(fn (): array => $this->resolveCustomer(9, $fp, ['source_id' => $order, 'number' => $order, 'customer_id' => 0, 'billing_email' => '', 'billing' => ['first_name' => $fp[0]]]), $one, OrderImporter::class)()['customer_id'];
    };
    $guestA = $buyer($a, '77', false);
    $guestB = $buyer($b, '77', true);
    check($guestA > 0 && $guestB > 0 && $guestA !== $guestB, 'O1 two buyers without an email are two guests, not one');
    check($buyer($b, '77', true) === $guestB && $buyer($a, '77', true) === $guestA, 'O2 each order finds its own guest again');
    check(YSCustomer::$rows[$guestA]->email === 'imported-order-77@example.invalid' && YSCustomer::$rows[$guestB]->email === 'imported-order-77-b2d4f6@example.invalid', 'O3 only the later source gets the mark');
    $source = (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
    check(str_contains($source, "\$this->otherSources = (\$options['allow_other_source'] ?? false) === true;"), 'O4 the order import takes it from the job option');

    // ── T saved cards: the same old card number and member number on both sites ──
    $db = $fresh();
    $run(CustomerImporter::class, $a, 'skip', 'customers.jsonl', [$member('12', 'one@example.invalid', 'Ann', '0911')], false);
    $run(CustomerImporter::class, $b, 'skip', 'customers.jsonl', [$member('12', 'three@example.invalid', 'Cat', '0933')]);
    $asked = [];
    $GLOBALS['tokenMapper'] = static function (array $row, array $context) use (&$asked): array { $asked[] = $context['customer_id']; return ['status' => 'created', 'card_id' => 500 + count($asked)]; };
    foreach ([$a, $b] as $i => $fp) {
        (new YSCwciTokenImporter())->import(9, $fp, ['header' => ['package_id' => str_repeat((string)$i, 32), 'gateway_id' => 'cwtpfw', 'source_fingerprint' => $fp],
            'rows' => [['row_seq' => 1, 'woo_token_id' => '5', 'woo_user_id' => '12', 'token' => 'k:::t' . $i, 'last4' => '424' . $i]]], false);
    }
    check($asked === [$target($a, '12'), $target($b, '12')] && $asked[0] !== $asked[1], 'T1 each card goes to the member of its own source');
    $cards = array_column(array_filter($db->maps, static fn (array $r): bool => $r['entity'] === 'payment_token'), 'target_id', 'source_fingerprint');
    check($cards === [$a => 501, $b => 502], 'T2 and each source remembers its own card');

    $text = YSCwciMigrationFields::listSentence('product_renamed_other_source', ['商品 401：貨號']) . YSCwciMigrationFields::listSentence('customer_other_source', ['會員 99']);
    check(!str_contains($text, 'other_source') && !str_contains($text, '%') && str_contains($text, '來源'), 'R1 both lists have a sentence');
    $text = YSCwciMigrationFields::summary('member_tier', ['member_already' => 11]);
    check(str_contains($text, '同一個舊站要更新成現在的數字，請選「覆蓋已匯入」') && str_contains($text, '另一個舊站先帶過的，保留先匯的那一站') && !str_contains($text, '忽略已匯入') && str_ends_with($text, ' 11 筆。'),
        'R2 totals and tier brought before: the sentence is true for both modes and for the later source');

    echo "Two sources: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
