<?php
/**
 * 後台「匯入報告／錯誤」：每一列一句店家看得懂的話（不丟 JSON、不寫客戶個資）、超過 200 列翻頁、整份下載 CSV。
 *   T 一句話：原因代碼換成說明、細節寫成「名稱：值」；本來就是一句話的照用；認不得的代碼照寫。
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

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/YSCwciFieldReport.php', 'Database/ErrorRepository.php', 'Database/YSCwciReportText.php', 'Rest/JobController.php',
        'YsCart/YSCwciMigrationFields.php'] as $file) {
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
    check($line === '訂單品項的商品不在商品匯出裡，新站匯入時這個品項對不到商品：情況：沒有匯出；原因：type:grouped；名稱：禮盒；舊站訂單編號：1001',
        'T1 a code row reads as a sentence with each detail as name and value; empty details are left out');
    check(YSCwciReportText::line($row('field_summary', '', '美安訂單：新增 2 張。', ['meian' => 'orders'])) === '美安訂單：新增 2 張。',
        'T2 a row that is already a sentence is shown as it is');
    check(YSCwciReportText::line($row('coupon', '20003', 'coupon_skipped:expired')) === '這張優惠券沒有匯出（已過期）'
        && YSCwciReportText::line($row('variant', '7', 'variant_terms:trial,sign_up_fee', ['ys_variant_id' => 31])) === '規格的訂閱條件新站沒有對應的部分（trial,sign_up_fee）：新站規格編號：31'
        && YSCwciReportText::line($row('order', '7', 'some_new_code', ['flag' => true])) === '代碼 some_new_code：flag：是',
        'T3 the part after a colon is explained too; a code this side does not know is still shown');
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
        && str_contains($private, '原因：id_invalid_chars') && str_contains($private, '（電話不列出）') && str_contains($private, '（Email 不列出）'),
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
    check(($lines[1] ?? '') === '"11","商品","50","這個商品沒有匯出（這個類型不匯出）：類型：grouped；名稱：禮盒 組","product_skipped:unsupported_type","2026-12-23 10:00:00"',
        'C2 each row has the kind in Chinese, the sentence, the code and the time; line breaks become spaces');
    check(str_contains($lines[2] ?? '', '"\'=HYPERLINK(""x"")"') && !str_contains($csv, '@'),
        'C3 a cell that would start a spreadsheet formula gets a leading quote; quotes are doubled; no email in the file');
    check(($lines[4] ?? '') === '"","","","報告共 5 列，這份只放前 3 列。","",""', 'C4 when the rows given are fewer than the report the last row says so');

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
        && ($page3['rows'][0]['text'] ?? '') === '超商門市沒有對到：原因：r401' && ($db->prepared[0][1][3] ?? null) === 400,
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
    check(str_contains($missing, '草稿') && str_contains($missing, '欄位：原價、價格。下一步：到舊站補上價格') && str_contains($required, '不是數字') && str_contains($required, '原價、特價、價格')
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

    $routes = (string)file_get_contents($root . '/src/Rest/RestController.php');
    check((bool)preg_match("#'/jobs/\(\?P<id>\\\\d\+\)/errors-csv', \[\s*'methods' => 'GET',\s*'callback' => \[new JobController\(\), 'getErrorsCsv'\],\s*'permission_callback' => \[Permission::class, 'admin'\],#", $routes)
        && str_contains($routes, "'args' => ['page' => ['type' => 'integer', 'minimum' => 1, 'required' => false]],"),
        'G6 the CSV route needs the same admin permission as the report; the report route takes a page number');

    echo "Report view: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
