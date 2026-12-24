<?php
/**
 * Export pack proof. The WP-CLI export of customers, products, orders and coupons runs end to end through the real
 * command, job controller, job runner, exporters, package writer and private storage, over a fake WordPress/WooCommerce
 * site that records every write:
 *   P1 nothing is written to WooCommerce or WordPress data: no table but the plugin's own job and report tables, no
 *      option but the plugin's own job locks, no meta, post, user, term, transient or schedule write, no setter or save
 *      on a WooCommerce object, no WooCommerce hook fired, no outgoing request;
 *   P2 the files land only in the private folder outside the site root (dirname(ABSPATH)/ys-cwci-private);
 *   P3 running the export again after a run that died in the middle of a batch gives the same files as a run that was
 *      never interrupted; the half-written package of the dead run is left alone and never mixed in.
 *   php -n -d extension=zip tests/unit/export-pack-proof.php
 */
declare(strict_types=1);

namespace {
    $root = dirname(__DIR__, 2);
    $tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/ys-cwci-pack-' . bin2hex(random_bytes(6));
    if (!mkdir($tmp . '/site/wp-content/uploads', 0777, true)) {
        throw new RuntimeException('Cannot create the fixture site.');
    }
    define('ABSPATH', $tmp . '/site/');
    define('WP_CONTENT_DIR', $tmp . '/site/wp-content');
    define('WP_CLI', true);
    define('WC_VERSION', '9.9.0');
    if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
    if (!defined('OBJECT')) { define('OBJECT', 'OBJECT'); }

    // ── recorder ──
    $GLOBALS['h'] = [
        'writes' => [], 'option_writes' => [], 'object_writes' => [], 'actions' => [], 'http' => [],
        'options' => ['siteurl' => 'https://old.example', 'home' => 'https://old.example'],
    ];
    function h_write(string $what, string $detail = ''): void { $GLOBALS['h']['writes'][] = $what . ($detail !== '' ? ':' . $detail : ''); }

    // ── options ──
    function get_option(string $key, mixed $default = false): mixed {
        return array_key_exists($key, $GLOBALS['h']['options']) ? $GLOBALS['h']['options'][$key] : $default;
    }
    function add_option(string $key, mixed $value = '', string $deprecated = '', mixed $autoload = null): bool {
        $GLOBALS['h']['option_writes'][] = 'add:' . $key;
        if (array_key_exists($key, $GLOBALS['h']['options'])) { return false; }
        $GLOBALS['h']['options'][$key] = $value;
        return true;
    }
    function update_option(string $key, mixed $value, mixed $autoload = null): bool {
        $GLOBALS['h']['option_writes'][] = 'update:' . $key;
        $GLOBALS['h']['options'][$key] = $value;
        return true;
    }
    function delete_option(string $key): bool {
        $GLOBALS['h']['option_writes'][] = 'delete:' . $key;
        $had = array_key_exists($key, $GLOBALS['h']['options']);
        unset($GLOBALS['h']['options'][$key]);
        return $had;
    }

    // ── every other WordPress / WooCommerce write: recorded, never expected ──
    foreach (['update_post_meta', 'add_post_meta', 'delete_post_meta', 'update_user_meta', 'add_user_meta', 'delete_user_meta',
        'update_term_meta', 'add_term_meta', 'delete_term_meta', 'update_metadata', 'add_metadata', 'delete_metadata',
        'wp_insert_post', 'wp_update_post', 'wp_delete_post', 'wp_trash_post', 'wp_insert_user', 'wp_update_user', 'wp_delete_user',
        'wp_set_object_terms', 'wp_set_post_terms', 'wp_insert_term', 'wp_update_term', 'set_transient', 'delete_transient',
        'set_site_transient', 'delete_site_transient', 'update_site_option', 'add_site_option', 'delete_site_option',
        'wp_schedule_event', 'wp_schedule_single_event', 'wp_unschedule_event', 'wp_clear_scheduled_hook',
        'as_enqueue_async_action', 'as_schedule_single_action', 'as_schedule_recurring_action', 'as_unschedule_action',
        'wc_update_product_stock', 'wc_delete_product_transients', 'wc_create_order', 'wc_reduce_stock_levels',
        'wc_update_coupon_usage_counts', 'wp_mail', 'wp_cache_flush'] as $writer) {
        eval('function ' . $writer . '(...$args) { h_write("' . $writer . '"); return false; }');
    }
    function do_action(string $hook, mixed ...$args): void { $GLOBALS['h']['actions'][] = $hook; }
    // The in-memory part of the object cache may be emptied between batches; the whole (shared) cache is a write above.
    $GLOBALS['h']['runtime_flushes'] = 0;
    function wp_cache_supports(string $feature): bool { return $feature === 'flush_runtime'; }
    function wp_cache_flush_runtime(): bool { ++$GLOBALS['h']['runtime_flushes']; return true; }
    foreach (['wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_safe_remote_get', 'wp_safe_remote_post'] as $http) {
        eval('function ' . $http . '(...$args) { $GLOBALS["h"]["http"][] = "' . $http . '"; return ["response" => ["code" => 0], "body" => ""]; }');
    }
    function wp_remote_retrieve_response_code(mixed $r): int { return 0; }
    function wp_remote_retrieve_body(mixed $r): string { return ''; }
    function wp_next_scheduled(string $hook, array $args = []): bool { return false; }

