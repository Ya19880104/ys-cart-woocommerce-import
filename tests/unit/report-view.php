<?php
/**
 * 後台「匯入報告／錯誤」：每一列一句店家看得懂的話（不丟 JSON、不寫客戶個資）、超過 200 列翻頁、整份下載 CSV。
 *   T 一句話：原因代碼換成說明、細節寫成「名稱：值」；本來就是一句話的照用；認不得的代碼寫「原因代碼 xxx，請把這一句交給技術人員」。
 *   Z 程式裡會寫進報告的代碼（掃原始碼）、核心與金流外掛會回的代碼，畫面上都是中文；CSV 另有代碼欄。
 *   P 個資：姓名、電話、地址、Email 這類欄位整項不寫；文字裡長得像 Email、手機號碼的換掉。
 *   C CSV：UTF-8 帶 BOM、表頭、種類寫中文、試算表公式開頭的字前面加單引號、換行換成空白。
 *   G 翻頁：一頁 200 列（LIMIT／OFFSET），帶 page 時回總列數與頁數；CSV 一次讀 1000 列、整份都讀。
 * 假 wpdb；不連 WordPress、不連資料庫。
 *   php -n tests/unit/report-view.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags | JSON_UNESCAPED_UNICODE); }

    final class ReportDb {
        public string $prefix = 'wp_';
        /** @var list<array{0: string, 1: list<mixed>}> */
        public array $prepared = [];
        /** @var list<array<string, mixed>> */
        public array $rows = [];
        public function prepare(string $sql, mixed ...$args): array { $this->prepared[] = [$sql, $args]; return ['sql' => $sql, 'args' => $args]; }
        public function get_results(mixed $query, mixed $output = null): array {
            [, , $limit, $offset] = $query['args'] + [0, '', 200, 0];
            return array_map(static fn (array $row): object => (object)$row, array_slice($this->rows, (int)$offset, (int)$limit));
        }
        public function get_var(mixed $query): string { return (string)count($this->rows); }
        /** @var list<array<string, mixed>> report rows written (ErrorRepository::record) */
        public array $inserted = [];
        public function insert(string $table, array $data): int { $this->inserted[] = $data; return 1; }
    }
    function current_time(string $type): string { return '2026-12-23 10:00:00'; }
    $GLOBALS['site_zone'] = 'Asia/Taipei';
    function wp_timezone(): \DateTimeZone { return new \DateTimeZone($GLOBALS['site_zone']); }

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/YSCwciFieldReport.php', 'Database/ErrorRepository.php', 'Database/YSCwciShownTime.php', 'Database/YSCwciReportText.php', 'Rest/JobController.php',
        'Database/YSCwciReportCodes.php', 'Database/YSCwciReportRecurring.php', 'Subscriptions/YSCwciSourceChanges.php',
        'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciTemperatureAssigner.php'] as $file) {
        if (is_file($root . '/src/' . $file)) {
            require $root . '/src/' . $file;
        }
    }

    use YangSheep\YsCartWooImport\Database\ErrorRepository;
    use YangSheep\YsCartWooImport\Database\YSCwciReportText;
    use YangSheep\YsCartWooImport\Rest\JobController;

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!class_exists(YSCwciReportText::class)) {
        check(false, 'the report text class exists');
        echo "Report view: {$pass} PASS / {$fail} FAIL\n";
        exit(1);
    }
    $row = static fn (string $entity, string $sourceId, string $message, array $context = [], int $id = 1): array => ['id' => $id, 'job_id' => 9, 'entity' => $entity,
        'source_id' => $sourceId, 'message' => $message, 'context_json' => (string)json_encode($context, JSON_UNESCAPED_UNICODE), 'created_at' => '2026-12-23 10:00:00'];

    // ── T 一句話 ──
    $line = YSCwciReportText::line($row('product', '50', 'order_item_product_not_exported',
        ['kind' => 'not_exported', 'reason' => 'type:grouped', 'parent_id' => '', 'name' => '禮盒', 'order_number' => '1001']));
    check($line === '訂單品項的商品不在商品匯出裡，新站匯入時這個品項對不到商品：情況：沒有匯出；原因：類型是群組商品；名稱：禮盒；舊站訂單編號：1001',
        'T1 a code row reads as a sentence with each detail as name and value; empty details are left out');
    check(YSCwciReportText::line($row('field_summary', '', '美安訂單：新增 2 張。', ['meian' => 'orders'])) === '美安訂單：新增 2 張。',
        'T2 a row that is already a sentence is shown as it is');
    check(YSCwciReportText::line($row('coupon', '20003', 'coupon_skipped:expired')) === '這張優惠券沒有匯出（已過期）'
        && YSCwciReportText::line($row('variant', '7', 'variant_terms:period_unsupported,trial_not_converted', ['ys_variant_id' => 31])) === '規格的訂閱條件新站沒有對應的部分（訂閱週期不是天、週、月、年；試用期沒有帶過來）：新站規格編號：31'
        && YSCwciReportText::line($row('order', '7', 'some_new_code', ['flag' => true])) === '原因代碼 some_new_code，請把這一句交給技術人員。細節：欄位代碼 flag：是',
        'T3 the part after a colon is explained too; a code this side does not know says who to give it to');
    $refs = YSCwciReportText::line($row('coupon', '11001', 'coupon_product_refs', ['products' => [
        ['id' => '301', 'kind' => 'product', 'parent_id' => '', 'reason' => ''], ['id' => '302', 'kind' => 'variant', 'parent_id' => '310', 'reason' => '']]]));
    check($refs === '優惠券指定的商品在舊站是什麼：指定商品：（編號 301，情況 商品）、（編號 302，情況 規格，母商品編號 310）' && !str_contains($refs, '{'),
        'T4 a list of products reads one by one, never as JSON');
    check(YSCwciReportText::line($row('job', '', '')) === '（沒有說明）' && mb_strlen(YSCwciReportText::line($row('order', '1', 'x_code', ['note' => str_repeat('長', 3000)]))) === 2000,
        'T5 an empty row still says something; a very long row is cut at 2000 characters');

    // A line cut at 2000 characters never ends in half a number (「…、10325、103」 would read as member 103).
    $ids = implode('、', range(10000, 10619));
    $cutLine = YSCwciReportText::line($row('job', '', '舊站會員編號：' . $ids . '，另有 5 位沒列。'));
    $lastId = (string)preg_replace('/^.*、/us', '', $cutLine);
    $cutCode = YSCwciReportText::line($row('order', '1', 'x_code', ['note' => $ids]));
    $lastCode = (string)preg_replace('/^.*、/us', '', $cutCode);
    check(mb_strlen($cutLine) <= 2000 && preg_match('/^1\d{4}\z/', $lastId) === 1 && mb_strlen($cutCode) <= 2000 && preg_match('/^1\d{4}\z/', $lastCode) === 1
        && mb_strlen(YSCwciReportText::line($row('order', '1', 'x_code', ['note' => str_repeat('長', 3000)]))) === 2000,
        'T6 a line cut at 2000 characters stops before a number it would split; text without numbers is still cut at 2000');

    // ── P 個資 ──
    $private = YSCwciReportText::line($row('order', '70', 'pickup_store_unmapped', ['billing_email' => 'buyer@example.invalid', 'phone' => '0912345678',
        'first_name' => '小明', 'shipping_address_1' => '某路 1 號', 'billing' => ['city' => '某市'], 'reason' => 'id_invalid_chars', 'note' => '請回電 0912-345-678 或寄 buyer@example.invalid',
        'result' => ['recipient' => '某收件人', 'state' => 'kept']]));
    check(!str_contains($private, '@') && !str_contains($private, '0912') && !str_contains($private, '小明') && !str_contains($private, '某路') && !str_contains($private, '某市')
        && !str_contains($private, '某收件人') && !str_contains($private, 'kept') && !str_contains($private, '沒換')
        && str_contains($private, '原因：門市代號有英數、底線、連字號以外的字') && str_contains($private, '（電話不列出）') && str_contains($private, '（Email 不列出）'),
        'P1 name, phone, address and email fields are left out; an email or a mobile number inside other text is replaced');
    check(!str_contains(YSCwciReportText::line($row('job', '', '寄給 buyer@example.invalid 的信擋下了。')), '@'),
        'P2 the same holds for a row that is already a sentence');

    // ── C CSV ──
    $csv = YSCwciReportText::csv([
        $row('product', '50', 'product_skipped:unsupported_type', ['type' => 'grouped', 'name' => "禮盒\n組"], 11),
        $row('field_summary', '', '=HYPERLINK("x")', [], 12),
        $row('order', 'guest@example.invalid', 'line_options_rejected', ['email' => 'buyer@example.invalid'], 13),
    ], 5);
    $lines = explode("\r\n", $csv);
    check(str_starts_with($csv, "\xEF\xBB\xBF") && $lines[0] === "\xEF\xBB\xBF" . '"編號","種類","來源編號","說明","代碼","時間"',
        'C1 the CSV is UTF-8 with a BOM (Excel opens it) and has a Chinese header');
    check(($lines[1] ?? '') === '"11","商品","50","這個商品沒有匯出（這個類型不匯出）：類型：群組商品；名稱：禮盒 組","product_skipped:unsupported_type","2026-12-23 10:00:00"',
        'C2 each row has the kind in Chinese, the sentence, the code and the time; line breaks become spaces');
    check(str_contains($lines[2] ?? '', '"\'=HYPERLINK(""x"")"') && !str_contains($csv, '@'),
        'C3 a cell that would start a spreadsheet formula gets a leading quote; quotes are doubled; no email in the file');
    check(($lines[4] ?? '') === '"","","","報告共 5 列，這份只放前 3 列。","",""', 'C4 when the rows given are fewer than the report the last row says so');

    $GLOBALS['site_zone'] = '+00:00';
    $utc = YSCwciReportText::csv([$row('product', '50', 'product_skipped:unsupported_type', ['type' => 'grouped'], 11)]);
    $GLOBALS['site_zone'] = 'Asia/Taipei';
    check(str_contains($utc, '"2026-12-23 18:00:00"') && !str_contains($utc, '"2026-12-23 10:00:00"'), 'C5 a site without a time zone: the time in the file is Taiwan time');

    // ── G 翻頁與 CSV 讀法 ──
    $db = $GLOBALS['wpdb'] = new ReportDb();
    for ($i = 1; $i <= 450; $i++) {
        $db->rows[] = $row($i <= 2 ? 'field_summary' : 'order', (string)$i, $i <= 2 ? '摘要第 ' . $i . ' 列。' : 'pickup_store_unmapped', ['reason' => 'r' . $i], $i);
    }
    (new ErrorRepository())->listForJob(9, 200, 400);
    [$sql, $args] = $db->prepared[0];
    check(str_contains($sql, 'ORDER BY (entity = %s) DESC, id ASC LIMIT %d OFFSET %d') && $args === [9, 'field_summary', 200, 400],
        'G1 the list reads one page: summary rows first, then by id, 200 rows from an offset');
    $db->prepared = [];
    $page3 = (new JobController())->getErrors(['id' => '9', 'page' => '3']);
    check(($page3['total'] ?? null) === 450 && ($page3['pages'] ?? null) === 3 && ($page3['page'] ?? null) === 3 && ($page3['per_page'] ?? null) === 200
        && count($page3['rows'] ?? []) === 50 && ($page3['rows'][0]['source_id'] ?? '') === '401'
        && ($page3['rows'][0]['text'] ?? '') === '超商門市沒有對到：原因代碼 r401，請把這一句交給技術人員' && ($db->prepared[0][1][3] ?? null) === 400,
        'G2 with a page the endpoint gives that page of 200 rows, each with its sentence, and the total and number of pages');
    $legacy = (new JobController())->getErrors(['id' => '9']);
    check(array_is_list($legacy) && count($legacy) === 200 && ($legacy[0]['text'] ?? '') === '摘要第 1 列。',
        'G3 without a page it still gives the first 200 rows as a list (now with the sentence)');
    $db->prepared = [];
    $out = (new JobController())->getErrorsCsv(['id' => '9']);
    $offsets = array_map(static fn (array $p): int => (int)($p[1][3] ?? -1), array_values(array_filter($db->prepared, static fn (array $p): bool => str_contains($p[0], 'OFFSET'))));
    check(($out['filename'] ?? '') === 'ys-cart-wc-import-job-9-report.csv' && ($out['rows'] ?? null) === 450
        && substr_count((string)($out['csv'] ?? ''), "\r\n") === 451 && $offsets === [0] && YSCwciReportText::CSV_CHUNK === 1000
        && str_contains((string)($out['csv'] ?? ''), "\r\n\"1\",\"匯入摘要\",\"1\",\"摘要第 1 列。\",\"\",\"2026-12-23 10:00:00\"\r\n"),
        'G4 the CSV has every row of the report (read 1000 at a time) and a file name with the job number; a row that is already a sentence leaves the code empty');
    for ($i = 451; $i <= 2500; $i++) {
        $db->rows[] = $row('order', (string)$i, 'pickup_store_unmapped', [], $i);
    }
    $db->prepared = [];
    $out = (new JobController())->getErrorsCsv(['id' => '9']);
    $offsets = array_map(static fn (array $p): int => (int)($p[1][3] ?? -1), array_values(array_filter($db->prepared, static fn (array $p): bool => str_contains($p[0], 'OFFSET'))));
    check($offsets === [0, 1000, 2000] && substr_count((string)$out['csv'], "\r\n") === 2501, 'G5 a long report is read in pieces and nothing is left out');

    // ── F 匯入失敗的列：哪一筆、為什麼、下一步，全中文 ──
    $collision = YSCwciReportText::line($row('order', '55', 'order_number_collision', ['order_number' => '1001', 'fields' => ['number']]));
    check(str_starts_with($collision, '訂單匯入失敗（舊站訂單編號 1001）：新站已經有同一個訂單編號') && str_contains($collision, '下一步：到新站查這個編號')
        && !preg_match('/[A-Za-z]/', $collision), 'F1 an order that failed says which order (old order number), why and what to do next, with no code or field name');
    $email = YSCwciReportText::line($row('customer', '12', 'Customer email is missing or invalid.'));
    check(str_starts_with($email, '客戶匯入失敗（舊站會員編號 12）：') && str_contains($email, 'Email') && str_contains($email, '下一步：')
        && !str_contains($email, 'missing') && !str_contains(YSCwciReportText::line($row('customer', 'x@example.invalid', 'Unable to import customer.')), '@'),
        'F2 a customer that failed says which member (old member id), why and what to do next, in Chinese (an email in the id is not shown)');
    check(str_ends_with(YSCwciReportText::line($row('order', '55', 'order_create_failed', ['order_number' => '1001'])), '下一步：用同樣的設定再匯一次這份套件就會重試（已匯入的不會重複建）；還是失敗，請把這一列交給技術人員'),
        'F2b most failures say that running the same import again retries them');
    $orderSource = (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
    $customerSource = (string)file_get_contents($root . '/src/YsCart/CustomerImporter.php');
    preg_match('/REASON_FIELDS = \[(.*?)\n    \];/s', $orderSource, $block);
    preg_match_all("/^        '([a-z_]+)' =>/m", $block[1] ?? '', $orderCodes);
    preg_match('/SAFE_REASONS = \[(.*?)\n    \];/s', $customerSource, $block);
    preg_match_all("/^        '([^']+)',/m", $block[1] ?? '', $customerCodes);
    $bad = [];
    foreach (array_merge($orderCodes[1], ['order_import_failed']) as $c) {
        $text = YSCwciReportText::line($row('order', '55', $c, ['order_number' => '1001']));
        if (!str_starts_with($text, '訂單匯入失敗（舊站訂單編號 1001）：') || !str_contains($text, '下一步：') || preg_match('/[A-Za-z]/', str_replace('Email', '', $text))) { $bad[] = $c; }
    }
    foreach (array_merge($customerCodes[1], ['Unable to import customer.']) as $c) {
        $text = YSCwciReportText::line($row('customer', '12', $c));
        if (!str_starts_with($text, '客戶匯入失敗（舊站會員編號 12）：') || !str_contains($text, '下一步：') || preg_match('/[A-Za-z]/', str_replace('Email', '', $text))) { $bad[] = $c; }
    }
    check(count($orderCodes[1]) >= 20 && count($customerCodes[1]) >= 5 && $bad === [], 'F3 every reason an order or a customer import can fail with has its Chinese sentence and next step: ' . implode(', ', $bad));
    $item = YSCwciReportText::line($row('order', '55', 'order_item_failed', ['order_number' => '1001', 'fields' => ['items'], 'item_position' => 2, 'source_item_id' => '991']));
    $changed = YSCwciReportText::line($row('order', '56', 'transaction_connection_changed', ['ys_order_id' => 77, 'new_order' => 'check']));
    check(str_contains($item, '第 2 項') && str_contains($item, '舊站品項編號 991') && str_contains($changed, '舊站訂單內部編號 56') && str_contains($changed, '新站訂單編號 77')
        && str_contains($changed, '下一步：請把這一列交給技術人員，核對新站那張單之後再匯')
        && !preg_match('/[A-Za-z]/', $item . $changed), 'F4 the failed item says which item; a lost connection says which new-site order to look at; no order number falls back to the old order id');
    $kept = YSCwciReportText::line($row('order', '55', 'invoice_record_failed', ['ys_order_id' => 77]));
    $sourceRow = YSCwciReportText::line($row('order', '55', 'order_source_write_failed', ['ys_order_id' => 77]));
    check(str_starts_with($kept, '訂單已匯入') && !str_contains($kept, '匯入失敗') && str_contains($kept, '新站訂單編號：77')
        && str_starts_with($sourceRow, '訂單已匯入') && !str_contains($sourceRow, '匯入失敗'),
        'F5 the same code on an order that did go in (it carries the new order id) says the order is in and what is missing');

    // ── V 價格列：代碼、新站的處理、欄位名都寫中文，畫面與 CSV 同一句 ──
    $variant = static fn (string $existing): string => YSCwciReportText::line($row('variant', '2133', 'variant_not_for_sale', ['source_parent_id' => '2130', 'existing' => $existing]));
    check(str_starts_with($variant('none'), '舊站沒有填價格的規格') && str_contains($variant('none'), '舊站母商品編號：2130') && str_contains($variant('none'), '沒有建')
        && str_contains($variant('disabled'), '改成停用') && str_contains($variant('kept'), '新站已經有這個規格，這次沒有改')
        && !preg_match('/[A-Za-z]/', $variant('none') . $variant('disabled') . $variant('kept')), 'V1 a variation not for sale reads in Chinese with each of the three new-site outcomes');
    $missing = YSCwciReportText::line($row('product', '50', 'product_price_missing', ['fields' => ['regular_price', 'price']]));
    $required = YSCwciReportText::line($row('variant', '16', 'variant_price_required', ['fields' => ['regular_price', 'sale_price', 'price'], 'source_parent_id' => '15']));
    $negative = YSCwciReportText::line($row('product', '30', 'price_negative', ['fields' => ['regular_price', 'price']]));
    $skipped = YSCwciReportText::line($row('product', '50', 'product_price_missing_kept'));
    foreach (['product_price_missing' => $missing, 'variant_price_required' => $required, 'price_negative' => $negative,
        'plan_not_attached' => YSCwciReportText::line($row('product', '40', 'plan_not_attached')), 'temperature_unmapped' => YSCwciReportText::line($row('product', '40', 'temperature_unmapped'))] as $code => $said) {
        $cut = explode('已經開賣：', $said);
        check(count($cut) === 2 && str_contains($cut[0], '還沒開賣：') && str_contains($cut[0], '用「覆蓋已匯入」再匯一次') && str_starts_with($cut[1], '不要用「覆蓋已匯入」（所有商品的庫存會改回舊站的數字），請'),
            "V2b {$code}: a store that is already selling is told not to overwrite, and why: {$said}");
    }
    check(str_contains($missing, '草稿') && str_contains($missing, '欄位：原價、價格。下一步：還沒開賣：到舊站補上價格') && str_contains($required, '不是數字') && str_contains($required, '原價、特價、價格')
        && str_contains($negative, '小於 0') && $skipped === '新站已經有這個商品，這次沒有改。請到新站看它是不是 0 元上架'
        && !preg_match('/[A-Za-z_]/', $missing . $required . $negative . $skipped), 'V2 the price codes and the price field names read in Chinese; a product left alone by "skip imported" says so');
    $csvLine = explode("\r\n", YSCwciReportText::csv([$row('variant', '2133', 'variant_not_for_sale', ['source_parent_id' => '2130', 'existing' => 'kept'], 21)]))[1] ?? '';
    check(str_contains($csvLine, '"' . $variant('kept') . '"') && str_contains($csvLine, '"variant_not_for_sale"'), 'V3 the CSV has the same sentence as the screen');

    // ── P 個資欄位名單補齊；name 照留（商品名稱用它） ──
    $more = YSCwciReportText::line($row('order', '71', 'pickup_store_unmapped', ['shipping_name' => '甲', 'display_name' => '乙', 'user_login' => 'bing', 'city' => '丙市',
        'state' => '丁縣', 'district' => '戊區', 'birthday' => '1990-01-01', 'carrier_number' => '/ABC1234', 'name' => '禮盒']));
    check(!preg_match('/甲|乙|bing|丙市|丁縣|戊區|1990|ABC1234/u', $more) && str_contains($more, '名稱：禮盒'),
        'P3 shipping name, display name, login, city, state, district, birthday and carrier number are left out too; a product name still shows');
    check(YSCwciReportText::ENTITIES['field_summary'] === '匯入摘要', 'E1 the summary rows are called 匯入摘要 on the screen and in the CSV');

    // ── L 報告最後的清單太長：分成幾列，每列都是完整的一句（筆數、下一步都在），畫面與 CSV 都不截，每個編號都看得到 ──
    $report = '\YangSheep\YsCartWooImport\Database\YSCwciFieldReport';
    $flushed = static function (array $lists) use ($report): array {
        $GLOBALS['wpdb'] = new ReportDb();
        $report::flushLists(9, $lists);
        return array_values(array_map(static fn (array $r, int $i): array => $r + ['id' => $i + 1, 'created_at' => '2026-12-23 10:00:00'], $GLOBALS['wpdb']->inserted, array_keys($GLOBALS['wpdb']->inserted)));
    };
    $numbersIn = static function (string $text, string $pattern): array { preg_match_all($pattern, $text, $m); return $m[0]; };
    $ids300 = array_map('strval', range(200001, 200300));
    $rows300 = $flushed(['tw_not_converted_order' => ['ids' => $ids300, 'more' => 0]]);
    $texts = array_map(static fn (array $r): string => YSCwciReportText::line($r), $rows300);
    $parts = count($rows300);
    $whole = true;
    foreach ($texts as $k => $t) {
        $whole = $whole && str_starts_with($t, '台灣地址沒有換成新站欄位、照原樣放的訂單（300 張，舊站訂單編號）：')
            && str_ends_with($t, '請到新站看過這幾張的地址。' . sprintf('（共 %d 列，這是第 %d 列）', $parts, $k + 1));
    }
    check(defined($report . '::ROW_MAX') && $parts >= 2 && max(array_map('mb_strlen', array_column($rows300, 'message'))) <= 2000
        && $texts === array_column($rows300, 'message') && $numbersIn(implode("\n", $texts), '/(?<!\d)2\d{5}(?!\d)/') === $ids300,
        'L1 300 order numbers (2,100 characters) are split over rows of at most 2000 characters: no row is cut, every number shows once, in order');
    check($whole, 'L2 each row is the whole sentence: the total count, the numbers of that row, the next step, then which row of how many it is');
    $csvAll = YSCwciReportText::csv($rows300);
    check($numbersIn($csvAll, '/(?<!\d)2\d{5}(?!\d)/') === $ids300 && substr_count($csvAll, '請到新站看過這幾張的地址。') === $parts, 'L3 the CSV has every number and every next step too');
    $more = $flushed(['tw_not_converted_customer' => ['ids' => $ids300, 'more' => 7]]);
    $moreOk = count($more) >= 2;
    foreach ($more as $r) { $moreOk = $moreOk && str_contains($r['message'], '（307 位，舊站會員編號）') && str_contains($r['message'], '請到新站看過這幾位的地址。（另有 7 筆沒列出）'); }
    check($moreOk, 'L4 ids past the list limit: every row says how many are not listed');
    $long = array_map(static fn (int $i): string => str_pad((string)$i, 80, 'A', STR_PAD_LEFT), range(1, 1000));
    $longRows = $flushed(['role_not_on_new_site' => ['ids' => $long, 'more' => 0]]);
    $longSeen = $numbersIn(implode("\n", array_column($longRows, 'message')), '/A+\d+/');
    check(count($longRows) > 30 && max(array_map('mb_strlen', array_column($longRows, 'message'))) <= 2000 && $longSeen === $long,
        'L5 a thousand 80-character ids (the longest a list keeps) all show, in rows of at most 2000 characters');
    $short = $flushed(['tw_not_converted_order' => ['ids' => ['1001', '1002'], 'more' => 0]]);
    check(count($short) === 1 && $short[0]['message'] === '台灣地址沒有換成新站欄位、照原樣放的訂單（2 張，舊站訂單編號）：1001、1002。請到新站看過這幾張的地址。'
        && (json_decode((string)$short[0]['context_json'], true)['ids'] ?? null) === ['1001', '1002'], 'L6 a list that fits is one row as before, with no row note');
    $ctx = array_map(static fn (array $r): array => json_decode((string)$r['context_json'], true), $rows300);
    check(array_merge(...array_column($ctx, 'ids')) === $ids300 && ($ctx[1]['part'] ?? null) === 2 && ($ctx[1]['parts'] ?? null) === $parts && ($ctx[0]['list'] ?? '') === 'tw_not_converted_order',
        'L7 each row keeps its own numbers, its part and the number of parts in the details');
    $tooLong = defined($report . '::ROW_MAX') ? $report::rows(static fn (array $p): string => '清單：' . implode('、', $p) . '。', ['1', str_repeat('9', 2100), '2']) : [];
    check(count($tooLong) === 1 && ($tooLong[0]['ids'] ?? null) === ['1', '2'] && str_contains($tooLong[0]['text'] ?? '', '清單：1、2。') && str_contains($tooLong[0]['text'] ?? '', '另有 1 筆編號太長沒列出'),
        'L8 an id that cannot fit a row even alone is left out and counted at the end of the sentence');
    check(defined($report . '::ROW_MAX') && $report::ROW_MAX === YSCwciReportText::MAX, 'L9 the rows are split at the same limit the screen and the CSV cut at');

    // ── K 點開才列編號的清單：畫面收成一行，CSV 照整句 ──
    $foldable = method_exists(YSCwciReportText::class, 'folded');
    $firstIds = ['#501（舊站 2026-12-15 15:30:00，新站 2026-12-16 09:00:00，晚 17 小時 30 分）', '#502（舊站 2026-12-15 16:00:00，新站 2026-12-16 10:00:00，晚 18 小時）'];
    $firstRow = $flushed(['first_period_under_day' => ['ids' => $firstIds, 'more' => 0]])[0];
    $one = $foldable ? YSCwciReportText::folded($firstRow) : null;
    check(($one['items'] ?? null) === $firstIds && str_starts_with($one['lead'] ?? '', '下次扣款時間離開始日不到 1 天的訂閱（2 筆，舊站訂閱編號）。') && str_contains($one['lead'] ?? '', '開始日＋1 天'),
        'K1 a list of subscriptions with an early renewal folds to its sentence and its items');
    check($foldable && YSCwciReportText::folded($short[0]) === null && YSCwciReportText::folded($row('order', '55', 'pickup_store_unmapped')) === null, 'K2 other lists and other rows are not folded');
    check(str_contains(YSCwciReportText::csv([$firstRow]), implode('、', $firstIds)), 'K3 the CSV has the items in the sentence');
    $many = $flushed(['first_period_short' => ['ids' => array_map(static fn (int $i): string => "#{$i}（開始 2026-12-10 09:00:00，扣款 2026-12-16 10:30:00）", range(1001, 1100)), 'more' => 0]]);
    $folds = $foldable ? array_map(static fn (array $r): array => YSCwciReportText::folded($r) ?? [], $many) : [];
    check(count($many) >= 2 && count(array_merge(...array_column($folds, 'items') ?: [[]])) === 100 && str_contains($folds[1]['lead'] ?? '', '這是第 2 列'), 'K4 a long list folds row by row, every item is there');
    $GLOBALS['wpdb'] = new ReportDb(); $GLOBALS['wpdb']->rows = [$firstRow, $row('order', '55', 'pickup_store_unmapped')];
    $served = (new JobController())->getErrors(['id' => '9', 'page' => '1'])['rows'] ?? [];
    check(($served[0]['folded'] ?? null) === $one && $one !== null && !array_key_exists('folded', $served[1] ?? ['folded' => 1]) && ($served[0]['text'] ?? '') === $firstRow['message'], 'K5 the endpoint gives the folded form of those rows only, next to the sentence');

    // ── W 字句 ──
    $placeholder = YSCwciReportText::line($row('order', '55', 'placeholder_product_failed', ['order_number' => '1001']));
    check(!str_contains($placeholder, '先匯商品再匯訂單') && str_ends_with($placeholder, '下一步：用同樣的設定再匯一次這份套件就會重試（已匯入的不會重複建）；還是失敗，請把這一列交給技術人員'),
        'W1 a placeholder product that cannot be made does not tell the store to import the products first');
    $fresh = YSCwciReportText::line($row('customer', '12', 'Unable to fill new YS CART customer.'));
    check(str_starts_with($fresh, '客戶匯入失敗（舊站會員編號 12）：') && !str_contains($fresh, '維持原樣') && str_contains($fresh, '建')
        && str_contains(YSCwciReportText::line($row('customer', '12', 'Unable to update YS CART customer.')), '資料維持原樣')
        && str_contains($customerSource, "'Unable to fill new YS CART customer.',")
        && str_contains($orderSource, "'Unable to fill new YS CART customer.' => 'customer_update_failed',"),
        'W2 a member created by this import whose details the core refused is not said to be left as it was; an existing one still is');
    check(str_ends_with($fresh, '下一步：用「覆蓋已匯入」再匯一次才會補上姓名、地址等資料（「忽略已匯入」會把這位當成已經有的會員，不會補）；還是失敗，請把這一列交給技術人員')
        && !str_contains($fresh, '用同樣的設定再匯一次'),
        'W2b its next step is a rerun with overwrite: a rerun that ignores imported rows takes the member as existing and fills nothing');
    $negVariant = YSCwciReportText::line($row('variant', '41', 'price_negative', ['fields' => ['sale_price'], 'source_parent_id' => '40']));
    check(!str_contains($negative, '規格') && str_contains($negative, '這個商品沒有匯入') && str_contains($negVariant, '所屬的商品匯成草稿'),
        'W3 a product below 0 does not mention the variant\'s product going to draft; a variant still does');

    // ── S 訂閱的扣款週期不能匯入 ──
    $sub = static fn (string $reasons, mixed $period, mixed $interval, string $id = '98'): string => YSCwciReportText::line($row('subscription', $id, 'blocked:' . $reasons,
        ['source_id' => $id, 'source_status' => 'active', 'billing_period' => $period, 'billing_interval' => $interval, 'amount' => '420.00', 'ys_id' => 0]));
    $monthly = $sub('period_unsupported', 'month', 1);
    check($monthly === '不能匯入（舊站訂閱編號 98）：這筆是每月扣款一次，目前只匯入每 1～52 週扣款一次的訂閱，新站不會建立這筆，也不會扣款。'
        . '下一步：舊站還會開著的話，讓這筆留在舊站照常扣款，停舊站續扣時不要停到它；舊站要關的話，請顧客到新站重新訂閱，並把舊站這筆取消，免得兩邊都扣款',
        'S1 a monthly subscription: which one, how often, why not, what to do');
    $said = array_map(static fn (array $c): bool => str_contains($sub('period_unsupported', $c[0], $c[1]), '這筆是' . $c[2] . '扣款一次，'),
        [['month', 3, '每 3 個月'], ['year', 1, '每年'], ['year', 2, '每 2 年'], ['day', 1, '每天'], ['day', 10, '每 10 天'], ['week', 60, '每 60 週']]);
    check(!in_array(false, $said, true), 'S2 every other period and interval is said in words');
    $both = $sub('status_pending,period_unsupported,card_missing', 'month', 1);
    check(str_starts_with($both, '不能匯入（舊站訂閱編號 98）：這筆是每月扣款一次') && str_contains($both, '另外還有別的原因也不能匯入：舊站這筆還是待付款；新站還沒有這筆要扣款的信用卡。') && !str_contains($both, 'period_unsupported'),
        'S3 the other reasons of the same row are not left out');
    $unread = array_map(static fn (array $c): string => $sub('period_unsupported', $c[0], $c[1]), [['', 1], ['month', 0], ['fortnight', 1], [null, null], [['month'], 1]]);
    check(count(array_unique($unread)) === 1 && str_contains($unread[0], '舊站訂閱編號 98') && str_contains($unread[0], '扣款週期沒有填好或讀不懂') && str_contains($unread[0], '重新匯出訂閱')
        && !str_contains($unread[0], '重新訂閱，'), 'S4 a period that cannot be read: fix it on the old site and export again');
    check(str_starts_with($sub('fees_present', 'week', 1), '不能匯入（舊站訂閱編號 98）：有不是 0 元的額外費用，新站的訂閱不收這種費用。新站不會建立這筆，也不會扣款。下一步：') && str_starts_with(YSCwciReportText::line($row('order', '98', 'blocked:period_unsupported', ['billing_period' => 'month', 'billing_interval' => 1])), '擋下（扣款週期不是每 1～52 週）'),
        'S5 a row blocked for something else says what; a row of another kind has the reason in brackets');
    check(str_contains(YSCwciReportText::csv([$row('subscription', '98', 'blocked:period_unsupported', ['billing_period' => 'month', 'billing_interval' => 1])]), '"' . $monthly . '","blocked:period_unsupported"'),
        'S6 the CSV has the sentence, and the code in its own column to count by');
    $readme = (string)file_get_contents($root . '/README.md');
    $first = (string)strstr($readme, '## 先看這段', true);
    check(str_contains($first, '只匯入每 1～52 週扣款一次的訂閱') && str_contains($first, '每天、每月、每年扣款的訂閱會整筆擋下') && str_contains($first, '只檢查，不寫入') && str_contains($first, '`period_unsupported`'),
        'S7 the README says so before anything else, with how to count them');

    // ── Z 代碼都寫成中文 ──
    $codes = '\YangSheep\YsCartWooImport\Database\YSCwciReportCodes';
    $ready = class_exists($codes);
    $ask = '請把這一句交給技術人員';
    // 店家看得懂的名稱、指令名稱可以是英文；其他英文字都算沒翻到。
    $english = static function (string $text): string {
        $text = str_replace(['YS CART', 'YS PayNow', 'PayNow', 'PAYUNi', 'TapPay', 'Partner Key', 'Giveme', 'WP-CLI', 'Woo', 'Email', 'HTML', 'UTC', 'wp ys-wc-import job-run', 'subscription-rebuild', 'subscription-release', 'mtl_2'], '', $text);
        preg_match_all('/[A-Za-z][A-Za-z0-9_.:-]*/', $text, $m);
        return implode(' ', $m[0]);
    };
    $read = static fn (string $file): string => (string)file_get_contents($root . '/src/' . $file);
    $scan = static function (string $source, string $pattern): array {
        preg_match_all($pattern, $source, $m);
        return array_values(array_unique(array_filter(array_merge(...array_slice($m, 1)))));
    };
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> $rows 種類、代碼、細節 */
    $rows = [];
    $add = static function (string $entity, array $list, string $before = '', string $after = '', array $context = []) use (&$rows): void {
        foreach ($list as $code) { $rows[] = [$entity, $before . $code . $after, $context]; }
    };
    $counted = [];

    // 訂閱：對應、匯入器寫的結果與原因（掃原始碼，以後多一個沒有中文的這裡就紅）。
    $importer = $read('Subscriptions/YSCwciSubscriptionImporter.php');
    $mapper = $read('Subscriptions/YSCwciSubscriptionMapper.php');
    $blocked = array_merge($scan($mapper, "/\\\$reasons\[\] = '([a-z_]+)'/"), $scan($mapper, "/'blocked' => '([a-z_]+)'/"), $scan($importer, "/'blocked:([a-z_]+)'/"));
    $counted[] = count($blocked) >= 28;
    $add('subscription', $blocked, 'blocked:', '', ['source_status' => 'pending-cancel', 'duplicate_of' => '77']);
    $states = array_merge($scan($importer, "/'existing:([a-z_:]*[a-z])/"), $scan($importer, "/\\\$status, '(source_[a-z_]+)'/"), $scan($importer, "/'blocked' => '([a-z_]+)'/"),
        $scan($importer, "/return '(source_[a-z_]+)'/"));
    $counted[] = count($states) >= 30;
    $add('subscription', $states, 'existing:');
    $add('subscription', $states, 'existing:would_block:');
    preg_match('/FLAGGED = \[(.*?)\]/s', $importer, $m);
    $flags = array_merge($scan($m[1] ?? '', "/'([a-z_]+)'/"), $scan($importer, "/':([a-z_]+)'/"));
    $counted[] = count($flags) >= 12;
    $add('subscription', $flags, 'created:');
    $add('subscription', array_merge(['created', 'adopted', 'existing', 'would_create', 'would_adopt', 'not_in_package_check_skipped'], ['created:fulfillment_bound(shipping 80.00, woo 60.00)',
        'created:fulfillment_bound(shipping ?, woo 60.00)', 'created:fulfillment_bound(shipping 60.00, woo ?)', 'created:fulfillment_bound(shipping ?, woo ?)', 'created:fulfillment_mismatch_shipping',
        'created:pickup_store_ignored', 'created:renewal_shipping_fixed(60.00)', 'created:renewal_shipping_fixed(?)', 'existing:woo_shipping_changed(from 60.00, to 80.00)',
        'existing:would_change_woo_shipping(from 60.00, to 80.00)']));
    $gate = $read('Subscriptions/YSCwciImportGate.php');
    $bind = array_merge($scan($mapper, "/(?:refused\(|=> )'((?:shipping_method|pickup_store|recipient)_[a-z_]+)'/"), $scan($importer, "/\\\$out\('failed', '([a-z_]+)'/"),
        ['recipient_missing', 'recipient_name_missing', 'recipient_phone_missing', 'recipient_address_missing', 'core_bind_missing', 'import_gate_exception', 'import_gate_unknown_result',
            'import_bind_failed', 'import_bind_invalid_request', 'import_bind_ledger_unavailable', 'import_bind_not_legacy', 'import_bind_invoice_invalid', 'import_bind_method_not_allowed',
            'import_bind_allowed_methods_unreadable', 'import_bind_allowed_methods_unavailable', 'import_bind_method_no_fulfillment_provider', 'import_bind_destination_not_supported',
            'import_fulfillment_bind_refused', 'import_fulfillment_bound_different', 'import_fulfillment_bound_hook_failed', 'import_fulfillment_bound_mismatch', 'import_fulfillment_bound_other_ref']);
    $add('subscription', $bind, 'created:fulfillment_not_bound(', ')');
    $fixed = array_merge($scan($gate, "/'(renewal_shipping_fixed_[a-z_]+)'/"), ['woo_shipping_unknown', 'core_fixed_missing', 'subscription_not_found', 'renewal_shipping_fixed_amount_invalid',
        'renewal_shipping_fixed_conflict', 'renewal_shipping_fixed_context_invalid', 'renewal_shipping_fixed_digital_nonzero', 'renewal_shipping_fixed_unavailable', 'renewal_shipping_fixed_write_unknown']);
    $add('subscription', $fixed, 'created:renewal_shipping_not_fixed(', ')');
    $held = array_merge($scan($gate, "/'(import_gate_[a-z_]+)'/"), ['core_import_gate_missing', 'subscription_not_found'], array_map(static fn (string $c): string => 'import_gate_' . $c,
        ['conflict', 'context_invalid', 'deferral_unavailable', 'ended', 'not_eligible', 'not_fresh', 'not_held', 'ref_mismatch', 'ref_unknown', 'ref_unrecorded', 'unavailable', 'write_unknown',
            'release_blocked', 'release_check_failed', 'next_payment_changed', 'fulfillment_missing', 'released_hook_failed']));
    $counted[] = count($held) >= 20;
    $add('subscription', $held, 'hold_rejected:');
    $trash = array_merge($scan($gate, "/'(trash_[a-z_]+|subscription_[a-z_]+)'/"), ['already_in_trash', 'legacy_payment_instrument_unresolved'], array_map(static fn (string $c): string => 'subscription_' . $c,
        ['already_in_trash', 'busy_retry', 'busy_lock_retained', 'cancel_unverified', 'cancelled_trash_write_unverified', 'provider_owned', 'renewal_cancel_incomplete', 'renewal_locked', 'renewal_orders_changed',
            'renewal_orders_unverified', 'renewal_money_changed', 'renewal_money_unconfirmed', 'renewal_recheck_unverified', 'renewal_preview_ready', 'renewal_preview_stale', 'state_changed',
            'trash_guard_unavailable', 'trash_write_refused', 'trash_write_unverified', 'trashed_renewal_orders_partial']));
    foreach ($trash as $code) { $rows[] = ['subscription', 'hold_rejected:import_gate_ended', ['trash' => 'not_trashed', 'trash_code' => $code]]; }
    $written = array_merge($scan($gate, "/'(not_held|core_date_changed|core_update_[a-z_]+|read_back_mismatch)'/"), $trash);
    foreach ($written as $code) { $rows[] = ['subscription', 'existing:rebuild_failed', ['next_step' => "重建沒有改成（{$code}）：新站這筆的數量還是原來的。"]]; }
    foreach ($blocked as $code) { $rows[] = ['subscription', 'existing:source_not_importable', ['next_step' => "舊站這次匯出的這筆，照第一次匯入的規則現在不能匯入（not_importable:{$code},not_importable:unknown），新站這筆留在匯入閘門。"]]; }
    foreach ($bind as $code) { $rows[] = ['subscription', 'existing:source_changed', ['next_step' => "這次匯出的收件資料綁不上（{$code}）：補上運送方式對照後再匯一次就不會擋。"]]; }
    foreach (['same_as_first_order', 'bound_without_invoice', 'core_invoice_missing', 'type_unrecognized', 'value_invalid', 'provider_unrecognized'] as $code) {
        $rows[] = ['subscription', 'created', ['invoice' => $code]];
    }
    foreach (['type,carrier_id,tax_id,buyer_name,donate_code,buyer_type,carrier_type', 'first_order_unreadable', 'donate_code_invalid', 'mobile_barcode_invalid'] as $reason) {
        $rows[] = ['subscription', 'created', ['invoice' => 'core_invoice_missing', 'invoice_reason' => $reason]];
    }
    foreach (['shape', 'missing', 'unknown', 'type', 'control', 'length', 'choice', 'tax_id', 'required', 'mobile', 'cdc', 'donate', 'check_failed', 'other'] as $rule) {
        $rows[] = ['subscription', 'created', ['invoice' => 'invoice_invalid', 'invoice_reason' => 'carrier_id:' . $rule]];
    }
    $rows[] = ['subscription', 'created', ['invoice' => 'imported', 'invoice_reason' => 'member_carrier_missing', 'invoice_cleared' => 'carrier_id:company_invoice,tax_id:personal_invoice,donate_code:not_donation,type:other']];
    $rows[] = ['subscription', 'existing', ['name_order' => 'bound_old_order', 'address_layout' => 'bound_old_layout', 'rebuild' => 'not_done', 'warnings' => ['manual_renewal'], 'import_gate' => 'held']];
    foreach (['tcat', 'payuni', 'payuni_json', 'cvs_store', 'paynow', 'ys_paynow', 'custom_2'] as $layout) { $rows[] = ['subscription', 'created', ['pickup_store_layout' => $layout, 'recipient_address_from' => 'billing']]; }
    $lineReasons = ['filter_failed', 'returned_invalid', 'core_missing', 'ext_invalid', 'namespace_unregistered', 'freeze_failed', 'data_namespace', 'data_type', 'data_schema', 'data_encoding', 'data_size', 'data_invalid'];
    foreach (array_merge($lineReasons, ['not_written_subscription']) as $code) { $rows[] = ['subscription', 'created', ['line_options' => $code]]; }

    // 信用卡：匯入器寫的、TapPay 外掛回的、工作那一列的。
    $tokens = $read('Tokens/YSCwciTokenImporter.php');
    $cards = array_merge($scan($tokens, "/'blocked:([a-z_]+)'/"), ['mapper_failed', 'mapper_rejected', 'context_invalid', 'encryption_key_missing', 'core_card_api_missing', 'card_package_source_missing',
        'card_package_source_mismatch', 'import_source_unverified', 'import_source_credentials_unusable', 'import_source_partner_changed', 'import_source_merchant_changed', 'import_source_outdated', 'user_missing',
        'card_key_missing', 'token_invalid', 'default_lookup_failed', 'card_write_failed', 'card_meta_write_failed', 'token_owned_by_other_customer', 'card_pending_row', 'card_lookup_failed', 'card_deleted',
        'card_meta_mismatch', 'card_meta_unreadable']);
    $counted[] = count($cards) >= 28;
    $add('payment_token', $cards, 'blocked:', '', ['last4' => '4242', 'gateway_id' => 'tappay', 'row_seq' => 3]);
    $add('payment_token', $cards, 'blocked_by_reason:', '=2', ['blocked_by_reason' => ['x' => 2]]);
    $add('payment_token', ['created', 'created:default_kept', 'created:mapper_note_invalid', 'reused', 'reused:default_kept', 'existing', 'would_create', 'would_reuse', 'notes:default_kept=3,mapper_note_invalid=1',
        'package_map_write_failed'], '', '', ['last4' => '4242', 'card_id' => 9, 'gateway_id' => 'tappay', 'note' => 'default_kept']);
    $add('job', array_merge(['token_import_failed'], array_map(static fn (string $c): string => 'refused:' . $c, $scan($tokens, "/refused\('([a-z_]+)'/"))));

    // 訂單。
    $orders = array_values(array_diff($scan($read('YsCart/OrderImporter.php'), "/'code' => '([a-z_]+)'/"), ['kept_existing', 'product_unmatched', 'read_failed']));
    $orders = array_merge($orders, $scan($read('YsCart/YSCwciRefunds.php'), "/'(refund_[a-z_]+)'/"), ['refund_write_failed', 'review:payment_evidence', 'review:on_hold', 'review:unconfirmed_status']);
    $counted[] = count($orders) >= 22;
    $add('order', $orders, '', '', ['ys_order_id' => 77]);
    foreach (['kept_existing', 'number_invalid', 'status_unclear', 'provider_unrecognized', 'core_missing', 'missing'] as $code) { $rows[] = ['order', 'invoice_not_recorded', ['ys_order_id' => 77, 'reason' => $code]]; }
    foreach (['type_unrecognized', 'value_invalid', 'provider_unrecognized'] as $code) {
        $rows[] = ['order', 'invoice_choice_not_written', ['reason' => $code]];
        $rows[] = ['order', 'invoice_recorded_without_buyer', ['reason' => $code]];
    }
    foreach (['donate_code_invalid', 'mobile_barcode_invalid', 'cdc_invalid', 'member_carrier_missing', 'carrier_type_unrecognized'] as $code) { $rows[] = ['order', 'invoice_choice_changed', ['reason' => $code]]; }
    foreach (['not_text', 'id_missing', 'id_too_long', 'id_invalid_chars', 'name_too_long', 'address_too_long'] as $code) { $rows[] = ['order', 'pickup_store_unmapped', ['reason' => $code, 'layout' => 'payuni_json']]; }
    foreach ($lineReasons as $code) { $rows[] = ['order', 'line_options_rejected', ['source_item_id' => '9', 'reason' => $code]]; }
    foreach (['pending', 'offline_payment', 'remit_reported', 'processing', 'awaiting_ship', 'shipped', 'completed', 'cancelled', 'timeout', 'failed', 'abnormal', 'refunded', 'trash'] as $status) {
        $rows[] = ['order', 'status_kept', ['ys_order_id' => 77, 'current_status' => $status, 'package_status' => $status]];
    }
    foreach (['pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed'] as $status) {
        $rows[] = ['order', 'review:on_hold', ['source_status' => $status, 'evidence' => ['transaction_id', 'paid_at', 'gateway_reference']]];
    }
    $rows[] = ['order', 'invoice_number_changed', ['result' => 'replaced']];
    $rows[] = ['order', 'invoice_number_changed', ['result' => 'kept']];
    $rows[] = ['order', 'shipping_backfill_failed', ['fields' => ['shipping_provider', 'cvs_store_id', 'cvs_store_name', 'cvs_store_addr']]];
    $rows[] = ['order', 'order_facts_backfill_failed', ['fields' => ['tracking_number', 'invoice_type', 'invoice_buyer_type', 'invoice_carrier_type', 'invoice_carrier_id', 'invoice_tax_id', 'invoice_buyer_name', 'invoice_donate_code']]];
    $rows[] = ['order', 'order_items_backfilled', ['item_count' => 2]];
    $rows[] = ['order', 'name_markup_only', ['fields' => ['items.0.name', 'items.1.meta.2']]];

    // 商品、規格、下載、信。
    $products = $read('YsCart/ProductImporter.php');
    preg_match('/REASON_FIELDS = \[(.*?)\n    \];/s', $products, $m);
    $productCodes = $scan((string)preg_replace('#//.*#', '', $m[1] ?? ''), "/^\s*'([a-z_]+)' =>/m");
    $counted[] = count($productCodes) >= 12;
    $add('product', array_merge($productCodes, ['product_import_failed', 'bundle_imported_as_draft', 'descriptive_attributes_skipped', 'product_price_missing', 'product_price_missing_kept', 'price_negative']), '', '',
        ['fields' => ['source_parent_id', 'regular_price', 'sale_price', 'price'], 'type' => 'bundle']);
    $add('product', ['definite_refusal', 'slug_conflict', 'import_source_conflict', 'conflict', 'source_error', 'source_missing', 'source_stale', 'stale_preimage', 'category_stale', 'category_cycle_or_stale',
        'brand_stale', 'download_file_missing', 'product_subscription_referenced', 'prepared_product_invalid', 'product_insert_id_invalid', 'coverage_write_failed', 'catalog_row_changed', 'generation_mismatch',
        'revision_write_failed', 'pivot_schema_unavailable', 'child_schema_unavailable', 'category_readback_mismatch', 'product_fanout_limit', 'temperature_source_invalid', 'temperature_unresolved',
        'temperature_conflict', 'temperature_fanout_limit', 'pivot_error', 'generation_error', 'billing_period_missing', 'variant_price_required', 'price_negative'], 'product_import_refused:');
    $add('product', ['core_unsupported', 'definite_refusal', 'conflict'], 'descriptive_axes_not_cleared:', '', ['ys_product_id' => 5]);
    $temperature = array_values(array_diff($scan($read('YsCart/YSCwciTemperatureAssigner.php') . $read('YsCart/YSCwciTemperaturePlan.php'), "/'(temperature_[a-z_]+)[:']/"), ['temperature_rejected']));
    $counted[] = count($temperature) >= 5;
    $add('variant', $temperature, '', '', ['shipping_class' => '冷藏', 'retry' => true]);
    foreach ($temperature as $code) { foreach (['default', 'mtl_2'] as $layer) { $rows[] = ['product', $code . ':' . $layer, ['source_product_id' => '5', 'pending_reason' => 'no_service']]; } }
    foreach (['unavailable', 'skipped'] as $why) { $rows[] = ['product', 'temperature_pending:default', ['pending_reason' => $why]]; }
    $add('product', ['inactive_layer', 'invalid_layer', 'product_type_mismatch', 'unknown'], 'temperature_rejected:mtl_2:');
    $add('variant', ['variant_import_failed', 'variant_terms:period_unsupported,trial_not_converted,sign_up_fee_unsupported,length_unsupported', 'variant_not_for_sale', 'variant_price_required', 'price_negative']);
    $add('digital_file', ['digital_file_unresolved', 'digital_file_write_failed'], '', '', ['fields' => ['file']]);
    $add('download_permission', ['download_permission_failed', 'digital_file_map_missing'], '', '', ['fields' => ['product_id', 'download_id']]);
    $rows[] = ['mail', 'mail_blocked:3', []];
    // 匯出。
    foreach (['simple', 'variable', 'variation', 'grouped', 'external', 'subscription', 'variable-subscription', 'bundle', 'none'] as $type) {
        $rows[] = ['product', 'product_skipped:unsupported_type', ['type' => $type, 'name' => '禮盒']];
        $rows[] = ['product', 'order_item_product_not_exported', ['kind' => 'not_exported', 'reason' => 'type:' . $type]];
        $rows[] = ['product', 'order_item_product_not_exported', ['kind' => 'not_exported', 'reason' => 'parent_type:' . $type]];
    }
    foreach (['draft', 'pending', 'private', 'trash', 'future', 'auto-draft'] as $status) { $rows[] = ['coupon', 'coupon_product_refs', ['products' => [['id' => '5', 'kind' => 'not_exported', 'reason' => 'status:' . $status]]]]; }
    $rows[] = ['product', 'order_item_product_not_exported', ['kind' => 'missing', 'reason' => 'parent']];
    $add('coupon', ['coupon_skipped:not_published', 'coupon_skipped:expired', 'coupon_skipped:excluded_by_option', 'coupon_skipped:duplicate_code_not_applied', 'coupon_roles_unreadable']);

    $bad = [];
    $list = [];
    foreach ($rows as [$entity, $code, $context]) {
        $text = YSCwciReportText::line($row($entity, '98', $code, $context));
        $list[] = [$entity, $code, $context, $text];
        if (preg_match('/\p{Han}/u', $text) !== 1 || $english($text) !== '' || str_contains($text, $ask) || str_contains($text, '欄位代碼') || preg_match('/：：|。。|；；|：。|（）|^[。；：]/u', $text) === 1) {
            $bad[] = $code . ($context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE)) . ' => ' . $text;
        }
    }
    // 要整份對照表時，設 YS_WCI_CODE_TABLE 指定檔名，寫成 JSON。
    if (is_string(getenv('YS_WCI_CODE_TABLE')) && getenv('YS_WCI_CODE_TABLE') !== '') {
        file_put_contents((string)getenv('YS_WCI_CODE_TABLE'), json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    check(!in_array(false, $counted, true) && count($rows) > 450, 'Z1 the scan of the sources finds the codes (' . count($rows) . ' rows, groups ' . implode(',', array_map('intval', $counted)) . ')');
    check($bad === [], 'Z2 every code a report row can carry reads in Chinese, with no English left and no gap in the sentence: ' . count($bad) . ' left' . ($bad === [] ? '' : "\n     " . implode("\n     ", array_slice($bad, 0, 25))));

    $unknown = [];
    foreach ([['order', 'brand_new_code'], ['subscription', 'blocked:brand_new_code'], ['subscription', 'hold_rejected:brand_new_code'], ['subscription', 'existing:brand_new_code'], ['subscription', 'created:brand_new_code'],
        ['subscription', 'created:fulfillment_not_bound(brand_new_code)'], ['subscription', 'brand_new_code'], ['payment_token', 'blocked:brand_new_code'], ['payment_token', 'blocked_by_reason:brand_new_code=2'],
        ['payment_token', 'brand_new_code'], ['product', 'product_import_refused:brand_new_code'], ['product', 'temperature_rejected:mtl_2:brand_new_code'], ['job', 'refused:brand_new_code']] as [$entity, $code]) {
        $text = YSCwciReportText::line($row($entity, '98', $code));
        if (!str_contains($text, '原因代碼 brand_new_code，' . $ask) || $english(str_replace('brand_new_code', '', $text)) !== '') { $unknown[] = $code . ' => ' . $text; }
    }
    $text = YSCwciReportText::line($row('order', '98', 'pickup_store_unmapped', ['reason' => 'brand_new_code']));
    check($unknown === [] && $text === '超商門市沒有對到：原因代碼 brand_new_code，' . $ask, 'Z3 a code nobody translated says "reason code x, give this sentence to the technician", never the bare code: ' . implode(' | ', $unknown));

    $both = $sub('status_pending,card_missing,product_missing', 'week', 1);
    check($both === '不能匯入（舊站訂閱編號 98）：舊站這筆還是待付款；新站還沒有這筆要扣款的信用卡；新站還沒有這個商品。新站不會建立這筆，也不會扣款。'
        . '下一步：等舊站付清、變成啟用中，再重新匯出訂閱匯一次；先匯入信用卡，再匯一次；卡片匯不過來的，請顧客到新站重新訂閱；先匯入商品，再匯一次',
        'Z4 a subscription blocked for several reasons: each one and each next step');
    $created = YSCwciReportText::line($row('subscription', '97', 'created:source_on_hold:next_payment_rolled:fulfillment_bound(shipping 60.00, woo 60.00):renewal_shipping_fixed(60.00)', [
        'source_id' => '97', 'source_status' => 'on-hold', 'status' => 'suspended', 'hold_reason' => 'x', 'next_payment_date' => '2027-01-10 10:00:00', 'amount' => '420.00', 'renewal_shipping_total' => '60.00',
        'renewal_payment_mode' => 'automatic', 'token_source' => 'subscription_meta', 'unpaid_renewal_count' => 1, 'warnings' => ['next_payment_rolled'], 'card_last4' => '4242', 'line_options' => 'missing', 'shipping_method' => 'mapped',
        'notes' => ['下次扣款日 2026-11-10 已落後超過一期：已改成下一個週期日 2027-01-10。'], 'fulfillment_bind' => 'bound', 'renewal_shipping_fixed' => 'fixed', 'invoice' => 'imported', 'import_gate' => 'held', 'ys_id' => 31]));
    check($created === '已匯入：新站建立了這筆訂閱，先留在匯入閘門，放行前不扣款。舊站這筆現在是保留中，放行前請到舊站核對最近一期付款了沒有。收件資料已綁定，續約運費 60.00 和舊站一樣。續約運費固定成 60.00。'
        . '下次扣款日 2026-11-10 已落後超過一期：已改成下一個週期日 2027-01-10。新站訂閱編號：31；下次扣款日：2027-01-10 10:00:00；每期金額（不含運費）：420.00；付款卡末四碼：4242；舊站還沒付款的續約單：1 張',
        'Z5 an imported subscription: what happened, what to look at, and the few numbers a store needs');
    $ended = YSCwciReportText::line($row('subscription', '96', 'existing:source_ended_trashed', ['next_step' => '舊站這筆已經是 cancelled，新站這筆已取消並移到訂閱垃圾桶，不會放行、不會扣款。', 'ys_id' => 30]));
    $again = YSCwciReportText::line($row('subscription', '96', 'existing:source_live_again', ['next_step' => '舊站這筆又恢復成 on-hold，但新站那筆（YS CART 訂閱 #30）已取消。', 'ys_id' => 30]));
    $changedState = YSCwciReportText::line($row('subscription', '96', 'existing:would_block:source_status_changed', ['next_step' => '舊站這筆現在的狀態是 my-state（不是啟用中或保留中），這次沒有動它。', 'ys_id' => 30]));
    check($ended === '之前已經匯入過：舊站這筆已經結束，新站這筆不會扣款。舊站這筆已經是「已取消」，新站這筆已取消並移到訂閱垃圾桶，不會放行、不會扣款。新站訂閱編號：30'
        && str_contains($again, '又恢復成「保留中」，但新站那筆（YS CART 訂閱 #30）已取消') && str_starts_with($changedState, '只檢查，正式匯入時會擋住放行：舊站這筆的狀態變了。')
        && str_contains($changedState, '現在的狀態是「my-state」（外掛自訂的狀態）（不是啟用中或保留中），這次沒有動它'),
        'Z6 the next step the importer wrote: the old store\'s state is said in Chinese, a state of another plugin is named');
    $rejected = YSCwciReportText::line($row('subscription', '95', 'hold_rejected:import_gate_not_fresh', ['import_gate' => 'rejected', 'import_gate_message' => '這筆訂閱不是剛匯入的。', 'import_gate_facts' => ['status' => 'active'],
        'trash' => 'trashed', 'trash_code' => 'subscription_trashed', 'next_step' => '這一批已停下，請人工核對這一列後再繼續下一批。', 'ys_id' => 29]));
    $keptStep = '這筆留在匯入閘門裡，顧客不能自己恢復，也不會扣款。';
    $keptRow = YSCwciReportText::line($row('subscription', '95', 'hold_rejected:import_gate_ref_unrecorded', ['trash' => 'kept_in_gate', 'trash_code' => '', 'next_step' => $keptStep]));
    check($keptRow === '沒能放進匯入閘門：新站沒有把這次匯入的編號記下來。' . rtrim($keptStep, '。') || $keptRow === '沒能放進匯入閘門：新站沒有把這次匯入的編號記下來。' . $keptStep, 'Z7b the reason itself does not promise that importing again is enough: ' . $keptRow);
    $coded = YSCwciReportText::line($row('subscription', '95', 'hold_rejected:import_gate_conflict', ['import_gate_message' => '版本不符（write_revision），請呼叫 hold() 再試。']));
    check($rejected === '沒能放進匯入閘門：新站這筆不是這次匯入建立的暫停訂閱。YS CART 的說明：這筆訂閱不是剛匯入的。這次剛建立的這筆已移到訂閱垃圾桶。這一批已停下，請人工核對這一列後再繼續下一批。新站訂閱編號：29'
        && !str_contains($coded, 'write_revision') && !str_contains($coded, 'hold('), 'Z7 a subscription the gate refused: why, the core\'s own words when they read as words, what happened to it');
    check(YSCwciReportText::line($row('payment_token', '12', 'blocked:card_key_missing', ['last4' => '4242'])) === '這張卡沒有匯入（末四碼 4242）：舊站沒有這張卡的扣款金鑰。下一步：請顧客到新站重新存卡'
        && YSCwciReportText::line($row('payment_token', '', 'blocked_by_reason:card_key_missing=2,customer_missing=1')) === '沒有匯入、或沒有做完的卡，照原因算：舊站沒有這張卡的扣款金鑰（2 張）；新站還沒有這位會員（1 張）'
        && YSCwciReportText::line($row('payment_token', '12', 'created:default_kept', ['last4' => '4242', 'card_id' => 9])) === '信用卡已匯入（末四碼 4242）。顧客在新站自己選的預設卡保留，這張沒有改成預設。新站卡片編號：9',
        'Z8 the card rows: why, what to do, how many per reason');

    // 匯入摘要、清單、工作失敗：句子裡夾的代碼。
    $fieldsClass = '\YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields';
    $reflected = new \ReflectionClass($fieldsClass);
    $labels = (array)$reflected->getConstant('REASON_LABELS');
    $left = [];
    foreach (array_keys($labels) as $code) {
        $text = YSCwciReportText::line($row('field_summary', '', $fieldsClass::summary('pickup_store', [(string)$code => 2])));
        if (preg_match('/[a-z]+_[a-z]|（[a-z]/', $text) === 1) { $left[] = $text; }
    }
    foreach (array_keys((array)$reflected->getConstant('LIST_SENTENCES')) as $name) {
        $text = YSCwciReportText::line($row('field_summary', '', $fieldsClass::listSentence((string)$name, ['1001'], 0, 1), ['list' => $name, 'ids' => ['1001']]));
        if (preg_match('/[a-z]+_[a-z]/', $text) === 1) { $left[] = $text; }
    }
    foreach (array_keys((array)$reflected->getConstant('FIELD_LABELS')) as $name) {
        $text = YSCwciReportText::line($row('field_summary', '', $fieldsClass::summary((string)$name, ['imported' => 1, 'write_failed' => 2])));
        if (preg_match('/[a-z]+_[a-z]/', $text) === 1) { $left[] = $text; }
    }
    check(count($labels) > 100 && $left === [], 'Z9 no summary line and no list keeps a code in it: ' . implode(' | ', array_slice($left, 0, 8)));
    $sentence = static fn (string $field, array $counts): string => YSCwciReportText::line($row('field_summary', '', $fieldsClass::summary($field, $counts)));
    $bindLine = $sentence('fulfillment_bind', ['imported' => 3, 'import_bind_failed' => 2, 'brand_new_code' => 1]);
    check(str_contains($bindLine, '核心沒有綁定 2 筆（新站綁定收件資料沒有成功）') && str_contains($bindLine, '核心沒有綁定 1 筆（原因代碼 brand_new_code，' . $ask . '）')
        && str_contains($sentence('pickup_store', ['brand_new_code' => 4]), '其他原因 4 筆（原因代碼 brand_new_code，' . $ask . '）'), 'Z10 a summary whose reason has no label of its own gets the reason in words: ' . $bindLine);
    $shop = '規格選項名稱寫法不同的商品：尺寸（color）、other（s_m）。';
    check(YSCwciReportText::line($row('field_summary', '', $shop, ['list' => 'option_names', 'ids' => ['1']])) === $shop
        && YSCwciReportText::line($row('field_summary', '', '會員角色 shop_manager：匯出 3 位；略過 1 位（能管理商店 1 位）。')) === '會員角色 商店經理：匯出 3 位；略過 1 位（能管理商店 1 位）。'
        && YSCwciReportText::line($row('field_summary', '', '會員角色 vip_gold：匯出 3 位。')) === '會員角色 vip_gold：匯出 3 位。',
        'Z11 a list keeps the store\'s own words; the built-in roles are named in Chinese, a role the store made keeps its name');
    $failed = $row('job', '', 'job_batch_failed（RuntimeException）：匯入執行途中出錯，這一批沒有做完。下一步：再按一次「執行下一批」。', [], 31);
    $source = $row('job', '', 'source_conflict：這份套件和之前匯入的不是同一個舊站（套件的 manifest 裡有 source.site_url_hash）。', [], 32);
    check(YSCwciReportText::line($failed) === '匯入執行途中出錯，這一批沒有做完。下一步：再按一次「執行下一批」。' && YSCwciReportText::line($source) === '這份套件和之前匯入的不是同一個舊站。', 'Z12 a failed job starts with what happened, not with a code');

    // 較早的版本寫下的失敗列：句尾那句店家做不到，後面還接著錯誤碼、資料表與位置。畫面換成做得到的下一步，代碼那一串放 CSV 的「代碼」欄。
    $fact = '這一批處理到一半出錯，工作已停止並標記為失敗，不會再排下一批。';
    $tail = '錯誤碼：1062、SQLSTATE 23000；資料表：wp_ys_wc_migration_jobs；欄位：order_id、id；位置：OrderImporter.php:120';
    $older = $row('job', '', 'job_batch_failed（RuntimeException）：' . $fact . '請依錯誤碼、資料表與位置排除原因後重新建立工作。' . $tail, ['reason' => 'job_batch_failed', 'exception' => 'RuntimeException'], 30);
    check(YSCwciReportText::line($older) === $fact . '下一步：再匯一次（打包的工作就再打包一次），已匯入的不會重複建；還是失敗，請下載這份報告的 CSV，交給技術人員。',
        'Z20 a failed job written by an earlier version reads the same way: a next step the store can take, no codes, table or file:line: ' . YSCwciReportText::line($older));
    $olderCell = str_getcsv(explode("\r\n", YSCwciReportText::csv([$older]))[1] ?? '', ',', '"', '');
    check(($olderCell[4] ?? '') === 'job_batch_failed RuntimeException | ' . $tail && !str_contains($olderCell[3] ?? '', '1062'), 'Z21 its codes, table, columns and file:line are in the CSV code column: ' . ($olderCell[4] ?? ''));
    check(YSCwciReportText::line($row('job', '', '這份檔案讀不到。位置：舊站的匯出夾。')) === '這份檔案讀不到。位置：舊站的匯出夾。', 'Z22 only the list of codes is taken out, not a sentence that happens to use the same word');

    $summaryRow = $row('field_summary', '', $fieldsClass::summary('pickup_store', ['id_missing' => 2, 'not_text' => 1]), [], 33);
    $lines = explode("\r\n", YSCwciReportText::csv([$failed, $summaryRow, $row('subscription', '97', 'created:fulfillment_bound(shipping 60.00, woo 60.00)', ['ys_id' => 31], 34), $row('order', '9', 'brand_new_code', [], 35)]));
    $cell = static function (int $line) use (&$lines): string { return str_getcsv($lines[$line] ?? '', ',', '"', '')[4] ?? '-'; };
    check($cell(1) === 'job_batch_failed RuntimeException' && $cell(2) === 'id_missing,not_text' && $cell(3) === 'created:fulfillment_bound(shipping 60.00, woo 60.00)' && $cell(4) === 'brand_new_code',
        'Z13 the codes are in the CSV\'s own column for the technician, also the ones taken out of a sentence: ' . $cell(1) . ' / ' . $cell(2));
    // 畫面把細節裡的原因也換成中文了，技術人員要的那個代碼寫在「代碼」欄後面；沒有出錯的值不寫。
    $lines = explode("\r\n", YSCwciReportText::csv([
        $row('order', '8', 'pickup_store_unmapped', ['reason' => 'id_missing', 'ys_order_id' => 5], 36),
        $row('subscription', '95', 'hold_rejected:import_gate_not_fresh', ['trash' => 'not_trashed', 'trash_code' => 'subscription_renewal_locked', 'next_step' => '請立刻處理。', 'ys_id' => 29], 37),
        $row('subscription', '97', 'created', ['line_options' => 'ext_invalid', 'invoice' => 'invoice_invalid', 'invoice_reason' => 'tax_id:tax_id', 'ys_id' => 31], 38),
        $row('subscription', '98', 'created', ['line_options' => 'missing', 'invoice' => 'imported', 'invoice_reason' => '', 'ys_id' => 32], 39),
        $row('order', '9', 'pickup_store_unmapped', ['reason' => '某人 0912345678'], 40),
    ]));
    check([$cell(1), $cell(2), $cell(3), $cell(4), $cell(5)] === ['pickup_store_unmapped | reason=id_missing', 'hold_rejected:import_gate_not_fresh | trash_code=subscription_renewal_locked',
        'created | line_options=ext_invalid invoice=invoice_invalid invoice_reason=tax_id:tax_id', 'created', 'pickup_store_unmapped'],
        'Z16 a reason kept in the details is in the code column too, and only when it is a code: ' . implode(' / ', [$cell(1), $cell(2), $cell(3), $cell(4), $cell(5)]));
    $sentenceOf = static fn (string $code, array $context = []): string => YSCwciReportText::line($row('subscription', '93', $code, $context));
    $odd = [
        $sentenceOf('blocked:core_write_failed') === '沒有匯入（舊站訂閱編號 93）：新站建立這筆訂閱沒有成功。下一步：用同樣的設定再匯一次；還是失敗，請把這一列交給技術人員',
        $sentenceOf('hold_rejected:import_gate_ended', ['trash' => 'not_trashed', 'trash_code' => 'subscription_trashed']) === '沒能放進匯入閘門：這筆訂閱的結束日已經到了。沒能移到訂閱垃圾桶：新站回的結果讀不懂',
        $sentenceOf('existing:rebuild_refused', ['next_step' => '重建沒有做：舊站這次匯出的收件資料和新站這筆不同，匯入不能改收件資料。']) === '之前已經匯入過。重建沒有做：舊站這次匯出的收件資料和新站這筆不同，匯入不能改收件資料',
        str_ends_with($sentenceOf('created:fulfillment_not_bound(import_fulfillment_bound_different)'), '收件資料沒有綁定：之前已經綁定過不同的收件資料，要改請到新站的訂閱頁改'),
        str_ends_with($sentenceOf('created:fulfillment_not_bound(recipient_name_missing)'), '沒有收件人姓名；處理好之後用「忽略已匯入」再匯一次就會綁定'),
        str_ends_with($sentenceOf('created:renewal_shipping_fixed(?)'), '續約運費固定成舊站的金額'),
        str_contains($sentenceOf('created', ['invoice' => 'invoice_invalid', 'invoice_reason' => 'tax_id:tax_id']), '發票：沒有帶過來（統一編號不對），'),
        str_contains($sentenceOf('created', ['invoice' => 'invoice_invalid', 'invoice_reason' => 'buyer_name:length']), '發票：沒有帶過來（公司抬頭：太長），'),
    ];
    check(!in_array(false, $odd, true), 'Z17 the sentence does not say more than what happened: a failed write is not "cannot be imported", "moved to the trash" is not said when it was not, a second import is not promised to help when it will not ('
        . implode(',', array_map('intval', $odd)) . ')');
    $codesClass = '\YangSheep\YsCartWooImport\Database\YSCwciReportCodes';
    $open = [];
    foreach (['renewal_shipping_fixed_write_unknown' => '新站沒有回報續約運費寫進去沒有，請到新站的訂閱頁看', 'import_gate_write_unknown' => '新站沒有回報寫進去沒有，請到新站的訂閱頁看',
        'subscription_cancel_unverified' => '新站沒有回報取消成功沒有，請到新站的訂閱頁看', 'subscription_cancelled_trash_write_unverified' => '新站沒有回報移到垃圾桶沒有，請到新站的訂閱頁看',
        'subscription_renewal_money_unconfirmed' => '新站沒有回報續約單收到款沒有，請到新站的訂單頁看', 'subscription_trash_write_unverified' => '新站沒有回報移到垃圾桶沒有，請到新站的訂閱頁看'] as $code => $says) {
        if (!str_contains($codesClass::reason($code), $says)) { $open[] = $code . ' => ' . $codesClass::reason($code); }
    }
    check($open === [], 'Z18 when the new store did not answer, the row says what it did not answer and which page to look at: ' . implode(' | ', $open));
    $layer = YSCwciReportText::line($row('product', '5', 'temperature_unproven:default', ['next_step' => \YangSheep\YsCartWooImport\YsCart\YSCwciTemperatureAssigner::RERUN_NOTE]));
    $paid = YSCwciReportText::line($row('order', '9', 'review:on_hold'));
    $olderLayer = YSCwciReportText::line($row('product', '5', 'temperature_unproven:default', ['next_step' => '溫層寫入結果未證實，這一批已停下。請換新程序用同參數重跑：後台按「執行下一批」，或再跑一次 wp ys-wc-import job-run <工作編號>；會先用同一組商品、規格、溫層重送，再接著匯入下一筆。']));
    check($layer === '新站沒有回報溫層寫進去沒有（預設溫層）：下一步：這一批已停下。請按「執行下一批」，會先把同一筆重寫一次，再接著匯入。' && $olderLayer === $layer
        && str_starts_with($paid, '舊站沒有寫清楚付款了沒有，匯成「訂單異常」待對帳') && str_contains($paid, '下一步：請向金流或顧客確認。'), 'Z19 the same for a storage layer and for an order whose payment the old store leaves open: ' . $layer . ' / ' . $paid);
    $private = YSCwciReportText::line($row('subscription', '94', 'existing:released_kept', ['next_step' => '請聯絡 buyer@example.invalid 或 0912-345-678。', 'recipient_name' => '某收件人', 'billing_phone' => '0912345678', 'customer_note' => '放門口']));
    check(!str_contains($private, '@') && !str_contains($private, '0912') && !str_contains($private, '某收件人') && !str_contains($private, '放門口') && str_contains($private, '（Email 不列出）'),
        'Z14 a subscription row never shows an email, a phone number or a detail nobody listed');
    check(!str_contains($importer, 'hold_rejected 那一列') && str_contains($importer, '寫「沒能放進匯入閘門」的那一列') && YSCwciReportText::ENTITIES['download_permission'] === '下載權限',
        'Z15 the stop message names the report row in the words the report uses');

    $routes = (string)file_get_contents($root . '/src/Rest/RestController.php');
    check((bool)preg_match("#'/jobs/\(\?P<id>\\\\d\+\)/errors-csv', \[\s*'methods' => 'GET',\s*'callback' => \[new JobController\(\), 'getErrorsCsv'\],\s*'permission_callback' => \[Permission::class, 'admin'\],#", $routes)
        && str_contains($routes, "'args' => ['page' => ['type' => 'integer', 'minimum' => 1, 'required' => false]],"),
        'G6 the CSV route needs the same admin permission as the report; the report route takes a page number');

    echo "Report view: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
