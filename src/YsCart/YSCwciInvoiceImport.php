<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 舊站的電子發票（Giveme、光貿）匯成新站的紀錄：訂單上的買受人與載具欄位，加上一列發票紀錄（已開立或已作廢）。
 *
 * 只記已經發生的事：不呼叫發票平台、不重新開立；新站看到這張單已有開立中的發票，就不會再開第二張。
 * 兩家外掛的欄位用同一張對照表（SOURCES）：載具代碼各家不同，開立狀態兩家同一套（STATUSES）。之後加別家只加一列。
 * 先看開立類型再讀欄位：個人只讀載具，公司只讀統編與抬頭，捐贈只讀捐贈碼（舊站表單預設的捐贈碼留在個人、公司的單上，不是捐贈）。
 * 報告只寫原因碼，不寫發票號碼、統編、載具號碼或抬頭。
 */
final class YSCwciInvoiceImport
{
    /** 舊套件沒有 provider 欄位：那時只匯出 Giveme。 */
    public const PROVIDER = 'giveme';
    private const YS_INVOICE = '\\YangSheep\\Ecommerce\\Models\\YSInvoice';
    /** 核心 3.0.4「店家已在電子發票平台手動開立」標記（YSInvoiceManualIssueMark::META_KEY）。 */
    private const YS_MANUAL_MARK = '\\YangSheep\\Ecommerce\\Invoice\\YSInvoiceManualIssueMark';
    public const MANUAL_MARK_KEY = '_ys_invoice_manual_issued';

    /**
     * 各家外掛的載具代碼 → 核心的載具類型（空字串＝一般個人發票，沒有載具）。
     * Giveme：0 會員載具、1 手機條碼、2 自然人憑證。光貿：amego 會員載具（號碼是顧客 Email）、3J0002 手機條碼、CQ0001 自然人憑證、print 紙本。
     */
    private const SOURCES = [
        'giveme' => ['carriers' => ['0' => 'member', '1' => 'mobile', '2' => 'cdc']],
        'amego' => ['carriers' => ['amego' => 'member', '3J0002' => 'mobile', 'CQ0001' => 'cdc', 'print' => '']],
    ];

    /** 兩家外掛的開立狀態 → 新站怎麼記。空白（還沒處理過）算未開立。 */
    private const STATUSES = [
        'issued' => 'issued',
        'void' => 'voided',
        'void-failed' => 'void_failed',
        'unissue' => 'unissued',
        'notissue' => 'unissued',
        '' => 'unissued',
        'issue-failed' => 'failed',
    ];

    /** 核心發票與訂單欄位的長度上限。 */
    private const MAX = ['carrier_number' => 64, 'tax_id' => 20, 'buyer_name' => 255, 'donate_code' => 20];
    /** 舊站作廢沒有成功、發票仍有效時寫在紀錄上的說明。 */
    public const VOID_FAILED_NOTE = '原網站作廢失敗，發票仍有效';
    /** 舊站作廢重開：之前匯入的號碼改成已作廢時寫在那一列的說明（新號碼另寫一列）。 */
    public const NUMBER_CHANGED_NOTE = '原網站已作廢重開，新號碼另列一筆';
    /** 舊站開票失敗、照原樣匯入時寫在訂單上的匯入備註。 */
    public const FAILED_NOTE = '匯入：舊網站的電子發票開立失敗（沒有開出發票），照原樣匯入，新站不會自動開立這張單的發票。'
        . '要由新站開立，請先在發票區按「取消標記」，再按「手動開立發票」。';
    /** 匯入寫的發票列的 raw_response（新站自己開的不是這個值）。 */
    private const IMPORTED_SOURCE = '{"source":"woocommerce"}';

    /**
     * 訂單上的發票欄位（買受人、載具、統編、捐贈碼）。
     *
     * @return array{code: string, columns: array<string, string>} code：ready／missing／type_unrecognized／value_invalid／provider_unrecognized
     */
    public static function orderColumns(mixed $invoice): array
    {
        $choice = self::choice($invoice);
        if ($choice['code'] !== 'ready') {
            return ['code' => $choice['code'], 'columns' => []];
        }

        return ['code' => 'ready', 'columns' => array_combine(
            ['invoice_type', 'invoice_buyer_type', 'invoice_carrier_type', 'invoice_carrier_id', 'invoice_tax_id', 'invoice_buyer_name', 'invoice_donate_code'],
            array_values(self::profile($choice))
        )];
    }

