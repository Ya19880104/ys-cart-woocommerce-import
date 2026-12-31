<?php
/**
 * 美安推薦資料跟著搬（舊站的舊美安外掛 → 新站的 YS CART 美安外掛，經 ys_meian_import_v1）：
 *   E 匯出：訂單帶 shopcom_args、_RID、_Click_ID、shopcom_order_total、shopcom_commission_amount 與當初回報的訂單編號、日期；
 *     續約單不帶 shopcom_order_total（那是第一張單的金額）；商品帶 is_shopcom；設定只帶 ys_meian_import_v1 收的那幾個，
 *     名稱含 token 的一律不匯出；舊外掛的資料夾名稱跟著帶。
 *   C 匯入：商品、訂單匯完後讀同一個套件，來源 ID 換成新站 ID 交給 ys_meian_import_v1（每 200 筆一批，設定只跟第一批）；
 *     美安外掛沒啟用時報告寫「這份匯出包有美安資料 N 筆，啟用美安外掛後再匯一次就會補上」，不擋匯入；
 *     重跑送一樣的內容（美安外掛回「已經有」、不覆蓋）；出錯只寫一列報告；報告只寫筆數，不寫 RID、Click_ID。
 *   L 續約接得上：訂閱首單交給美安外掛的新站訂單 ID，就是匯入的訂閱記成原始訂單（initial_order_id）的那一張。
 * 真的 zip 套件、假 wpdb（對應表、報告列）；不連 WordPress、不連資料庫。
 *   php -n -d extension=zip tests/unit/meian-carry.php [把交給美安外掛的訂單資料寫成 JSON 的路徑]
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['cwci_options'] = [];
    $GLOBALS['cwci_filters'] = [];
    function current_time(string $type): string { return '2026-12-23 10:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags | JSON_UNESCAPED_UNICODE); }
    function get_option(string $name, mixed $default = false): mixed {
        return array_key_exists($name, $GLOBALS['cwci_options']) ? $GLOBALS['cwci_options'][$name] : $default;
    }
    function has_filter(string $hook): bool { return isset($GLOBALS['cwci_filters'][$hook]); }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
        $callback = $GLOBALS['cwci_filters'][$hook] ?? null;
        return $callback === null ? $value : $callback($value, ...$args);
    }
    function sanitize_text_field(string $text): string { return trim($text); }

    /** 對應表（來源 → 新站 ID）與報告列。 */
    final class MeianCarryDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        /** @var array<string, int> fingerprint|entity|source_id => target id */
        public array $maps = [];
        /** @var list<array{0:string,1:array<string,mixed>}> */
        public array $inserts = [];
        public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }
        public function prepare(string $sql, mixed ...$args): array { return ['sql' => $sql, 'args' => $args]; }
        public function get_var(mixed $query): ?string { return null; }
        public function get_results(mixed $query, mixed $output = null): array { return []; }
        public function get_row(mixed $query, mixed $output = null): ?object {
            if (!is_array($query) || !str_contains((string)$query['sql'], 'ys_wc_migration_maps') || !str_contains((string)$query['sql'], 'source_id = %s')) {
                return null;
            }
            [$fingerprint, $entity, $sourceId] = $query['args'];
            $target = $this->maps[$fingerprint . '|' . $entity . '|' . $sourceId] ?? null;
            return $target === null ? null : (object)['id' => '1', 'target_id' => (string)$target, 'target_type' => 'ys_' . $entity, 'extra_json' => '[]'];
        }
        public ?Throwable $insertThrows = null;
        public function insert(string $table, array $data): int|false {
            if ($this->insertThrows !== null) { throw $this->insertThrows; }
            $this->inserts[] = [$table, $data];
            return 1;
        }
        /** 報告列（entity＝field_summary）的句子。 */
        public function sentences(): array {
            return array_values(array_map(static fn (array $row): string => (string)$row[1]['message'],
                array_filter($this->inserts, static fn (array $row): bool => str_ends_with($row[0], 'ys_wc_migration_errors') && $row[1]['entity'] === 'field_summary')));
        }
    }

    /** 建立時間（WC_DateTime 的樣子）。 */
    final class MeianDate {
        public function __construct(private int $timestamp, private string $local) {}
        public function getTimestamp(): int { return $this->timestamp; }
        public function date_i18n(string $format): string { return $this->local; }
    }

    /** 舊站的 Woo 訂單：meta、訂單編號、建立時間；其他取值回 '1'。 */
    final class MeianOrder {
        public function __construct(private array $meta, private string $number, private ?MeianDate $created) {}
        public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
        public function get_order_number(): string { return $this->number; }
        public function get_date_created(): ?MeianDate { return $this->created; }
        public function get_items(): array { return []; }
        public function get_shipping_methods(): array { return []; }
        public function get_refunds(): array { return []; }
        public function get_coupon_codes(): array { return []; }
        public function __call(string $name, array $args): mixed { return str_contains($name, '_date_') ? null : '1'; }
    }

    final class MeianProduct {
        public function __construct(private array $meta) {}
        public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
    }

    // 新站美安外掛的三個能力（YSCwciMeianCarry::RECEIVER_*）：打開 meian_new 之後才載得到，之前算「太舊」。
    // 另外幾個假的舊版類別給 capable() 一個一個缺。
    $GLOBALS['meian_new'] = false;
    final class NewMeianImporter { public const ORDER_DONE = ['inserted', 'updated', 'exists', 'kept']; }
    final class NewMeianDispatcher { public static function importAwaitingSwitch(array $attribution, array $settings, bool $ownCreateReported): bool { return false; } }
    final class NewMeianPanel { public const ADJUST_UNKNOWN_NOTE_HELD = '%s'; }
    spl_autoload_register(static function (string $class): void {
        $source = [
            'YangSheep\\Meian\\Import\\YSMeianImporter' => NewMeianImporter::class,
            'YangSheep\\Meian\\Sync\\YSMeianDispatcher' => NewMeianDispatcher::class,
            'YangSheep\\Meian\\Admin\\YSMeianOrderPanel' => NewMeianPanel::class,
        ][$class] ?? null;
        if ($source !== null && $GLOBALS['meian_new'] === true) {
            class_alias($source, $class);
        }
    });
    final class OldImporterNoDone {}
    final class OldImporterTwoAnswers { public const ORDER_DONE = ['inserted', 'exists']; }
    final class OldDispatcher { public static function other(): void {} }
    final class OldPanel { public const UNKNOWN_NOTE_HELD = '%s'; }
}