    // ── reads and helpers ──
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return $value; }
    function __(string $text, string $domain = ''): string { return $text; }
    function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false { return json_encode($value, $flags, $depth); }
    function current_time(string $type, bool $gmt = false): string|int { return $type === 'mysql' ? '2026-12-22 10:00:00' : 1798000000; }
    function sanitize_key(string $key): string { return strtolower((string)preg_replace('/[^a-z0-9_\-]/i', '', $key)); }
    function sanitize_title(string $title): string { return strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $title), '-')); }
    function get_current_user_id(): int { return 0; }
    function home_url(string $path = ''): string { return 'https://old.example' . $path; }
    function get_bloginfo(string $show = ''): string { return '6.9'; }
    function is_wp_error(mixed $thing): bool { return false; }
    function wp_upload_dir(mixed $time = null, bool $create = true, bool $refresh = false): array {
        return ['basedir' => ABSPATH . 'wp-content/uploads', 'baseurl' => 'https://old.example/wp-content/uploads', 'error' => false];
    }
    function wp_unslash(mixed $value): mixed { return is_string($value) ? stripslashes($value) : $value; }
    function wp_salt(string $scheme = 'auth'): string { return 'fixture-salt-' . $scheme; }
    function content_url(string $path = ''): string { return 'https://old.example/wp-content' . $path; }
    function is_multisite(): bool { return false; }
    function is_main_site(): bool { return true; }
    function wp_mkdir_p(string $dir): bool { return is_dir($dir) || mkdir($dir, 0777, true); }
    function wp_date(string $format, ?int $ts = null): string { return gmdate($format, $ts ?? 1798000000); }
    function maybe_unserialize(mixed $value): mixed { return is_string($value) && preg_match('/^a:\d+:\{/', $value) === 1 ? unserialize($value, ['allowed_classes' => false]) : $value; }
    function wp_get_post_terms(int $id, string $taxonomy, array $args = []): array {
        if ($taxonomy !== 'product_type') { return ['Tea']; }
        $product = $GLOBALS['site']['products'][$id] ?? null;
        return $product instanceof HProduct && $product->parent === 0 ? [$product->get_type()] : [];
    }
    function wp_get_attachment_url(int $id): string { return 'https://old.example/wp-content/uploads/img-' . $id . '.jpg'; }
    function wc_get_product_terms(int $id, string $taxonomy, array $args = []): array { return []; }
    function get_user_meta(int $id, string $key = '', bool $single = false): mixed { return $GLOBALS['site']['usermeta'][$id][$key] ?? ''; }
    /** Only the accounts in $site['admins'] can manage the site (the customer export leaves them out). */
    function user_can(mixed $user, string $cap): bool { return $cap === 'manage_options' && in_array(is_object($user) ? $user->ID : (int)$user, $GLOBALS['site']['admins'] ?? [], true); }
    function get_userdata(int $id): object|false {
        foreach ($GLOBALS['site']['users'] as $user) { if ($user->ID === $id) { return $user; } }
        return false;
    }
    function get_term(int $id, string $taxonomy = ''): ?object { return (object)['slug' => 'term-' . $id]; }
    function get_posts(array $args): array {
        if (($args['post_type'] ?? '') === 'product') {
            // the product export asks for the products of the types it leaves out (product_type NOT IN)
            $clause = $args['tax_query'][0] ?? [];
            return array_values(array_map(static fn (HProduct $p): int => $p->get_id(), array_filter($GLOBALS['site']['products'], static fn (HProduct $p): bool =>
                $p->parent === 0 && in_array($p->get_status(), (array)$args['post_status'], true) && !in_array($p->get_type(), (array)($clause['terms'] ?? []), true))));
        }
        $ids = array_keys($GLOBALS['site']['coupons']);
        sort($ids);
        return array_slice($ids, ((int)$args['paged'] - 1) * (int)$args['posts_per_page'], (int)$args['posts_per_page']);
    }
    function get_post_status(int $id): string|false { return $GLOBALS['site']['coupons'][$id]['status'] ?? false; }
    function get_post_meta(int $id, string $key = '', bool $single = false): mixed { return $GLOBALS['site']['couponmeta'][$id] ?? []; }
    function wc_get_coupon_id_by_code(string $code): int {
        foreach ($GLOBALS['site']['coupons'] as $id => $coupon) { if (strtolower($coupon['code']) === strtolower(trim($code))) { return $id; } }
        return 0;
    }
    function wc_format_coupon_code(string $code): string { return trim($code); }
    function wc_strtolower(string $text): string { return mb_strtolower($text); }
    function wc_get_products(array $args): array {
        $all = array_values(array_filter($GLOBALS['site']['products'], static fn (HProduct $p): bool => $p->parent === 0
            && in_array($p->get_status(), (array)$args['status'], true) && in_array($p->get_type(), (array)$args['type'], true)));
        usort($all, static fn (HProduct $a, HProduct $b): int => $a->get_id() <=> $b->get_id());
        return array_slice($all, ((int)$args['page'] - 1) * (int)$args['limit'], (int)$args['limit']);
    }
    function wc_get_product(int $id): HProduct|false { return $GLOBALS['site']['products'][$id] ?? false; }
    function wc_get_orders(array $args): array {
        $ids = array_keys($GLOBALS['site']['orders']);
        sort($ids);
        return array_slice($ids, ((int)$args['paged'] - 1) * (int)$args['limit'], (int)$args['limit']);
    }
    function wc_get_order(int $id): HOrder|false { return $GLOBALS['site']['orders'][$id] ?? false; }

    // ── WordPress / WooCommerce objects: getters only; any other call is recorded as a write attempt ──
    class HObj {
        public function __construct(public array $d) {}
        public function __call(string $name, array $args): mixed {
            if (str_starts_with($name, 'get_') || str_starts_with($name, 'is_')) {
                $key = (string)preg_replace('/^(get_|is_)/', '', $name);
                if (array_key_exists($key, $this->d)) { return $this->d[$key]; }
                return in_array($key, ['attributes', 'children', 'gallery_image_ids', 'items', 'shipping_methods', 'meta_data', 'used_by',
                    'email_restrictions', 'product_ids', 'excluded_product_ids', 'product_categories', 'excluded_product_categories', 'options'], true)
                    ? [] : (str_starts_with($name, 'is_') ? false : (str_starts_with($key, 'date_') ? null : ''));
            }
            $GLOBALS['h']['object_writes'][] = static::class . '::' . $name;
            return null;
        }
    }
    final class HDate {
        public function __construct(private int $ts) {}
        public function getTimestamp(): int { return $this->ts; }
        public function date(string $format): string { return gmdate($format, $this->ts); }
    }
    final class HProduct extends HObj {
        public int $parent = 0;
        public function is_type(string|array $type): bool { return in_array($this->d['type'], (array)$type, true); }
        public function get_meta(string $key, bool $single = true): mixed { return $this->d['meta'][$key] ?? ''; }
        public function get_shipping_class(): string { return (string)($this->d['shipping_class'] ?? ''); }
        public function is_virtual(): bool { return false; }
        public function is_downloadable(): bool { return false; }
        public function get_download_limit(): int { return -1; }
        public function get_download_expiry(): int { return -1; }
        public function get_downloads(): array { return []; }
    }
    final class HOrder extends HObj {
        public function get_coupon_codes(): array { return $this->d['coupon_codes'] ?? []; }
        public function get_refunds(): array { return []; }
        public function get_meta(string $key = '', bool $single = true): mixed { return $this->d['meta'][$key] ?? ''; }
    }
    final class HItem extends HObj {
        public function get_product(): mixed { return $GLOBALS['site']['products'][$this->d['product_id']] ?? null; }
    }
    final class WC_Coupon extends HObj {
        public function __construct(int $id) { parent::__construct(['id' => $id] + $GLOBALS['site']['coupons'][$id]); }
    }
    class WP_User {
        public int $ID = 0;
        public string $user_email = '';
        public string $user_login = '';
        public string $display_name = '';
        public string $user_registered = '';
        public string $user_pass = '';
        public array $roles = ['customer'];
        public function __call(string $name, array $args): mixed { $GLOBALS['h']['object_writes'][] = 'WP_User::' . $name; return null; }
    }
    final class WP_User_Query {
        private array $results;
        public function __construct(array $args) {
            $users = $GLOBALS['site']['users'];
            usort($users, static fn (WP_User $a, WP_User $b): int => $a->ID <=> $b->ID);
            $this->results = array_slice($users, ((int)$args['paged'] - 1) * (int)$args['number'], (int)$args['number']);
        }
        public function get_results(): array { return $this->results; }
    }

    // ── database: the plugin's three tables in memory; every write is recorded with its table ──
    final class HWpdb {
        public string $prefix = 'wp_';
        public int $insert_id = 0;
        public string $last_error = '';
        /** @var array<string, array<int, array<string, mixed>>> */
        public array $rows = [];
        public array $reads = [];
        public function prepare(string $query, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            $i = 0;
            return (string)preg_replace_callback('/%[dsf]/', static function (array $m) use (&$i, $args): string {
                $v = $args[$i++] ?? '';
                return match ($m[0]) { '%d' => (string)(int)$v, '%f' => (string)(float)$v, default => "'" . addslashes((string)$v) . "'" };
            }, $query);
        }
        public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }
        public function insert(string $table, array $data, mixed $format = null): int {
            h_write('db_insert', $table);
            $id = count($this->rows[$table] ?? []) + 1;
            $this->rows[$table][$id] = ['id' => $id] + $data;
            $this->insert_id = $id;
            return 1;
        }
        public function update(string $table, array $data, array $where, mixed $format = null, mixed $whereFormat = null): int {
            h_write('db_update', $table);
            $n = 0;
            foreach ($this->rows[$table] ?? [] as $id => $row) {
                if ((string)$row['id'] === (string)($where['id'] ?? '')) { $this->rows[$table][$id] = array_merge($row, $data); ++$n; }
            }
            return $n;
        }
        public function delete(string $table, array $where, mixed $format = null): int { h_write('db_delete', $table); return 0; }
        public function replace(string $table, array $data, mixed $format = null): int { h_write('db_replace', $table); return 1; }
        public function query(string $sql): int|bool {
            if (preg_match('/^\s*(SELECT|SHOW|DESCRIBE)\b/i', $sql) === 1) { $this->reads[] = $sql; return 0; }
            if (preg_match("/^\s*UPDATE\s+(\S+)\s+SET status = 'running', started_at = '([^']*)', updated_at = '[^']*'\s+WHERE id = (\d+) AND status = 'pending'/", $sql, $m) === 1) {
                h_write('db_update', $m[1]);
                if (($this->rows[$m[1]][(int)$m[3]]['status'] ?? '') !== 'pending') { return 0; }
                $this->rows[$m[1]][(int)$m[3]]['status'] = 'running';
                $this->rows[$m[1]][(int)$m[3]]['started_at'] = $m[2];
                return 1;
            }
            preg_match('/^\s*(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|ALTER\s+TABLE|TRUNCATE(?:\s+TABLE)?|CREATE\s+TABLE)\s+`?([A-Za-z0-9_]+)/i', $sql, $m);
            h_write('db_query', $m[1] ?? 'unparsed');
            return 0;
        }
        public function get_row(string $sql, mixed $output = OBJECT, int $y = 0): ?object {
            $this->reads[] = $sql;
            if (preg_match('/FROM (\S+) WHERE id = (\d+)/', $sql, $m) === 1 && isset($this->rows[$m[1]][(int)$m[2]])) {
                return (object)$this->rows[$m[1]][(int)$m[2]];
            }
            return null;
        }
        public function get_var(string $sql, int $x = 0, int $y = 0): ?string {
            $this->reads[] = $sql;
            // SHOW TABLES LIKE comes with the name escaped for LIKE (esc_like) and quoted (prepare).
            return str_contains(str_replace('\\', '', $sql), 'woocommerce_downloadable_product_permissions') ? $this->prefix . 'woocommerce_downloadable_product_permissions' : null;
        }
        public function get_results(string $sql, mixed $output = OBJECT): array {
            $this->reads[] = $sql;
            if (str_contains($sql, 'woocommerce_downloadable_product_permissions') && preg_match('/WHERE order_id = (\d+)/', $sql, $m) === 1) {
                return (int)$m[1] === 3001 ? [['permission_id' => '9', 'download_id' => 'd-1', 'product_id' => '1001', 'order_id' => '3001',
                    'downloads_remaining' => '', 'access_granted' => '2026-01-01 00:00:00', 'access_expires' => null, 'download_count' => '2']] : [];
            }
            return [];
        }
    }
    $GLOBALS['wpdb'] = new HWpdb();

    // ── WP-CLI ──
    final class CliStop extends RuntimeException {}
    final class WP_CLI {
        public static array $out = [];
        public static function add_command(string $name, mixed $callable): void {}
        public static function log(string $m): void { self::$out[] = 'log:' . $m; }
        public static function success(string $m): void { self::$out[] = 'success:' . $m; }
        public static function warning(string $m): void { self::$out[] = 'warning:' . $m; }
        public static function error(string $m): void { self::$out[] = 'error:' . $m; throw new CliStop($m); }
    }

    spl_autoload_register(static function (string $class) use ($root): void {
        $prefix = 'YangSheep\\YsCartWooImport\\';
        if (strncmp($prefix, $class, strlen($prefix)) !== 0) { return; }
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) { require_once $file; }
    });

    // ── the old site: 120 customers, 60 simple + 3 variable products (3 variations each), 110 orders, 30 coupons ──
    $site = ['users' => [], 'usermeta' => [], 'products' => [], 'orders' => [], 'coupons' => [], 'couponmeta' => []];
    for ($i = 1; $i <= 120; $i++) {
        $u = new WP_User();
        $u->ID = 100 + $i; $u->user_email = "Buyer{$i}@Example.invalid"; $u->user_login = "buyer{$i}"; $u->display_name = "Buyer {$i}";
        $u->user_registered = '2025-01-01 00:00:00'; $u->user_pass = '$wp$2y$10$fixturehash' . $i;
        $site['users'][] = $u;
        $site['usermeta'][$u->ID] = ['billing_first_name' => "名{$i}", 'billing_city' => '台北市', 'billing_phone' => '0900' . sprintf('%06d', $i), 'billing_email' => "buyer{$i}@example.invalid"];
    }
    for ($i = 1; $i <= 60; $i++) {
        $site['products'][1000 + $i] = new HProduct(['id' => 1000 + $i, 'type' => 'simple', 'status' => 'publish', 'name' => "茶 {$i}", 'slug' => "tea-{$i}",
            'sku' => "T-{$i}", 'regular_price' => (string)(100 + $i), 'sale_price' => '', 'price' => (string)(100 + $i), 'stock_quantity' => 10 + $i,
            'manage_stock' => true, 'image_id' => 7000 + $i, 'shipping_class' => 'cold']);
    }
    for ($v = 1; $v <= 3; $v++) {
        $parentId = 2000 + $v;
        $children = [];
        for ($c = 1; $c <= 3; $c++) {
            $childId = 2100 + $v * 10 + $c;
            $children[] = $childId;
            $child = new HProduct(['id' => $childId, 'type' => 'variation', 'status' => $childId === 2133 ? 'private' : 'publish', 'sku' => "V-{$v}-{$c}",
                'attributes' => ['size' => "S{$c}"], 'regular_price' => '200', 'price' => '200', 'stock_quantity' => 5]);
            $child->parent = $parentId;
            $site['products'][$childId] = $child;
        }
        $site['products'][$parentId] = new HProduct(['id' => $parentId, 'type' => 'variable', 'status' => 'publish', 'name' => "禮盒 {$v}",
            'slug' => "box-{$v}", 'children' => $children,
            'attributes' => [new HObj(['name' => 'Size', 'visible' => true, 'variation' => true, 'taxonomy' => false, 'options' => ['S1', 'S2', 'S3']])]]);
    }
    for ($i = 1; $i <= 110; $i++) {
        $item = new HItem(['product_id' => 1000 + ($i % 60) + 1, 'variation_id' => 0, 'name' => '茶', 'quantity' => 1 + $i % 3,
            'subtotal' => '150', 'total' => '150', 'total_tax' => '0',
            'meta_data' => [(object)['key' => '口味', 'value' => '原味']]]);
        $site['orders'][3000 + $i] = new HOrder(['id' => 3000 + $i, 'order_number' => (string)(3000 + $i), 'status' => $i % 7 === 0 ? 'cancelled' : 'completed',
            'currency' => 'TWD', 'customer_id' => 100 + ($i % 120) + 1, 'billing_email' => "buyer{$i}@example.invalid", 'subtotal' => '150',
            'shipping_total' => '60', 'discount_total' => '0', 'total' => '210', 'total_refunded' => 0, 'payment_method' => 'cod',
            'date_created' => new HDate(1767225600 + $i * 3600), 'date_paid' => new HDate(1767225600 + $i * 3600 + 60),
            'coupon_codes' => $i % 5 === 0 ? ['welcome'] : [], 'billing_first_name' => "名{$i}", 'billing_phone' => '0911000' . sprintf('%03d', $i),
            'items' => [10000 + $i => $item],
            'shipping_methods' => [new HObj(['method_id' => 'flat_rate', 'instance_id' => 3, 'name' => '宅配', 'total' => '60'])],
            'meta' => ['_billing_birthday' => '', 'utm_source' => $i % 2 === 0 ? 'line' : '']]);
    }
    for ($i = 1; $i <= 30; $i++) {
        $site['coupons'][5000 + $i] = ['code' => $i === 1 ? 'welcome' : "code{$i}", 'status' => $i === 30 ? 'draft' : 'publish',
            'discount_type' => 'fixed_cart', 'amount' => '50', 'date_expires' => $i === 29 ? new HDate(1700000000) : null,
            'usage_count' => $i === 1 ? 2 : 0, 'used_by' => $i === 1 ? ['101', 'guest@example.invalid'] : [], 'usage_limit_per_user' => 1];
        $site['couponmeta'][5000 + $i] = ['_some_plugin_flag' => ['yes']];
    }
    $GLOBALS['site'] = $site;

    // The fixture folder is this run's own: removed when the run ends.
    register_shutdown_function(static function () use ($tmp): void {
        if (!str_starts_with($tmp, rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/ys-cwci-pack-') || !is_dir($tmp)) { return; }
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($walk as $entry) { $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname()); }
        @rmdir($tmp);
    });

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label, string $detail = ''): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail'];
        echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . "\n";
    }
}

