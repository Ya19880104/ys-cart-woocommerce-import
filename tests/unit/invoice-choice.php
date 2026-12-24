<?php
/**
 * The e-invoice mapping table shared by Giveme and Amego (YSCwciInvoiceImport): carriers, statuses, the checks that turn a choice
 * into a plain personal invoice, the subscription's seven keys and the manual-issue mark used for invoices that failed at the source.
 * Pure functions: no database.
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $type): string { return '2026-12-22 20:00:00'; }

    require dirname(__DIR__, 2) . '/src/YsCart/YSCwciInvoiceImport.php';

    use YangSheep\YsCartWooImport\YsCart\YSCwciInvoiceImport as I;

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $a = static fn (array $over = []): array => array_replace(['provider' => 'amego', 'number' => '', 'status' => 'unissue', 'type' => 'b2c',
        'carrier_type' => '', 'carrier_number' => '', 'buyer_name' => '', 'tax_id' => '', 'donate_code' => ''], $over);
    $g = static fn (array $over = []): array => $a(['provider' => 'giveme'] + $over);
    $cols = static fn (array $invoice): array => I::orderColumns($invoice)['columns'];

    // ── carriers ──
    check(I::subscriptionInvoice($a(['carrier_type' => 'CQ0001', 'carrier_number' => 'AB12345678901234']))
        === ['type' => 'electronic', 'buyer_type' => 'personal', 'carrier_type' => 'cdc', 'carrier_id' => 'AB12345678901234', 'tax_id' => '', 'buyer_name' => '', 'donate_code' => '']
        && I::choiceCode($a(['carrier_type' => 'CQ0001', 'carrier_number' => 'AB12345678901234'])) === 'choice_cdc',
        'C1 Amego CQ0001 is a citizen certificate carrier; the seven keys in the core order');
    check(I::choiceChange($a(['carrier_type' => 'CQ0001', 'carrier_number' => 'AB1234'])) === 'cdc_invalid'
        && ($cols($a(['carrier_type' => 'CQ0001', 'carrier_number' => 'AB1234']))['invoice_carrier_type'] ?? 'x') === '', 'C2 a malformed citizen certificate: plain personal, reason cdc_invalid');
    check(I::choiceChange($g(['carrier_type' => '0', 'carrier_number' => ''])) === 'member_carrier_missing' && I::choiceCode($g(['carrier_type' => '0', 'carrier_number' => ''])) === 'choice_personal'
        && I::choiceCode($g(['carrier_type' => '0', 'carrier_number' => 'M1'])) === 'choice_member', 'C3 a member carrier without a number: plain personal');
    check(I::choiceChange($a(['carrier_type' => 'X9', 'carrier_number' => 'x'])) === 'carrier_type_unrecognized' && I::choiceChange($a(['carrier_type' => ''])) === ''
        && I::choiceChange($a(['carrier_type' => 'print'])) === '', 'C4 an unknown carrier code is listed; none or paper is simply a plain personal invoice');
    check(I::choiceChange($g(['carrier_type' => '1', 'carrier_number' => '/ABC123'])) === 'mobile_barcode_invalid'
        && I::choiceChange($a(['carrier_type' => '3J0002', 'carrier_number' => '/AB+-.9Z'])) === '', 'C5 a mobile barcode is / and 7 of A-Z 0-9 . + -');
    check(I::choiceChange($g(['carrier_type' => 'amego', 'carrier_number' => 'x@example.invalid'])) === 'carrier_type_unrecognized'
        && I::choiceChange($a(['carrier_type' => '1', 'carrier_number' => '/ABC1234'])) === 'carrier_type_unrecognized', 'C6 each plugin only knows its own carrier codes');

    // ── what each issue type reads ──
    check(I::orderColumns($a(['buyer_name' => str_repeat('名', 300), 'tax_id' => str_repeat('1', 30), 'donate_code' => str_repeat('9', 30)]))['code'] === 'ready',
        'R1 a personal invoice does not read the company or donation fields (leftovers do not make it invalid)');
    check(I::orderColumns($a(['type' => 'b2b', 'tax_id' => '12345675', 'buyer_name' => str_repeat('名', 300)]))['code'] === 'value_invalid'
        && I::orderColumns($a(['type' => 'donate', 'donate_code' => "12\n3"]))['code'] === 'value_invalid', 'R2 the fields the type uses are checked');
    check($cols($a(['type' => 'b2b', 'tax_id' => ' 12345675 ', 'buyer_name' => ' 某某公司 ', 'carrier_type' => 'amego', 'carrier_number' => 'x', 'donate_code' => '168']))
        === ['invoice_type' => 'electronic', 'invoice_buyer_type' => 'company', 'invoice_carrier_type' => '', 'invoice_carrier_id' => '', 'invoice_tax_id' => '12345675',
            'invoice_buyer_name' => '某某公司', 'invoice_donate_code' => ''], 'R3 a company: tax id and title only');
    check(I::choiceCode($a(['type' => 'donate', 'donate_code' => ' 1234567 '])) === 'choice_donate' && I::choiceChange($a(['type' => 'donate', 'donate_code' => '12345678'])) === 'donate_code_invalid'
        && I::choiceChange($a(['type' => 'donate', 'donate_code' => '12'])) === 'donate_code_invalid' && I::choiceChange($a(['type' => 'donate', 'donate_code' => '123'])) === '',
        'R4 a donation code keeps 3 to 7 digits');
    check(I::orderColumns($a(['provider' => 'ecpay']))['code'] === 'provider_unrecognized' && I::orderColumns(['type' => 'b2c'])['code'] === 'ready'
        && I::orderColumns(null)['code'] === 'missing' && I::subscriptionInvoice(null) === null && I::choiceCode($a(['type' => 'gift'])) === null,
        'R5 an unknown plugin is not read; an old package without a plugin name is Giveme');

    // ── statuses ──
    $codes = [];
    foreach (['issued', 'void', 'void-failed', 'unissue', 'notissue', '', 'issue-failed', 'success'] as $status) { $codes[] = I::sourceCode($a(['status' => $status])); }
    check($codes === ['source_issued', 'source_voided', 'source_void_failed', 'source_unissued', 'source_unissued', 'source_unissued', 'source_failed', 'source_unrecognized']
        && I::sourceCode(null) === 'missing', 'S1 one status table for both plugins; any other value is unrecognized');
    $pre = static fn (array $over): ?string => I::precheck(['invoice' => $a($over)]);
    check($pre(['number' => 'AB12345678', 'status' => 'issued']) === null && $pre(['number' => 'AB-12345678', 'status' => 'void']) === null
        && $pre(['number' => 'AB12345678', 'status' => 'issue-failed']) === 'status_unclear' && $pre(['number' => 'AB12345678', 'status' => 'notissue']) === 'status_unclear'
        && $pre(['number' => '', 'status' => 'issue-failed']) === 'missing' && $pre(['number' => '', 'status' => 'x']) === 'status_unrecognized'
        && $pre(['number' => 'ab12345678', 'status' => 'issued']) === 'number_invalid' && $pre(['provider' => 'ecpay', 'number' => 'AB12345678', 'status' => 'issued']) === 'provider_unrecognized'
        && I::precheck([]) === 'missing', 'S2 which rows are written without reading the database');
    check(I::sourceFailed(['invoice' => $a(['status' => 'issue-failed'])]) && !I::sourceFailed(['invoice' => $a(['status' => 'unissue'])]) && !I::sourceFailed([]),
        'S3 only issue-failed is a failed issue');
    check(I::sourceStatus($a(['status' => 'pending-x'])) === 'pending-x' && I::sourceStatus($a(['status' => 'a b'])) === 'other' && I::sourceStatus(null) === 'other',
        'S4 the status shown on a report line is a plain code or other');

    // ── the manual-issue mark ──
    $held = I::withHold(['source' => 'woocommerce', 'notes' => [['note' => 'n', 'type' => 'info', 'time' => 't']]], true);
    check($held['_ys_invoice_manual_issued'] === ['user_id' => 0, 'at' => '2026-12-22 20:00:00', 'source' => 'woocommerce'] && count($held['notes']) === 2
        && $held['notes'][1] === ['note' => I::FAILED_NOTE, 'type' => 'info', 'time' => '2026-12-22 20:00:00'], 'H1 the mark (user 0, from the import) and one note');
    check(I::withHold($held, true) === $held, 'H2 adding again changes nothing');
    $store = ['_ys_invoice_manual_issued' => ['user_id' => 5, 'at' => '2026-12-01 10:00:00']];
    check(I::withHold($store, true) === $store && I::withHold($store, false) === $store, 'H3 a mark the store set is kept either way');
    $off = I::withHold($held, false);
    $again = I::withHold($off, true);
    check(!array_key_exists('_ys_invoice_manual_issued', $off) && $off['notes'] === [['note' => 'n', 'type' => 'info', 'time' => 't']]
        && is_array($again['_ys_invoice_manual_issued'] ?? null) && count($again['notes']) === 2,
        'H4 taking it off removes only the mark the import added and its note; adding it back later gives one note');
    check(I::withHold(['_ys_invoice_manual_issued' => ['user_id' => 5]], true)['_ys_invoice_manual_issued']['source'] === 'woocommerce', 'H5 a broken mark (no time) is replaced');
    // The store pressed the core's "cancel mark": the core takes the mark off and leaves the notes.
    $cleared = $held;
    unset($cleared['_ys_invoice_manual_issued']);
    check(I::withHold($cleared, true) === $cleared && I::withHold($cleared, false) === $cleared, 'H6 a mark the store cancelled (the import note is still there) is not added back');
    $broken = ['_ys_invoice_manual_issued' => ['user_id' => 0], 'notes' => [['note' => I::FAILED_NOTE, 'type' => 'info', 'time' => 't']]];
    $fixed = I::withHold($broken, true);
    check(is_string($fixed['_ys_invoice_manual_issued']['at'] ?? null) && count($fixed['notes']) === 1, 'H7 a broken mark with the import note: the mark is replaced, the note is not repeated');

    // ── the company tax id: 8 digits, otherwise listed (the choice is kept) ──
    $b2b = static fn (string $tax): array => $a(['type' => 'b2b', 'tax_id' => $tax, 'buyer_name' => '某某公司']);
    check(!I::taxIdInvalid($b2b('12345675')) && I::taxIdInvalid($b2b('1234567')) && I::taxIdInvalid($b2b('')) && I::taxIdInvalid($b2b('1234567A'))
        && I::taxIdInvalid($b2b('123456789')) && I::taxIdInvalid($b2b('１２３４５６７５')), 'T1 a company tax id is exactly 8 ASCII digits');
    check(I::orderColumns($b2b('1234567'))['columns']['invoice_buyer_type'] === 'company' && I::orderColumns($b2b('1234567'))['columns']['invoice_tax_id'] === '1234567',
        'T1 a tax id that does not fit is still carried as a company invoice (the import is not blocked)');
    check(!I::taxIdInvalid($a(['tax_id' => '1'])) && !I::taxIdInvalid($b2b(str_repeat('1', 30))) && !I::taxIdInvalid(null),
        'T2 only a company choice that is read: a personal invoice with a leftover tax id, or a value too long (already value_invalid), is not listed again');

    echo "Invoice choice: {$pass} PASS / {$fail} FAIL\n";
    exit($fail === 0 ? 0 : 1);
}