namespace YangSheep\Ecommerce\Services\Projection {
    final class YSCatalogMutationUncertain extends \RuntimeException {}
}

namespace {
    use YangSheep\YsCartWooImport\Database\MapRepository;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionImporter;
    use YangSheep\YsCartWooImport\Woo\OrderExporter;
    use YangSheep\YsCartWooImport\Woo\YSCwciMeianSource;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMeianCarry;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/YSCwciFieldReport.php', 'Packages/ManifestValidator.php', 'Packages/PackageReader.php',
        'Woo/YSCwciSourceFields.php', 'Woo/DownloadPermissionExporter.php', 'Tokens/YSCwciTokenPicker.php', 'YsCart/YSCwciPlainName.php', 'Woo/OrderExporter.php',
        'Woo/YSCwciMeianSource.php', 'YsCart/YSCwciMeianCarry.php', 'YsCart/YSCwciDeliveryTime.php', 'Subscriptions/YSCwciSubscriptionNote.php', 'Subscriptions/YSCwciSubscriptionImporter.php', 'YsCart/OrderMapper.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $ready = class_exists(YSCwciMeianSource::class) && class_exists(YSCwciMeianCarry::class);
    if (!$ready) {
        check(false, 'the export source (YSCwciMeianSource) and the import carry (YSCwciMeianCarry) exist');
    }
    $db = new MeianCarryDb();
    $GLOBALS['wpdb'] = $db;

    // 測試值（不是真的推薦資料）。
    $rid = 'R-TEST-0001';
    $click = 'C-TEST-0001';
    $paidArgs = ['transfer' => 'yes', 'cancelled' => 'no'];
    $firstMeta = ['shopcom_args' => $paidArgs, '_RID' => $rid, '_Click_ID' => $click, 'shopcom_order_total' => '1000', 'shopcom_commission_amount' => '100'];
    $first = new MeianOrder($firstMeta, '5501', new MeianDate(1761930000, '2026-11-01'));
    // WooCommerce Subscriptions 把第一張單的 meta 複製到續約單（含 shopcom_order_total）。
    $renewal = new MeianOrder($firstMeta + ['_subscription_renewal' => '777'], '5502', new MeianDate(1764522000, '2026-12-01'));
    $plain = new MeianOrder([], '5504', new MeianDate(1761930000, '2026-11-01'));
    $renewalMeta = $firstMeta;
    unset($renewalMeta['shopcom_order_total']);
    $expectedSettings = ['gc_shopcom_merchant' => '4321', 'gc_shopcom_advertiser' => '8765', 'gc_shopcom_commission' => '10', 'gc_shopcom_ocsp' => 'no', 'gc_shopcom_debug' => 'no',
        'legacy_plugin_dir' => 'gc_shopcom_system'];