namespace YangSheep\YsCartWooImport\PackProof {
    use YangSheep\YsCartWooImport\Cli\YSCwciExportCommand;
    use YangSheep\YsCartWooImport\Database\JobRepository;
    use YangSheep\YsCartWooImport\Jobs\JobRunner;
    use YangSheep\YsCartWooImport\Rest\JobController;
    use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;

    $files = ['customers.jsonl', 'products.jsonl', 'orders.jsonl', 'product_variants.jsonl', 'subscriptions.jsonl', 'coupons.jsonl'];

    /** Runs `wp ys-wc-import export <entity>` and returns the job id, the package file and every file in the zip. */
    $export = static function (string $entity) use ($files): array {
        \WP_CLI::$out = [];
        try {
            (new YSCwciExportCommand(static function (): void {}))([$entity], []);
            $stop = '';
        } catch (\CliStop $e) {
            $stop = $e->getMessage();
        }
        $log = implode("\n", \WP_CLI::$out);
        preg_match('/log:Job: (\d+)/', $log, $job);
        preg_match('/log:Package file: (\S+)/', $log, $file);
        $contents = [];
        $zip = new \ZipArchive();
        if (isset($file[1]) && $zip->open($file[1]) === true) {
            foreach (array_merge($files, ['manifest.json']) as $name) {
                $contents[$name] = $zip->getFromName($name);
            }
            $zip->close();
        }
        return ['stop' => $stop, 'job' => (int)($job[1] ?? 0), 'file' => $file[1] ?? '', 'files' => $contents, 'log' => $log];
    };
    $entityFile = ['customers' => 'customers.jsonl', 'products' => 'products.jsonl', 'orders' => 'orders.jsonl', 'coupons' => 'coupons.jsonl'];