    /**
     * 訂閱收件資料的發票段（核心 YSSubscriptionImportInvoice::KEYS 七個鍵、同一個順序）；套件沒有合格的選擇回 null。
     *
     * @return array<string, string>|null
     */
    public static function subscriptionInvoice(mixed $invoice): ?array
    {
        $choice = self::choice($invoice);

        return $choice['code'] === 'ready' ? self::profile($choice) : null;
    }

    /**
     * 舊站的選擇被改成一般個人發票的原因（逐筆報告用）；沒改是空字串。
     * donate_code_invalid、mobile_barcode_invalid、cdc_invalid、member_carrier_missing、carrier_type_unrecognized。
     */
    public static function choiceChange(mixed $invoice): string
    {
        return self::choice($invoice)['changed'];
    }

    /**
     * 欄位摘要「開立方式」的代碼：choice_member／choice_mobile／choice_cdc／choice_donate／choice_company／choice_personal；
     * 沒有合格的選擇回 null（不計）。
     */
    public static function choiceCode(mixed $invoice): ?string
    {
        $choice = self::choice($invoice);
        if ($choice['code'] !== 'ready') {
            return null;
        }

        return 'choice_' . match (true) {
            $choice['kind'] === 'b2b' => 'company',
            $choice['kind'] === 'donate' => 'donate',
            $choice['carrier'] !== '' => $choice['carrier'],
            default => 'personal',
        };
    }

    /**
     * 欄位摘要「舊站的發票狀態」的代碼，筆數和舊站對得上：source_issued／source_voided／source_void_failed／
     * source_unissued／source_failed／source_unrecognized；套件沒有發票資料是 missing。
     */
    public static function sourceCode(mixed $invoice): string
    {
        return is_array($invoice) ? 'source_' . (self::STATUSES[self::text($invoice['status'] ?? '')] ?? 'unrecognized') : 'missing';
    }

    /** 舊站的開立狀態，給報告列：只收英數、底線、連字號，其他寫成 other。 */
    public static function sourceStatus(mixed $invoice): string
    {
        $status = is_array($invoice) ? self::text($invoice['status'] ?? '') : '';

        return preg_match('/^[A-Za-z0-9_-]{1,30}\z/', $status) === 1 ? $status : 'other';
    }

    /**
     * 舊站開票失敗（issue-failed）：照原樣匯入，新站不自動開、不補開、不算進漏開提醒（寫核心的手動開立標記）。
     * 號碼有沒有都一樣：光貿作廢後重開失敗會留著舊號碼，那張已經作廢或還有效分不出來，也不能讓新站自己開。
     */
    public static function sourceFailed(array $record): bool
    {
        $invoice = $record['invoice'] ?? null;

        return is_array($invoice) && self::text($invoice['status'] ?? '') === 'issue-failed';
    }

    /**
     * 匯入加的手動開立標記（payment_detail 頂層鍵）：$add 為真時在沒有標記的單加上，並加一則匯入備註；
     * $add 為假時只拿掉匯入加的（店家自己標的不動），匯入那則備註一起拿掉。回傳新的 payment_detail；沒變就原樣回傳。
     *
     * 店家按過核心的「取消標記」（核心只拿掉標記、備註留著）：匯入備註在、標記不在，就不再加回去，店家要由新站開立。
     * 匯入自己拿掉標記時備註也拿掉，所以「備註在、標記不在」只會是店家取消的。
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    public static function withHold(array $detail, bool $add): array
    {
        $key = self::markKey();
        $mark = $detail[$key] ?? null;
        $ours = is_array($mark) && ($mark['source'] ?? null) === 'woocommerce';
        $notes = is_array($detail['notes'] ?? null) ? $detail['notes'] : [];
        $existing = array_map(static fn ($n): string => is_array($n) ? (string)($n['note'] ?? '') : '', $notes);
        if (!$add) {
            if ($ours) {
                unset($detail[$key]);
                if (in_array(self::FAILED_NOTE, $existing, true)) {
                    $detail['notes'] = array_values(array_filter($notes, static fn ($n): bool => !is_array($n) || ($n['note'] ?? null) !== self::FAILED_NOTE));
                }
            }

            return $detail;
        }
        if (is_array($mark) && is_string($mark['at'] ?? null)) {
            return $detail;
        }
        if (!array_key_exists($key, $detail) && in_array(self::FAILED_NOTE, $existing, true)) {
            return $detail; // 店家取消過匯入加的標記：不加回
        }
        $now = function_exists('current_time') ? (string)current_time('mysql') : gmdate('Y-m-d H:i:s');
        $detail[$key] = ['user_id' => 0, 'at' => $now, 'source' => 'woocommerce'];
        if (!in_array(self::FAILED_NOTE, $existing, true)) {
            $notes[] = ['note' => self::FAILED_NOTE, 'type' => 'info', 'time' => $now];
        }
        $detail['notes'] = $notes;

        return $detail;
    }

    /** 套件裡這張單有沒有發票號碼（沒有就不用開交易）。 */
    public static function hasNumber(array $record): bool
    {
        return is_array($record['invoice'] ?? null) && self::text($record['invoice']['number'] ?? '') !== '';
    }