    // ── E. 匯出 ──
    if ($ready) {
        $record = (new OrderExporter())->serializeOrder($first);
        check(($record['meian'] ?? null) === ['meta' => $firstMeta, 'renewal' => false, 'reported_order_number' => '5501', 'reported_order_date' => '2026-11-01'],
            'E1 an order from a Meian link carries the five meta, the order number and the order date as reported (old site time zone)');
        $record = (new OrderExporter())->serializeOrder($renewal);
        check(($record['meian'] ?? null) === ['meta' => $renewalMeta, 'renewal' => true, 'reported_order_number' => '5502', 'reported_order_date' => '2026-12-01'],
            'E2 a renewal order carries the same referral but never shopcom_order_total (that is the first order amount)');
        check(array_key_exists('meian', (new OrderExporter())->serializeOrder($plain)) && (new OrderExporter())->serializeOrder($plain)['meian'] === null,
            'E3 an order without Meian meta carries meian = null');
        $leak = 'Network' . 'Token=' . 'FAKE' . str_repeat('0', 20);
        $record = (new OrderExporter())->serializeOrder(new MeianOrder(['shopcom_args' => ['transfer' => 'no', 'cancelled' => 'no', 'errorMessage' => 'failed for https://x.invalid/?' . $leak . '&a=1', 'extra' => ['x'],
            'NetworkToken' => 'FAKE_TOKEN_0000', 'note' => 'text'],
            '_RID' => ['not text'], '_Click_ID' => $click, 'shopcom_order_total' => '', 'gc_token' => 'x'], '5505', null));
        $meta = $record['meian']['meta'] ?? [];
        check(($meta['shopcom_args'] ?? null) === ['transfer' => 'no', 'cancelled' => 'no', 'errorMessage' => YSCwciMeianSource::TOKEN_MASKED]
            && !str_contains((string)json_encode($record), 'FAKE'),
            'E4 shopcom_args keeps transfer, cancelled and the error text only (extra text keys dropped); an error text with a token in it is replaced as a whole');
        $masked = array_map([YSCwciMeianSource::class, 'maskToken'], ['a=1&networktoken%3DFAKE', '{"NetworkToken":"FAKE"}', 'token: FAKE', 'TOKEN FAKE', 'timeout after 30 s']);
        check($masked === [YSCwciMeianSource::TOKEN_MASKED, YSCwciMeianSource::TOKEN_MASKED, YSCwciMeianSource::TOKEN_MASKED, YSCwciMeianSource::TOKEN_MASKED, 'timeout after 30 s']
            && stripos(YSCwciMeianSource::TOKEN_MASKED, 'token') === false,
            'E4b any error text holding "token" (URL-encoded, JSON, colon, upper case) is replaced as a whole; other error text is kept');
        check(!array_key_exists('_RID', $meta) && !array_key_exists('shopcom_order_total', $meta) && !array_key_exists('gc_token', $meta) && ($meta['_Click_ID'] ?? '') === $click
            && ($record['meian']['reported_order_date'] ?? null) === '',
            'E5 values that are not text or are empty are left out; other meta are never read; no created date gives an empty date');
        check(YSCwciMeianSource::product(new MeianProduct(['is_shopcom' => '1'])) === ['is_shopcom' => '1'] && YSCwciMeianSource::product(new MeianProduct(['is_shopcom' => '0'])) === ['is_shopcom' => '0']
            && YSCwciMeianSource::product(new MeianProduct([])) === null && YSCwciMeianSource::product(new stdClass()) === null,
            'E6 a product carries is_shopcom 1 or 0; a product without it (or without get_meta) carries null');
        $GLOBALS['cwci_options'] = ['gc_shopcom_merchant' => '4321', 'gc_shopcom_advertiser' => '8765', 'gc_shopcom_commission' => '10', 'gc_shopcom_ocsp' => 'no', 'gc_shopcom_debug' => 'no',
            'gc_shopcom_network_token' => 'FAKE_TOKEN_0000', 'gc_shopcom_token' => 'FAKE_TOKEN_0000', 'active_plugins' => ['woocommerce/woocommerce.php', 'gc_shopcom_system/gc_shopcom.php']];
        $settings = YSCwciMeianSource::siteSettings();
        check($settings === $expectedSettings, 'E7 settings: only the five the receiver takes, plus the old plugin folder name');
        check(!str_contains((string)json_encode($settings), 'FAKE_TOKEN') && array_filter(array_keys(YSCwciMeianSource::SETTING_OPTIONS), 'is_string') === []
            && array_filter(YSCwciMeianSource::SETTING_OPTIONS, static fn (string $name): bool => stripos($name, 'token') !== false) === [],
            'E8 no option whose name holds "token" is ever exported');
        $GLOBALS['cwci_options'] = ['gc_shopcom_ocsp' => 'no', 'active_plugins' => ['evil/../gc_shopcom.php']];
        check(YSCwciMeianSource::siteSettings() === ['gc_shopcom_ocsp' => 'no'], 'E9 a folder name that is not plain is not exported');
        $GLOBALS['cwci_options'] = [];
        check(YSCwciMeianSource::siteSettings() === null, 'E10 a site without the old plugin settings exports no settings');
    }
    $runner = (string)file_get_contents($root . '/src/Jobs/JobRunner.php');
    $products = (string)file_get_contents($root . '/src/Woo/ProductExporter.php');
    check(str_contains($products, "'meian' => YSCwciMeianSource::product(\$product)"), 'E11 product export records carry the meian key');
    check(preg_match("/'meian' => \\['settings' => \\\$meianSettings\\]/", $runner) === 1 && str_contains($runner, "in_array(\$job->entity, ['products', 'orders'], true) ? YSCwciMeianSource::siteSettings() : null"),
        'E12 the manifest of a product or order export carries the settings');

    // ── C. 匯入 ──
    $tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/ys-cwci-meian-' . bin2hex(random_bytes(6));
    mkdir($tmp, 0777, true);
    $package = static function (string $name, array $files, ?array $settings) use ($tmp): string {
        $manifest = ['schema_version' => '1.0', 'source' => ['site_url_hash' => str_repeat('a', 64)], 'created_at' => '2026-12-23T00:00:00+00:00',
            'entities' => ['customers' => 0, 'products' => 0, 'orders' => 0], 'files' => ['customers' => 'customers.jsonl', 'products' => 'products.jsonl', 'orders' => 'orders.jsonl']];
        if ($settings !== null) {
            $manifest['meian'] = ['settings' => $settings];
        }
        $path = $tmp . '/' . $name . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('manifest.json', (string)json_encode($manifest));
        foreach (['customers.jsonl' => [], 'products.jsonl' => [], 'orders.jsonl' => []] as $file => $none) {
            $lines = array_map(static fn (array $record): string => (string)json_encode($record, JSON_UNESCAPED_UNICODE), $files[$file] ?? []);
            $zip->addFromString($file, implode("\n", $lines) . ($lines === [] ? '' : "\n"));
        }
        $zip->close();
        return $path;
    };
    $fp = str_repeat('f', 64);
    $job = static fn (string $entity, string $path, int $id = 31): object => (object)['id' => $id, 'type' => 'import', 'entity' => $entity,
        'options_json' => (string)json_encode(['file_path' => $path, 'source_fingerprint' => $fp])];
    $orderLine = static fn (string $sourceId, ?array $meian): array => ['source_id' => $sourceId, 'number' => $sourceId, 'status' => 'completed', 'meian' => $meian];
    $exported = static fn (MeianOrder $order): ?array => (new OrderExporter())->serializeOrder($order)['meian'] ?? null;
    $settingsIn = $expectedSettings + ['gc_shopcom_network_token' => 'FAKE_TOKEN_0000'];
    $ordersPath = $ready ? $package('orders', ['orders.jsonl' => [
        $orderLine('5501', $exported($first)),
        $orderLine('5502', $exported($renewal)),
        $orderLine('5503', $exported(new MeianOrder($firstMeta, '5503', new MeianDate(1761930000, '2026-11-02')))),
        $orderLine('5504', $exported($plain)),
    ]], $settingsIn) : '';
    $db->maps = ["{$fp}|order|5501" => 9001, "{$fp}|order|5502" => 9002, "{$fp}|order|5504" => 9004, "{$fp}|product|31" => 301, "{$fp}|product|32" => 302, "{$fp}|variant|3101" => 4001];
    $expectedOrders = [
        ['order_id' => 9001, 'meta' => $firstMeta, 'reported_order_number' => '5501', 'reported_order_date' => '2026-11-01'],
        ['order_id' => 9002, 'meta' => $renewalMeta, 'reported_order_number' => '5502', 'reported_order_date' => '2026-12-01'],
    ];
    /**
     * 美安外掛（接收端的樣子）：記下收到的資料，訂單第一次 inserted、之後 exists；
     * $answers 指定的單照指定的回（updated＝照這次資料往前走、kept＝新站已處理過不動）。
     */
    $received = [];
    $seen = [];
    $answers = [];
    $GLOBALS['cwci_filters']['ys_meian_import_v1'] = static function (mixed $result, mixed $bundle = null) use (&$received, &$seen, &$answers): array {
        $received[] = $bundle;
        $orders = [];
        foreach ((array)($bundle['orders'] ?? []) as $entry) {
            $id = (int)$entry['order_id'];
            $orders[$id] = ['outcome' => $answers[$id] ?? (isset($seen[$id]) ? 'exists' : 'inserted'), 'errors' => []];
            $seen[$id] = true;
        }
        $products = isset($bundle['products']) ? ['outcome' => 'saved', 'flagged' => count(array_filter($bundle['products'], static fn (string $v): bool => $v === '1')),
            'unflagged' => count(array_filter($bundle['products'], static fn (string $v): bool => $v === '0')), 'errors' => []] : null;
        $settings = isset($bundle['settings']) ? ['outcome' => 'saved', 'applied' => ['offer_id', 'advertiser_id', 'commission_rate', 'only_flagged', 'debug_log'], 'skipped' => []] : null;
        return ['outcome' => 'done', 'settings' => $settings, 'products' => $products, 'orders' => $orders, 'rejected' => [], 'legacy_feed' => null];
    };