    $storage = YSCwciPrivateStorage::current();
    $privateRoot = $storage->root();
    \check($storage->placement() === YSCwciPrivateStorage::PLACEMENT_OUTSIDE && $privateRoot === $tmp . '/ys-cwci-private',
        'P2 the packages go to the private folder outside the site root (dirname(ABSPATH)/ys-cwci-private)', $storage->placement() . ' ' . $privateRoot);

    // ── clean runs ──
    $clean = [];
    foreach ($entityFile as $entity => $file) {
        $clean[$entity] = $export($entity);
        $manifest = json_decode((string)($clean[$entity]['files']['manifest.json'] ?? ''), true) ?: [];
        $lines = substr_count((string)($clean[$entity]['files'][$file] ?? ''), "\n");
        \check($clean[$entity]['stop'] === '' && $clean[$entity]['file'] !== '' && str_starts_with($clean[$entity]['file'], $privateRoot . '/packages/'),
            "P0 {$entity}: the export finishes and the package is in the private folder", $clean[$entity]['stop'] . ' ' . $clean[$entity]['file']);
        \check(($manifest['source']['site_url_hash'] ?? '') === hash('sha256', 'https://old.example') && $lines === ['customers' => 120, 'products' => 63, 'orders' => 110, 'coupons' => 28][$entity],
            "P0 {$entity}: every row is in the package and the manifest has the source fingerprint", "lines={$lines}");
    }
    \check(substr_count((string)$clean['products']['files']['product_variants.jsonl'], "\n") === 9, 'P0 products: the variations go with their products');
    $variantLines = array_map(static fn (string $l): array => json_decode($l, true) ?: [], array_filter(explode("\n", (string)$clean['products']['files']['product_variants.jsonl'])));
    $variantStatus = array_column($variantLines, 'status', 'source_id');
    \check(count($variantStatus) === 9 && ($variantStatus['2133'] ?? '') === 'private' && array_count_values($variantStatus) === ['publish' => 8, 'private' => 1],
        'P0b products: each variation carries its status (a variation disabled on the old site is private)');
    \check(str_contains((string)$clean['orders']['files']['orders.jsonl'], '"source_permission_id":"9"'), 'P0 orders: download permissions are read from the WooCommerce table');