    /**
     * 不用讀資料庫就知道不寫紀錄的原因：missing、provider_unrecognized、status_unrecognized、number_invalid、
     * status_unclear（號碼在、狀態卻是未開立或開票失敗）；要寫紀錄回 null。
     */
    public static function precheck(array $record): ?string
    {
        $invoice = $record['invoice'] ?? null;
        if (!is_array($invoice)) {
            return 'missing';
        }
        if (!isset(self::SOURCES[self::provider($invoice)])) {
            return 'provider_unrecognized';
        }
        $state = self::STATUSES[self::text($invoice['status'] ?? '')] ?? null;
        if ($state === null) {
            return 'status_unrecognized';
        }
        $number = self::text($invoice['number'] ?? '');
        if ($number === '') {
            return 'missing';
        }
        if (preg_match('/^[A-Z]{2}-?[0-9]{8}\z/', $number) !== 1) {
            return 'number_invalid';
        }

        return in_array($state, ['unissued', 'failed'], true) ? 'status_unclear' : null;
    }

    /**
     * 寫這張單的發票紀錄。要在交易裡呼叫：回 write_failed 時呼叫端丟例外回復。
     *
     * 號碼合格就寫紀錄：開立類型認不得或買受人內容不合格時，買受人、載具、統編、捐贈碼留空（imported_without_buyer）。
     * 新站擋住第二張發票靠的是這一列在，買受人欄位只是顯示用。發票列的 provider 照舊站外掛（giveme、amego）：
     * 新站之後作廢這張（取消、退款）會照這一列的 provider 送到那家平台。
     *
     * 舊站作廢重開（套件是另一個號碼，已開立或之後又作廢；新站有之前匯入、仍開立中的舊號碼）：覆蓋模式把舊號碼那一列改成
     * 已作廢、註明 NUMBER_CHANGED_NOTE，再寫新號碼（number_changed）；忽略模式不動，回 number_changed_kept。新站自己開的發票不動
     * （套件是已開立的回 kept_existing；已作廢的照記）。改的都只是新站的紀錄，不呼叫發票平台：舊號碼在舊站已經作廢了。
     *
     * @param bool $followSource 覆蓋模式：之前匯入的那一列跟著舊站改（作廢、作廢重開；只往作廢的方向改）
     * @return string imported／imported_without_buyer／number_changed／already_imported／status_updated／kept_existing／
     *                number_changed_kept／missing／number_invalid／status_unclear／status_unrecognized／provider_unrecognized／
     *                core_missing／write_failed
     */
    public static function write(int $orderId, array $record, bool $followSource): string
    {
        $skip = self::precheck($record);
        if ($skip !== null) {
            return $skip;
        }
        $invoice = (array)$record['invoice'];
        $number = self::text($invoice['number'] ?? '');
        $choice = self::choice($invoice);
        $withoutBuyer = in_array($choice['code'], ['type_unrecognized', 'value_invalid'], true); // choice() 已把買受人欄位清空
        $class = self::YS_INVOICE;
        if ($orderId <= 0 || !class_exists($class) || !method_exists($class, 'create') || !method_exists($class, 'find_by_order')) {
            return 'core_missing';
        }

        $sourceStatus = self::STATUSES[self::text($invoice['status'] ?? '')];
        $status = $sourceStatus === 'voided' ? 'voided' : 'issued';
        $voidedAt = $status === 'voided' ? self::local(self::text($invoice['voided_at'] ?? '')) : null;
        $payment = is_array($record['payment'] ?? null) ? $record['payment'] : [];
        $issuedAt = self::local(self::text($invoice['issued_at'] ?? ''))
            ?? self::local((string)($payment['paid_at'] ?? ''))
            ?? self::local((string)($record['created_at'] ?? ''))
            ?? current_time('mysql');
        $readFailed = false;
        $rows = $class::find_by_order($orderId, $readFailed);
        if ($readFailed) {
            return 'write_failed';
        }
        foreach ($rows as $row) {
            if ((string)($row->invoice_number ?? '') !== $number) {
                continue;
            }
            if ((string)($row->status ?? '') === $status) {
                return self::leftoverOldNumber($class, $rows, $number, $issuedAt, $followSource);
            }
            if ($followSource && self::imported($row) && $status === 'voided' && (string)($row->status ?? '') === 'issued') {
                return $class::update((int)$row->id, ['status' => 'voided', 'voided_at' => $voidedAt]) ? 'status_updated' : 'write_failed';
            }

            return 'kept_existing';
        }
        // 新站已經有開立中（或排隊開立）的另一個號碼（核心一張單只能有一張作用中的發票）。套件這個號碼不論已開立或已作廢
        // （作廢重開之後又作廢），之前匯入的舊號碼在舊站都已經作廢了。
        $replace = [];
        foreach ($rows as $row) {
            if (!in_array((string)($row->status ?? ''), ['issued', 'pending'], true)) {
                continue;
            }
            if (!self::imported($row)) {
                if ($status === 'voided') {
                    continue; // 已作廢的號碼跟新站自己開的不衝突，照記
                }
                return 'kept_existing'; // 新站自己開的：不動，兩邊各有一張有效發票，要有人作廢其中一張（逐筆報告）
            }
            if (!$followSource || (string)($row->status ?? '') !== 'issued') {
                return 'number_changed_kept';
            }
            $replace[] = $row;
        }
        // 舊號碼在舊站已經作廢（作廢重開）：先把新站那一列改成已作廢，作廢時間記新號碼的開立時間。
        foreach ($replace as $row) {
            if (!$class::update((int)$row->id, ['status' => 'voided', 'voided_at' => $issuedAt, 'error_message' => self::NUMBER_CHANGED_NOTE])) {
                return 'write_failed';
            }
        }

        $billing = OrderMapper::mapAddress(is_array($record['billing'] ?? null) ? $record['billing'] : []);
        $company = $choice['kind'] === 'b2b';
        $carrier = $choice['carrier'];
        $total = self::text($invoice['total'] ?? '');
        $orderTotal = is_array($record['prices'] ?? null) ? ($record['prices']['total'] ?? 0) : 0;
        $id = (int)$class::create([
            'order_id' => $orderId,
            'provider' => self::provider($invoice),
            'invoice_number' => $number,
            'issue_type' => $company ? 'b2b_company' : ($choice['kind'] === 'donate' ? 'b2c_donate' : ($carrier !== '' ? 'b2c_carrier' : 'b2c_personal')),
            'buyer_type' => $company ? 'company' : 'personal',
            'buyer_name' => $company ? $choice['buyer_name'] : (string)($billing['name'] ?? ''),
            'buyer_email' => (string)($billing['email'] ?? ''),
            'buyer_tax_id' => $company ? $choice['tax_id'] : null,
            'carrier_type' => $carrier !== '' ? $carrier : null,
            'carrier_id' => $carrier !== '' && $carrier !== 'donate' ? $choice['carrier_number'] : null,
            'donate_code' => $choice['kind'] === 'donate' ? $choice['donate_code'] : null,
            'total_amount' => is_numeric($total) ? (float)$total : (float)(is_numeric($orderTotal) ? $orderTotal : 0),
            'tax_amount' => 0,
            'status' => $status,
            'issued_at' => $issuedAt,
            'voided_at' => $voidedAt,
            'raw_response' => self::IMPORTED_SOURCE,
            'error_message' => $sourceStatus === 'void_failed' ? self::VOID_FAILED_NOTE : null,
        ]);
        if ($id <= 0) {
            return 'write_failed';
        }
        // 建立時間用開立時間：發票列表照舊站的先後排。核心的 update() 不改 created_at，直接寫這一列。
        global $wpdb;
        if ($wpdb->update($class::table(), ['created_at' => $issuedAt, 'updated_at' => $issuedAt], ['id' => $id]) === false) {
            return 'write_failed';
        }

        return $replace !== [] ? 'number_changed' : ($withoutBuyer ? 'imported_without_buyer' : 'imported');
    }