    // ── V. 新站的美安外掛太舊（版本號分不出來，看三個能力）：不交美安資料，報告寫一句，匯入照常 ──
    if ($ready) {
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        check($received === [] && $db->sentences() === ['新站的美安外掛版本太舊，這次沒有交美安資料（這份匯出包有美安資料 3 筆）；商品、訂單照常匯入。請把美安外掛更新到最新版之後再匯一次。'],
            'V1 the Meian plugin is active but older than the version that moves imported rows forward: nothing handed over, one sentence');
        $db->inserts = [];
        $savedPre = [];
        check(YSCwciMeianCarry::beforeOrders($job('orders', $ordersPath), static function (array $state) use (&$savedPre): void { $savedPre[] = $state; }) === false
            && $received === [] && $db->inserts === [] && $savedPre === [],
            'V2 the first hand-over is not marked done while the plugin is too old (no order may be changed yet), and nothing is handed over');
        $stop = YSCwciMeianCarry::ordersStop($job('orders', $ordersPath));
        check($stop === '美安外掛的版本太舊，請先更新美安外掛，再匯入訂單。這個工作和套件都留著。請在 24 小時內更新美安外掛，再按「執行下一批」。'
            && $db->sentences() === [$stop] && $received === [],
            'V5 an order import does not start: the screen and the report say to update the Meian plugin first, within 24 hours');
        $notedJob = $job('orders', $ordersPath);
        $notedJob->options_json = (string)json_encode(json_decode((string)$notedJob->options_json, true) + [YSCwciMeianCarry::STOP_NOTED => true]);
        $db->inserts = [];
        check(YSCwciMeianCarry::ordersStop($notedJob) === $stop && $db->inserts === [], 'V5b stopped again for the same reason: the screen still says why, the report does not get the line twice');
        $db->inserts = [];
        $doneJob = $job('orders', $ordersPath);
        $doneJob->options_json = (string)json_encode(json_decode((string)$doneJob->options_json, true) + [YSCwciMeianCarry::STATE_PRE => ['finished' => true]]);
        check(YSCwciMeianCarry::ordersStop($job('products', $ordersPath)) === null &&YSCwciMeianCarry::ordersStop($doneJob) === null && $db->inserts === [],
            'V6 a product import is not stopped (it cannot send twice), nor an order import whose first hand-over is already done');
        $capable = new ReflectionMethod(YSCwciMeianCarry::class, 'capable');
        $new = [NewMeianImporter::class, NewMeianDispatcher::class, NewMeianPanel::class];
        check($capable->invoke(null, ...$new) === true
            && $capable->invoke(null, OldImporterNoDone::class, $new[1], $new[2]) === false
            && $capable->invoke(null, OldImporterTwoAnswers::class, $new[1], $new[2]) === false
            && $capable->invoke(null, $new[0], OldDispatcher::class, $new[2]) === false
            && $capable->invoke(null, $new[0], $new[1], OldPanel::class) === false
            && $capable->invoke(null, 'No\\Such\\Importer', $new[1], $new[2]) === false,
            'V3 all three capabilities are needed: rows moved forward (ORDER_DONE has updated), held sends for imported orders, the held note for an unknown cancel');
        check([YSCwciMeianCarry::RECEIVER_IMPORTER, YSCwciMeianCarry::RECEIVER_DISPATCHER, YSCwciMeianCarry::RECEIVER_PANEL]
            === ['YangSheep\\Meian\\Import\\YSMeianImporter', 'YangSheep\\Meian\\Sync\\YSMeianDispatcher', 'YangSheep\\Meian\\Admin\\YSMeianOrderPanel'],
            'V4 the receiver classes checked are the Meian plugin\'s own');
        $db->inserts = [];
    }
    $GLOBALS['meian_new'] = true;