    // ── P1: what was written ──
    $jobs = $GLOBALS['wpdb']->prefix . 'ys_wc_migration_jobs';
    $errors = $GLOBALS['wpdb']->prefix . 'ys_wc_migration_errors';
    $unexpected = array_values(array_unique(array_filter($GLOBALS['h']['writes'],
        static fn (string $w): bool => !in_array($w, ["db_insert:{$jobs}", "db_update:{$jobs}", "db_insert:{$errors}"], true))));
    \check($unexpected === [], 'P1 the only tables written are the plugin\'s job and report tables', implode(', ', $unexpected));
    $optionKeys = array_values(array_unique(array_map(static fn (string $w): string => (string)preg_replace('/^[a-z]+:/', '', $w), $GLOBALS['h']['option_writes'])));
    $foreign = array_values(array_filter($optionKeys, static fn (string $k): bool => preg_match('/^ys_cwci_job_lock_\d+\z/', $k) !== 1));
    \check($optionKeys !== [] && $foreign === [], 'P1 the only options written are the plugin\'s own job locks (ys_cwci_job_lock_<job>)', implode(', ', $foreign));
    $locksLeft = array_values(array_filter(array_keys($GLOBALS['h']['options']), static fn (string $k): bool => str_starts_with($k, 'ys_cwci_job_lock_')));
    \check($locksLeft === [], 'P1 every job lock is released when its export finishes', implode(', ', $locksLeft));
    \check($GLOBALS['h']['object_writes'] === [], 'P1 no setter, save or delete is called on a WooCommerce or WordPress object', implode(', ', array_unique($GLOBALS['h']['object_writes'])));
    \check($GLOBALS['h']['actions'] === [], 'P1 no hook is fired (no WooCommerce action runs)', implode(', ', array_unique($GLOBALS['h']['actions'])));
    \check($GLOBALS['h']['http'] === [], 'P1 no outgoing request');
    \check($GLOBALS['h']['runtime_flushes'] > 0, 'P1 between batches only the in-memory object cache is emptied (the shared cache is never flushed)');
    $reportRows = $GLOBALS['wpdb']->rows[$errors] ?? [];
    \check(array_values(array_unique(array_column($reportRows, 'entity'))) === ['field_summary', 'coupon'], 'P1 the report rows are the customer counts by role and the coupons left out (expired and draft)',
        json_encode(array_column($reportRows, 'message')) ?: '');
    $roleRows = array_values(array_filter(array_column(array_filter($reportRows, static fn (array $r): bool => $r['entity'] === 'field_summary'), 'message'),
        static fn (string $m): bool => str_starts_with($m, '會員角色 ')));
    \check($roleRows === ['會員角色 customer：匯出 120 位；略過 0 位。'], 'P1 the customer export counts its accounts by role', json_encode($roleRows, JSON_UNESCAPED_UNICODE) ?: '');