    /**
     * 套件的號碼已經在、狀態也一樣：再看一次這張單上有沒有之前匯入、還是已開立的別的號碼。
     * 上一次覆蓋模式換號碼時，改舊號碼那一句被收回、新增新號碼那一句留下來（交易途中連線換過），就會是這個樣子；
     * 舊號碼在舊站早就作廢了。覆蓋模式照作廢重開改成已作廢、回 number_changed；忽略模式不動、回 number_changed_kept（逐筆列）。
     * 沒有這種列回 already_imported。
     *
     * @param list<object> $rows
     */
    private static function leftoverOldNumber(string $class, array $rows, string $number, string $issuedAt, bool $followSource): string
    {
        $leftover = array_filter($rows, static fn (object $row): bool => (string)($row->invoice_number ?? '') !== $number
            && (string)($row->status ?? '') === 'issued' && self::imported($row));
        if ($leftover === []) {
            return 'already_imported';
        }
        if (!$followSource) {
            return 'number_changed_kept';
        }
        foreach ($leftover as $row) {
            if (!$class::update((int)$row->id, ['status' => 'voided', 'voided_at' => $issuedAt, 'error_message' => self::NUMBER_CHANGED_NOTE])) {
                return 'write_failed';
            }
        }

        return 'number_changed';
    }