    if ($ready) {
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        check(count($received) === 1 && ($received[0]['orders'] ?? null) === $expectedOrders,
            'C1 orders handed over with the new site order ids; the renewal without the first order amount; the order that was not imported and the plain order left out');
        check(($received[0]['settings'] ?? null) === $expectedSettings, 'C2 settings handed over with the orders; a token-named key in the package is dropped');
        $sentences = $db->sentences();
        check(in_array('美安訂單：這份匯出包有 3 張訂單帶美安資料（其中續約單 1 張，續約單不帶第一張單的金額）。新增 2 張；沒帶 1 張：沒有匯入到新站 1 張。', $sentences, true),
            'C3 the report says how many were carried, how many were not and why');
        check(in_array('美安設定：帶入舊外掛的商家代號、廣告商代號、抽佣比例、「只回報美安商品」、「記錄每一次送出」。NetworkToken 不會帶入，請到新站的美安設定頁自己貼上。', $sentences, true),
            'C4 the report lists the settings carried and says the key is not');
        $all = (string)json_encode($db->inserts, JSON_UNESCAPED_UNICODE);
        check(!str_contains($all, $rid) && !str_contains($all, $click) && !str_contains($all, 'FAKE_TOKEN'), 'C5 the report never holds a RID, a Click_ID or a key');
        if (isset($argv[1]) && is_string($argv[1]) && $argv[1] !== '') {
            file_put_contents($argv[1], (string)json_encode($received[0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            echo "NOTE bundle written for the receiver test: {$argv[1]}\n";
        }

        // 重跑：送一樣的內容，美安外掛回「已經有」
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        check(count($received) === 2 && $received[1] === $received[0], 'C6 a rerun hands over the same data (nothing doubled on this side)');
        check(in_array('美安訂單：這份匯出包有 3 張訂單帶美安資料（其中續約單 1 張，續約單不帶第一張單的金額）。新增 0 張、原本就有 2 張；沒帶 1 張：沒有匯入到新站 1 張。', $db->sentences(), true),
            'C7 a rerun reports the orders the new site already had');

        // 再匯一次，兩次之間舊站有新進度：美安外掛回 updated（照這次資料往前走）與 kept（新站已處理過，不動），都算帶到
        $answers = [9001 => 'updated', 9002 => 'kept'];
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        check(in_array('美安訂單：這份匯出包有 3 張訂單帶美安資料（其中續約單 1 張，續約單不帶第一張單的金額）。新增 0 張、更新 1 張、沒動 1 張（新站已處理過）；沒帶 1 張：沒有匯入到新站 1 張。', $db->sentences(), true),
            'C7b updated and kept are counted as carried, each with its own number, never as "no answer"');
        $answers = [9001 => 'updated', 9002 => 'exists'];
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        check(in_array('美安訂單：這份匯出包有 3 張訂單帶美安資料（其中續約單 1 張，續約單不帶第一張單的金額）。新增 0 張、更新 1 張、原本就有 1 張；沒帶 1 張：沒有匯入到新站 1 張。', $db->sentences(), true),
            'C7c updated and already there side by side');
        $answers = [9001 => 'something_new', 9002 => 'exists'];
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        check(in_array('美安訂單：這份匯出包有 3 張訂單帶美安資料（其中續約單 1 張，續約單不帶第一張單的金額）。新增 0 張、原本就有 1 張；沒帶 2 張：沒有匯入到新站 1 張、美安外掛沒有回覆這一筆 1 張。', $db->sentences(), true),
            'C7d an outcome this side does not know is still counted as no answer');
        $answers = [];

        // 美安外掛沒啟用
        $filter = $GLOBALS['cwci_filters']['ys_meian_import_v1'];
        unset($GLOBALS['cwci_filters']['ys_meian_import_v1']);
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        check($db->sentences() === ['這份匯出包有美安資料 3 筆，啟用美安外掛後再匯一次就會補上。'], 'C8 receiver not active → one sentence with the count, import not blocked');
        $db->inserts = [];
        $savedPre = [];
        check(YSCwciMeianCarry::ordersStop($job('orders', $ordersPath)) === null
            && YSCwciMeianCarry::beforeOrders($job('orders', $ordersPath), static function (array $state) use (&$savedPre): void { $savedPre[] = $state; }) === true
            && $savedPre === [['finished' => true, 'next' => 0, 'changed' => []]] && $db->inserts === [],
            'C8b receiver not active: the order import starts as before, the first hand-over is skipped quietly and marked done');
        $GLOBALS['cwci_filters']['ys_meian_import_v1'] = static fn (mixed $result, mixed $bundle = null): mixed => $result;
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        check($db->sentences() === ['這份匯出包有美安資料 3 筆，啟用美安外掛後再匯一次就會補上。'], 'C9 filter there but nobody answers (null) → same sentence');

        // 出錯不擋匯入
        $GLOBALS['cwci_filters']['ys_meian_import_v1'] = static function (): never {
            throw new RuntimeException('receiver exploded');
        };
        $db->inserts = [];
        $thrown = null;
        try {
            YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $errorSentence = '美安資料沒有帶入：處理時出錯，這次匯入的商品、訂單照常完成。再匯入一次就會重新帶入。';
        check($thrown === null && $db->sentences() === [$errorSentence], 'C10 an error never stops the import; one sentence in the report');
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $tmp . '/missing.zip'));
        check($db->sentences() === [$errorSentence], 'C11 a package that cannot be read → the same sentence, no exception');
        $db->inserts = [];
        $savedPre = [];
        $partJob = $job('orders', $tmp . '/missing.zip');
        $partJob->options_json = (string)json_encode(json_decode((string)$partJob->options_json, true)
            + [YSCwciMeianCarry::STATE_PRE => ['finished' => false, 'next' => 200, 'sent' => 200, 'changed' => ['9013' => 'updated', '9014' => 'inserted']]]);
        check(YSCwciMeianCarry::beforeOrders($partJob, static function (array $state) use (&$savedPre): void { $savedPre[] = $state; }) === true
            && $savedPre === [['finished' => true, 'next' => 200, 'changed' => ['9013' => 'updated', '9014' => 'inserted']]]
            && str_starts_with($db->sentences()[0] ?? '', '美安訂單（開工前）：先交美安資料時出錯'),
            'C11b an error in the first hand-over after part of it was done keeps what it had already changed (the report counts them as updated)');

        // 接收端說設定沒存進去、舊網址的商品 XML 沒放好：報告照實說
        $GLOBALS['cwci_filters']['ys_meian_import_v1'] = static function (mixed $result, mixed $bundle = null) use ($filter): array {
            $answer = $filter($result, $bundle);
            if (isset($bundle['settings'])) {
                $answer['settings'] = ['outcome' => 'error', 'applied' => ['offer_id', 'advertiser_id'], 'skipped' => []];
                $answer['legacy_feed'] = ['outcome' => 'enabled', 'dir' => 'gc_shopcom_system', 'feed' => 'error'];
            }
            return $answer;
        };
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        $sentences = $db->sentences();
        check(in_array('美安設定沒有存進去，請再匯入一次。NetworkToken 不會帶入，請到新站的美安設定頁自己貼上。', $sentences, true)
            && array_filter($sentences, static fn (string $s): bool => str_contains($s, '帶入舊外掛的')) === [],
            'C11b settings the receiver could not save are reported as not saved, never as carried');
        check(in_array('美安舊網址的商品 XML 沒有放好：請到新站的美安設定頁確認「舊外掛資料夾名稱」，再按「立即產生商品 XML」。', $sentences, true),
            'C11c the product XML for the old address that the receiver could not write is reported');
        $GLOBALS['cwci_filters']['ys_meian_import_v1'] = static function (mixed $result, mixed $bundle = null) use ($filter): array {
            $answer = $filter($result, $bundle);
            $answer['legacy_feed'] = ['outcome' => 'error', 'dir' => '', 'feed' => 'skipped'];
            return $answer;
        };
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        $sentences = $db->sentences();
        check(in_array('美安舊網址的商品 XML 沒有放好：請到新站的美安設定頁確認「舊外掛資料夾名稱」，再按「立即產生商品 XML」。', $sentences, true)
            && in_array('美安設定：帶入舊外掛的商家代號、廣告商代號、抽佣比例、「只回報美安商品」、「記錄每一次送出」。NetworkToken 不會帶入，請到新站的美安設定頁自己貼上。', $sentences, true),
            'C11d the old address could not be switched on: reported, the saved settings still reported as carried');

        // 核心說連線結果未證實：往上丟，不再寫報告
        $GLOBALS['cwci_filters']['ys_meian_import_v1'] = static function (): never {
            throw new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('unproven');
        };
        $db->inserts = [];
        $thrown = null;
        try {
            YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        } catch (Throwable $e) {
            $thrown = $e;
        }
        check($thrown instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain && $db->inserts === [],
            'C11e an unproven connection is not swallowed and nothing more is written through it');
        $thrown = null;
        try {
            YSCwciMeianCarry::beforeOrders($job('orders', $ordersPath), static function (array $state): void {});
        } catch (Throwable $e) {
            $thrown = $e;
        }
        check($thrown instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain && $db->inserts === [],
            'C11f the same before any order is changed');
        $GLOBALS['cwci_filters']['ys_meian_import_v1'] = $filter;
        $db->insertThrows = new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('unproven');
        $thrown = null;
        try {
            YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $db->insertThrows = new RuntimeException('report table gone');
        $plain = null;
        try {
            YSCwciMeianCarry::afterImport($job('orders', $ordersPath));
        } catch (Throwable $e) {
            $plain = $e;
        }
        $db->insertThrows = null;
        check($thrown instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain && $plain === null,
            'C11h writing the report line through an unproven connection passes it up; any other report write error is swallowed');

        // 手改過的套件行：只交五個 meta 的文字值、shopcom_args 三個鍵；續約單照樣拿掉第一張單的金額
        $received = [];
        $db->inserts = [];
        $edited = $package('edited', ['orders.jsonl' => [
            $orderLine('5501', ['meta' => ['shopcom_args' => ['transfer' => 'yes', 'cancelled' => 'no', 'NetworkToken' => 'FAKE_TOKEN_0000', 'errorMessage' => 'x token=FAKE_TOKEN_0000', 'nested' => ['a']],
                '_RID' => $rid, '_Click_ID' => $click, 'shopcom_order_total' => '1000', 'shopcom_commission_amount' => '100', 'gc_shopcom_network_token' => 'FAKE_TOKEN_0000'],
                'renewal' => true, 'reported_order_number' => '5501', 'reported_order_date' => '2026-11-01']),
            $orderLine('5502', ['meta' => ['shopcom_args' => 'a:1:{s:8:"transfer";s:3:"yes";}', '_RID' => ['FAKE_TOKEN_0000'], '_Click_ID' => $click, 'shopcom_commission_amount' => 100],
                'renewal' => false]),
        ]], null);
        YSCwciMeianCarry::afterImport($job('orders', $edited));
        check(($received[0]['orders'] ?? null) === [
            ['order_id' => 9001, 'meta' => ['shopcom_args' => ['transfer' => 'yes', 'cancelled' => 'no', 'errorMessage' => YSCwciMeianSource::TOKEN_MASKED], '_RID' => $rid, '_Click_ID' => $click,
                'shopcom_commission_amount' => '100'], 'reported_order_number' => '5501', 'reported_order_date' => '2026-11-01'],
            ['order_id' => 9002, 'meta' => ['_Click_ID' => $click]],
        ] && !str_contains((string)json_encode($received), 'FAKE_TOKEN'),
            'C11g a hand-edited package line: only the five meta with text values, shopcom_args with its three keys only, a renewal without the first order amount; no key handed over');

        // 商品
        $received = [];
        $db->inserts = [];
        $productsPath = $package('products', ['products.jsonl' => [
            ['source_id' => '31', 'meian' => ['is_shopcom' => '1']],
            ['source_id' => '32', 'meian' => ['is_shopcom' => '0']],
            ['source_id' => '33', 'meian' => ['is_shopcom' => '1']],
            ['source_id' => '34', 'meian' => null],
        ]], $expectedSettings);
        YSCwciMeianCarry::afterImport($job('products', $productsPath));
        check(count($received) === 1 && ($received[0]['products'] ?? null) === [301 => '1', 302 => '0'] && ($received[0]['settings'] ?? null) === $expectedSettings && !isset($received[0]['orders']),
            'C12 product flags handed over with the new site product ids, together with the settings');
        check(in_array('美安商品：這份匯出包有 3 個商品帶美安標記。設成美安商品 1 個、不是美安商品 1 個；沒帶 1 個：沒有匯入到新站 1 個。', $db->sentences(), true),
            'C13 the report counts the product flags');

        // 沒有美安資料的套件、其他種類的工作
        $received = [];
        $db->inserts = [];
        YSCwciMeianCarry::afterImport($job('orders', $package('none', ['orders.jsonl' => [$orderLine('5504', null)]], null)));
        YSCwciMeianCarry::afterImport($job('customers', $ordersPath));
        YSCwciMeianCarry::afterImport($job('subscriptions', $ordersPath));
        YSCwciMeianCarry::afterImport((object)['id' => 31, 'type' => 'export', 'entity' => 'orders', 'options_json' => (string)json_encode(['file_path' => $ordersPath])]);
        check($received === [] && $db->inserts === [], 'C14 a package without Meian data, a customer or subscription import and an export do nothing');
        YSCwciMeianCarry::afterImport((object)['id' => 31, 'type' => 'import', 'entity' => 'orders', 'options_json' => (string)json_encode(['source_fingerprint' => $fp])]);
        check($received === [] && $db->inserts === [], 'C17 an import job without a package path (the importer stopped on its own) does nothing and writes no report line');

        // 每 200 筆一批，設定只跟第一批
        $many = [];
        $db->maps = [];
        for ($i = 1; $i <= 450; $i++) {
            $many[] = $orderLine((string)(7000 + $i), ['meta' => $firstMeta, 'renewal' => false, 'reported_order_number' => (string)(7000 + $i), 'reported_order_date' => '2026-11-01']);
            $db->maps["{$fp}|order|" . (7000 + $i)] = 20000 + $i;
        }
        $received = [];
        YSCwciMeianCarry::afterImport($job('orders', $package('many', ['orders.jsonl' => $many], $expectedSettings)));
        check(array_map(static fn (array $bundle): int => count($bundle['orders'] ?? []), $received) === [200, 200, 50]
            && isset($received[0]['settings']) && !isset($received[1]['settings']) && !isset($received[2]['settings']),
            'C15 handed over 200 orders at a time; the settings only with the first batch');

        // 時間上限：存進度、下一次接著交；設定只交一次、沒對應的只算一次；交完記「做完」，報告只在最後寫
        $budget = new ReflectionProperty(YSCwciMeianCarry::class, 'budget');
        $budget->setValue(null, 0.0);
        $many[] = $orderLine('7999', ['meta' => $firstMeta, 'renewal' => false]);
        $manyPath = $package('many-resume', ['orders.jsonl' => $many], $expectedSettings);
        $received = [];
        $seen = [];
        $db->inserts = [];
        $saved = [];
        $options = ['file_path' => $manyPath, 'source_fingerprint' => $fp];
        $returns = [];
        for ($run = 0; $run < 6; $run++) {
            $resumable = (object)['id' => 31, 'type' => 'import', 'entity' => 'orders', 'options_json' => (string)json_encode($options)];
            $returns[] = YSCwciMeianCarry::afterImport($resumable, static function (array $state) use (&$saved, &$options): void {
                $saved[] = $state;
                $options[YSCwciMeianCarry::STATE_FINAL] = $state;
            });
            if (end($returns) === true) {
                break;
            }
        }
        $budget->setValue(null, (float)YSCwciMeianCarry::SECONDS);
        check($returns === [false, false, true] && array_map(static fn (array $bundle): int => count($bundle['orders'] ?? []), $received) === [200, 200, 50]
            && isset($received[0]['settings']) && !isset($received[1]['settings']) && !isset($received[2]['settings']) && end($saved) === ['finished' => true],
            'C15b at the time limit the progress is saved and the next call goes on; settings sent once; the last save says it is done');
        $sentences = $db->sentences();
        check(count($sentences) === 2 && in_array('美安訂單：這份匯出包有 451 張訂單帶美安資料。新增 450 張；沒帶 1 張：沒有匯入到新站 1 張。', $sentences, true)
            && str_starts_with($sentences[0], '美安設定：帶入舊外掛的'),
            'C15c the report is written once at the end, the order not on the new site counted once');
        $options[YSCwciMeianCarry::STATE_FINAL] = ['finished' => true];
        $received = [];
        $db->inserts = [];
        check(YSCwciMeianCarry::afterImport((object)['id' => 31, 'type' => 'import', 'entity' => 'orders', 'options_json' => (string)json_encode($options)]) === true
            && $received === [] && $db->inserts === [], 'C15d a hand-over marked done is not done again');
    }

    // 接線：訂單匯入每一批之前先看開工前那一次交完沒有；匯完、標記完成與刪套件之前交第二次；出錯（連類別載不到）不擋匯入，
    // 連線未證實往上丟。整條的行為見 meian-job-window。
    $pre = strpos($runner, 'if (!self::meianBeforeOrders($repo, $job)) {');
    $dispatch = strpos($runner, '$result = $this->dispatch($job);');
    $done = strpos($runner, "if ((\$result['done'] ?? false) === true) {");
    $carry = strpos($runner, 'if (!self::carryMeian($repo, $repo->find($jobId) ?: $job)) {');
    $complete = strpos($runner, '$repo->complete($jobId);');
    $uncertain = preg_match_all('/catch \(Throwable \$e\) \{\s*if \(\$e instanceof \\\\YangSheep\\\\Ecommerce\\\\Services\\\\Projection\\\\YSCatalogMutationUncertain\) \{\s*throw \$e;\s*\}\s*unset\(\$e\);\s*return true;/', $runner);
    check($pre !== false && $dispatch !== false && $done !== false && $carry !== false && $complete !== false && $pre < $dispatch && $dispatch < $done && $done < $carry && $carry < $complete
        && $uncertain === 2 && str_contains($runner, "private const MEIAN_PRE = '" . YSCwciMeianCarry::STATE_PRE . "';")
        && str_contains($runner, "private const MEIAN_FINAL = '" . YSCwciMeianCarry::STATE_FINAL . "';") && !str_contains($runner, 'YSCwciMeianCarry::STATE_'),
        'C16 the job runner hands over before the first order is changed and after a finished import (before completing and deleting the package); errors never fail the job, an unproven connection is passed up');
    $stopAt = strpos($runner, '$meianStop = self::meianOrdersStop($job);');
    check($stopAt !== false && $pre !== false && $stopAt < $pre
        && str_contains($runner, "return ['done' => false, 'stopped' => true, 'status' => 'meian_update_required', 'message' => \$meianStop];")
        && preg_match('/catch \(Throwable \$e\) \{\s*if \(\$e instanceof \\\\YangSheep\\\\Ecommerce\\\\Services\\\\Projection\\\\YSCatalogMutationUncertain\) \{\s*throw \$e;\s*\}\s*unset\(\$e\);\s*return null;/', $runner) === 1,
        'C16b before the first hand-over the runner asks whether the Meian plugin is too old; a stop is not queued again and keeps the job');
    $controller = (string)file_get_contents($root . '/src/Rest/JobController.php');
    $create = (string)substr($controller, (int)strpos($controller, 'public function createImportJob('));
    $create = (string)substr($create, 0, (int)strpos($create, 'public function listJobs('));
    $refuseAt = strpos($create, "if (\$entity === 'orders' && self::meianOutdated()) {");
    check($refuseAt !== false && $refuseAt < (int)strpos($create, "->create('import'")
        && str_contains($create, "return new \\WP_Error('ys_cwci_meian_outdated', YSCwciMeianCarry::OUTDATED_STOP, ['status' => 409]);")
        && YSCwciMeianCarry::OUTDATED_STOP === '美安外掛的版本太舊，請先更新美安外掛，再匯入訂單。'
        && (bool)preg_match("/private static function meianOutdated\(\): bool\s*\{\s*try \{\s*return class_exists\(YSCwciMeianCarry::class\) && YSCwciMeianCarry::receiverState\(\) === 'outdated';/", $controller),
        'C16c the import screen refuses an order import before the job is created while the Meian plugin is too old (the package stays)');

    // ── G. 匯入訂單不寫品項的訂閱編號：美安外掛看這一欄認續約單，寫了舊站續約單會被當成新站續約單再回報一次 ──
    $item = \YangSheep\YsCartWooImport\YsCart\OrderMapper::mapItem(['quantity' => 1, 'total' => '100', 'name' => 'x', 'meta' => ['_subscription_renewal' => '1']], 1, null);
    $orderSources = '';
    foreach (['YsCart/OrderImporter.php', 'YsCart/OrderMapper.php', 'YsCart/YSCwciLineOptions.php'] as $file) {
        $orderSources .= (string)file_get_contents($root . '/src/' . $file);
    }
    check(!array_key_exists('subscription_id', $item) && !array_key_exists('subscription_id', (array)($item['meta'] ?? []))
        && substr_count($orderSources, 'subscription_id') === 1 && str_contains($orderSources, '不寫品項的訂閱編號（subscription_id）'),
        'G1 imported order items never carry a subscription id (only the comment saying why mentions the column)');

    // ── L. 續約接得上：訂閱的原始訂單＝交給美安外掛的那一張 ──
    $db->maps = ["{$fp}|order|5501" => 9001, "{$fp}|product|31" => 301, "{$fp}|variant|3101" => 4001];
    $resolve = new ReflectionMethod(YSCwciSubscriptionImporter::class, 'resolveRefs');
    $subscriptionImporter = (new ReflectionClass(YSCwciSubscriptionImporter::class))->newInstanceWithoutConstructor();
    $refs = $resolve->invoke($subscriptionImporter, new MapRepository(), $fp, ['parent_order_id' => '5501', 'items' => [['source_product_id' => '31', 'source_variation_id' => '3101']]]);
    check(($refs['initial_order_id'] ?? null) === 9001 && ($expectedOrders[0]['order_id'] ?? null) === 9001,
        'L1 the imported subscription points at new order 9001, the order whose Meian data was handed over');

    foreach (glob($tmp . '/*.zip') ?: [] as $file) {
        unlink($file);
    }
    rmdir($tmp);

    echo "Meian carry: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