    // ── P2: nothing outside the private folder ──
    $outside = [];
    $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS));
    foreach ($walk as $entry) {
        $path = str_replace('\\', '/', (string)$entry->getPathname());
        if ($entry->isFile() && !str_starts_with($path, $privateRoot . '/')) { $outside[] = $path; }
    }
    \check($outside === [], 'P2 no file is written outside the private folder (none in the site root or uploads)', implode(', ', $outside));
    $packages = glob($privateRoot . '/packages/*.zip') ?: [];
    \check(count($packages) === 4 && (glob($privateRoot . '/packages/*', GLOB_ONLYDIR) ?: []) === [], 'P2 a finished export leaves only its zip (the working folder is removed)');

    // ── P3: a run that dies in the middle of a batch, then the same command again ──
    foreach ($entityFile as $entity => $file) {
        $GLOBALS['h']['writes'] = [];
        $deadJob = (int)JobController::newExportJob($entity, [], 0);
        $deadOptions = json_decode((string)(new JobRepository())->find($deadJob)->options_json, true);
        $deadDir = $privateRoot . '/packages/' . $deadOptions['package_id'];
        if (substr_count((string)$clean[$entity]['files'][$file], "\n") > 50) {
            // More than one batch: the first batch finishes, the process dies in the second one.
            (new JobRunner())->runNext($deadJob, false);
        } else {
            // One batch only: the process dies in the first one (the job was marked running, nothing finished).
            $GLOBALS['wpdb']->rows[$jobs][$deadJob]['status'] = 'running';
            mkdir($deadDir, 0700, true);
        }
        // The process dies while writing the next batch: half a line on disk, the job lock still held, the job left running.
        file_put_contents($deadDir . '/' . $file, '{"source_id":"half-written', FILE_APPEND);
        $GLOBALS['h']['options']['ys_cwci_job_lock_' . $deadJob] = (string)(time() + 600);
        \check(is_dir($deadDir) && ((new JobRepository())->find($deadJob)->status ?? '') === 'running', "P3 {$entity}: the dead run is set up (running, half a line on disk)");
        $deadBefore = (string)file_get_contents($deadDir . '/' . $file);

        $again = $export($entity);
        $same = $again['stop'] === '' && $again['job'] !== $deadJob;
        foreach ($files as $name) {
            $same = $same && $again['files'][$name] === $clean[$entity]['files'][$name];
        }
        $cleanManifest = json_decode((string)$clean[$entity]['files']['manifest.json'], true);
        $againManifest = json_decode((string)$again['files']['manifest.json'], true);
        \check($same && $againManifest['entities'] === $cleanManifest['entities'] && $againManifest['source'] === $cleanManifest['source'],
            "P3 {$entity}: the export run again after a run that died mid-batch gives the same files as a run that never stopped", $again['stop']);
        \check(!str_contains(implode('', array_map('strval', $again['files'])), 'half-written') && (string)file_get_contents($deadDir . '/' . $file) === $deadBefore
            && ((new JobRepository())->find($deadJob)->status ?? '') === 'running',
            "P3 {$entity}: the dead run's half-written package is left alone and never mixed in");
        $schedule = array_values(array_filter($GLOBALS['h']['writes'], static fn (string $w): bool => preg_match('/schedul|as_/', $w) === 1));
        \check($schedule === [], "P3 {$entity}: no batch is queued on the site schedule (nothing would carry on in the background)", implode(', ', $schedule));
        unset($GLOBALS['h']['options']['ys_cwci_job_lock_' . $deadJob]);
    }

    echo "Export pack proof: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