    /**
     * 刪掉這張單上匯入寫的發票列（新站自己開的不動）。給交易途中連線換過、這張新單已經收掉或沒有留下時用：
     * 那張單是這次交易才建的，上面匯入寫的列只會是這次寫的，留著會變成指向不存在訂單的發票，重跑後同一個號碼兩列。
     * 核心沒有刪發票的方法，直接刪表。沒有發票模型回 true（沒有要刪的）；刪除那一句失敗回 false。
     */
    public static function dropImported(int $orderId): bool
    {
        $class = self::YS_INVOICE;
        if ($orderId <= 0 || !class_exists($class) || !method_exists($class, 'table')) {
            return true;
        }
        global $wpdb;
        $table = $class::table();

        return $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE order_id = %d AND raw_response = %s", $orderId, self::IMPORTED_SOURCE)) !== false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名來自核心模型。
    }

    /**
     * 公司戶的統編不是 8 位數字（空白也算）：照樣帶成公司戶、不擋匯入，報告逐筆列（新站開立時發票平台會拒絕）。
     * 只驗位數，不驗檢核碼。
     */
    public static function taxIdInvalid(mixed $invoice): bool
    {
        $choice = self::choice($invoice);

        return $choice['code'] === 'ready' && $choice['kind'] === 'b2b' && preg_match('/^[0-9]{8}\z/', $choice['tax_id']) !== 1;
    }

    /** 這一列是之前匯入寫的（raw_response 的來源是 woocommerce）；新站自己開的不是。 */
    private static function imported(object $row): bool
    {
        $decoded = json_decode((string)($row->raw_response ?? ''), true);

        return is_array($decoded) && ($decoded['source'] ?? null) === 'woocommerce';
    }

    /**
     * 七個鍵（核心訂閱收件資料發票段的順序）：type、buyer_type、carrier_type、carrier_id、tax_id、buyer_name、donate_code。
     *
     * @param array{kind: string, carrier: string, carrier_number: string, tax_id: string, buyer_name: string, donate_code: string} $choice
     * @return array<string, string>
     */
    private static function profile(array $choice): array
    {
        $company = $choice['kind'] === 'b2b';
        $carrier = $choice['carrier'];

        return [
            'type' => 'electronic',
            'buyer_type' => $company ? 'company' : 'personal',
            'carrier_type' => $carrier,
            'carrier_id' => $carrier !== '' && $carrier !== 'donate' ? $choice['carrier_number'] : '',
            'tax_id' => $company ? $choice['tax_id'] : '',
            'buyer_name' => $company ? $choice['buyer_name'] : '',
            'donate_code' => $choice['kind'] === 'donate' ? $choice['donate_code'] : '',
        ];
    }

    /**
     * 讀懂舊站的開立選擇。先看開立類型，只讀這個類型用得到的欄位。
     * 改成一般個人發票（kind b2c、沒有載具）時 changed 記原因：捐贈碼只留數字後不是 3～7 位、手機條碼或自然人憑證格式不對、
     * 會員載具沒有號碼、載具代碼認不得。公司抬頭空白時用統編（同舊站外掛開立時的做法）。
     *
     * @return array{code: string, changed: string, kind: string, carrier: string, carrier_number: string, tax_id: string, buyer_name: string, donate_code: string}
     */
    private static function choice(mixed $invoice): array
    {
        $empty = ['changed' => '', 'kind' => '', 'carrier' => '', 'carrier_number' => '', 'tax_id' => '', 'buyer_name' => '', 'donate_code' => ''];
        if (!is_array($invoice)) {
            return ['code' => 'missing'] + $empty;
        }
        $carriers = self::SOURCES[self::provider($invoice)]['carriers'] ?? null;
        if ($carriers === null) {
            return ['code' => 'provider_unrecognized'] + $empty;
        }
        $kind = self::text($invoice['type'] ?? '');
        if ($kind === '') {
            return ['code' => 'missing'] + $empty;
        }
        if (!in_array($kind, ['b2c', 'b2b', 'donate'], true)) {
            return ['code' => 'type_unrecognized'] + $empty;
        }
        $code = $kind === 'b2c' ? self::text($invoice['carrier_type'] ?? '') : '';
        $carrier = $kind === 'donate' ? 'donate' : ($carriers[$code] ?? '');
        $keys = match (true) {
            $kind === 'b2b' => ['tax_id', 'buyer_name'],
            $kind === 'donate' => ['donate_code'],
            $carrier !== '' => ['carrier_number'],
            default => [],
        };
        $values = array_fill_keys(array_keys(self::MAX), '');
        foreach ($keys as $key) {
            $value = $invoice[$key] ?? '';
            if (!is_string($value) && !is_int($value)) {
                return ['code' => 'value_invalid'] + $empty;
            }
            $value = trim((string)$value);
            if (preg_match('/^[^\x00-\x1F\x7F]*\z/u', $value) !== 1 || mb_strlen($value, 'UTF-8') > self::MAX[$key]) {
                return ['code' => 'value_invalid'] + $empty;
            }
            $values[$key] = $value;
        }
        $changed = match (true) {
            $kind === 'b2c' && $code !== '' && !array_key_exists($code, $carriers) => 'carrier_type_unrecognized',
            $carrier === 'mobile' && preg_match('/^\/[0-9A-Z.+-]{7}\z/', $values['carrier_number']) !== 1 => 'mobile_barcode_invalid',
            $carrier === 'cdc' && preg_match('/^[A-Z]{2}[0-9]{14}\z/', $values['carrier_number']) !== 1 => 'cdc_invalid',
            $carrier === 'member' && $values['carrier_number'] === '' => 'member_carrier_missing',
            default => '',
        };
        if ($kind === 'donate') {
            $digits = (string)preg_replace('/[^0-9]+/', '', $values['donate_code']);
            $values['donate_code'] = $digits;
            $changed = preg_match('/^[0-9]{3,7}\z/', $digits) === 1 ? '' : 'donate_code_invalid';
        }
        if ($changed !== '') {
            return ['code' => 'ready', 'changed' => $changed, 'kind' => 'b2c', 'carrier' => ''] + array_fill_keys(array_keys(self::MAX), '');
        }
        if ($kind === 'b2b' && $values['buyer_name'] === '') {
            $values['buyer_name'] = $values['tax_id'];
        }

        return ['code' => 'ready', 'changed' => '', 'kind' => $kind, 'carrier' => $carrier] + $values;
    }

    /** 套件的發票外掛代號；舊套件沒有這一欄（只匯出 Giveme）。 */
    private static function provider(array $invoice): string
    {
        $provider = self::text($invoice['provider'] ?? '');

        return $provider === '' ? self::PROVIDER : $provider;
    }

    /** 手動開立標記的鍵：核心有這個類別就用核心的常數。 */
    private static function markKey(): string
    {
        $class = self::YS_MANUAL_MARK;

        return class_exists($class) && defined($class . '::META_KEY') ? (string)constant($class . '::META_KEY') : self::MANUAL_MARK_KEY;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string)$value) : '';
    }

    /** UTC 時間換成站台時間（核心發票的時間是站台時間）；讀不出來回 null。 */
    private static function local(string $value): ?string
    {
        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return null;
        }
        try {
            $zone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            unset($e);
            return null;
        }
    }
}
