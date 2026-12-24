<?php
/**
 * Historical unpaid orders and the overwrite path.
 *
 * - With cancel_unpaid_history on, repayable orders whose source status is pending or failed and that have no
 *   payment evidence become cancelled; orders with a transaction id, paid time or payment response trade id,
 *   on-hold orders and any other source status become abnormal (held for reconciliation), never cancelled.
 * - Both get a factual order note in payment_detail.notes and an import_unpaid_history record.
 * - With the option off too, no imported order is ever written as pending or offline_payment: the core's overdue
 *   schedule takes those two statuses by creation time alone and would time out every old order.
 * - Overwrite never sends `status` to YSOrder::update(); the status is only rewritten while it is still
 *   the status the import wrote, and payment_detail keeps the site's own keys and notes.
 * No WordPress, no database.
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

use YangSheep\YsCartWooImport\YsCart\OrderMapper;
use YangSheep\YsCartWooImport\YsCart\YSCwciOrderImportPolicy as Policy;

$root = dirname(__DIR__, 2);
require $root . '/src/YsCart/YSCwciOrderImportPolicy.php';
require $root . '/src/YsCart/YSCwciPersonName.php';
require $root . '/src/YsCart/YSCwciTaiwanAddress.php';
require $root . '/src/YsCart/OrderMapper.php';

$pass = 0; $fail = 0;
function check(bool $ok, string $label): void {
    $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
}

$order = static fn(string $status, array $payment = []): array => ['source_id' => '930', 'number' => '930', 'status' => $status, 'payment' => $payment + ['method' => 'cwtpfw', 'method_title' => 'Card']];

// ── option off: nothing lands in the statuses the overdue schedule takes ──
check(Policy::OVERDUE_STATUSES === ['pending', 'offline_payment'], 'the two statuses the core overdue schedule selects');
$m = OrderMapper::mapOrder($order('pending'), 1, 1);
check($m['status'] === 'timeout'
    && ($m['payment_detail']['import_unpaid_history'] ?? null) === ['source_status' => 'pending', 'mapped_status' => 'pending', 'has_payment_evidence' => false, 'action' => 'timeout', 'reason' => 'no_payment'],
    'option off: pending without evidence is written as timeout, not left for the schedule');
check(($m['payment_detail']['import_status'] ?? null) === 'timeout', 'mapped order records the status the import wrote');
$note = (string)($m['payment_detail']['notes'][0]['note'] ?? '');
check(count($m['payment_detail']['notes'] ?? []) === 1 && str_contains($note, 'pending') && str_contains($note, '逾時取消') && str_contains($note, '重新付款') && ($m['payment_detail']['notes'][0]['type'] ?? '') === 'info',
    'timeout note states the source status, the result and that paying again is possible');
check(in_array('timeout', OrderMapper::REPAYABLE_STATUSES, true) && !in_array('timeout', Policy::OVERDUE_STATUSES, true), 'timeout can be paid again and is outside the schedule');
check(Policy::reportLines($m['payment_detail'], 61) === [], 'a timed-out history order gets no review line');
$m = OrderMapper::mapOrder($order('on-hold'), 1, 1);
check($m['status'] === 'abnormal'
    && ($m['payment_detail']['import_unpaid_history'] ?? null) === ['source_status' => 'on-hold', 'mapped_status' => 'offline_payment', 'has_payment_evidence' => false, 'action' => 'review', 'reason' => 'on_hold'],
    'option off: on-hold is held for review, not left as offline_payment');
check((Policy::reportLines($m['payment_detail'], 62)[0]['code'] ?? '') === 'review:on_hold', 'option off: the on-hold order is listed in the report');
$m = OrderMapper::mapOrder($order('pending', ['transaction_id' => 'T1']), 1, 1);
check($m['status'] === 'abnormal' && ($m['payment_detail']['import_unpaid_history']['reason'] ?? null) === 'payment_evidence', 'option off: pending with payment evidence is held for review');
$m = OrderMapper::mapOrder($order('shipped-custom'), 1, 1);
check($m['status'] === 'abnormal' && ($m['payment_detail']['import_unpaid_history']['reason'] ?? null) === 'unconfirmed_status', 'option off: an unknown source status is held for review');
foreach (['failed' => 'failed', 'processing' => 'processing', 'completed' => 'completed', 'cancelled' => 'cancelled', 'refunded' => 'refunded'] as $woo => $ys) {
    $m = OrderMapper::mapOrder($order($woo), 1, 1);
    check($m['status'] === $ys && !isset($m['payment_detail']['import_unpaid_history']) && !isset($m['payment_detail']['notes']), "option off keeps {$woo} and writes no note");
}
$m = OrderMapper::mapOrder($order('custom-x', ['transaction_id' => 'T1']), 1, 1, ['custom-x' => 'timeout']);
check($m['status'] === 'timeout' && !isset($m['payment_detail']['import_unpaid_history']), 'option off: a status chosen outside the schedule is kept as chosen');
$leaks = [];
foreach ([true, false] as $option) {
    foreach (['pending', 'on-hold', 'failed', 'custom-x', '', 'processing'] as $woo) {
        foreach ([[], ['transaction_id' => 'T1']] as $pay) {
            foreach ([[], [$woo => 'pending'], [$woo => 'offline_payment']] as $override) {
                $m = OrderMapper::mapOrder($order($woo, $pay), 1, 1, $override, $option);
                if (in_array($m['status'], Policy::OVERDUE_STATUSES, true)) { $leaks[] = json_encode([$option, $woo, $pay, $override]); }
            }
        }
    }
}
check($leaks === [], 'no option, source status, evidence or status map leaves an order for the overdue schedule: ' . implode(' ', $leaks));
check(OrderMapper::importedStatusMap() === ['pending' => 'timeout', 'on-hold' => 'abnormal', 'processing' => 'processing', 'completed' => 'completed',
    'cancelled' => 'cancelled', 'refunded' => 'refunded', 'failed' => 'failed', 'trash' => 'trash'], 'the status list shows what the import writes');
check(OrderMapper::selectableStatuses()[0] === 'abnormal' && array_intersect(OrderMapper::selectableStatuses(), Policy::OVERDUE_STATUSES) === []
    && count(OrderMapper::selectableStatuses()) === count(OrderMapper::YS_STATUSES) - 2, 'unmapped statuses start at review and never offer the two schedule statuses');
$statusApi = (string)file_get_contents($root . '/src/Rest/PackageController.php');
check(str_contains($statusApi, 'OrderMapper::importedStatusMap()') && str_contains($statusApi, 'OrderMapper::selectableStatuses()'), 'the status list endpoint uses both');

// ── option on, no payment evidence: only source pending and failed are cancelled ──
foreach (['pending' => 'pending', 'failed' => 'failed'] as $woo => $ys) {
    $m = OrderMapper::mapOrder($order($woo), 1, 1, [], true);
    check($m['status'] === 'cancelled'
        && ($m['payment_detail']['import_unpaid_history'] ?? null) === ['source_status' => $woo, 'mapped_status' => $ys, 'has_payment_evidence' => false, 'action' => 'cancelled', 'reason' => 'no_payment'],
        "no evidence: {$woo} is cancelled and the reason recorded");
    check(($m['payment_detail']['import_status'] ?? null) === 'cancelled', "no evidence: {$woo} marker is the written status");
}
// on-hold is often a bank transfer the store has not confirmed: never cancelled.
$m = OrderMapper::mapOrder($order('on-hold'), 1, 1, [], true);
check($m['status'] === 'abnormal'
    && ($m['payment_detail']['import_unpaid_history'] ?? null) === ['source_status' => 'on-hold', 'mapped_status' => 'offline_payment', 'has_payment_evidence' => false, 'action' => 'review', 'reason' => 'on_hold'],
    'no evidence: on-hold is held as abnormal for review, not cancelled');
$note = (string)($m['payment_detail']['notes'][0]['note'] ?? '');
check(str_contains($note, 'on-hold') && str_contains($note, '對帳') && !str_contains($note, '已取消，不開放') && ($m['payment_detail']['notes'][0]['type'] ?? '') === 'warning', 'on-hold note asks for reconciliation');
// Unknown custom statuses fall back to pending in the status map; they are not known to be unpaid.
$m = OrderMapper::mapOrder($order('shipped-custom'), 1, 1, [], true);
check($m['status'] === 'abnormal' && ($m['payment_detail']['import_unpaid_history']['reason'] ?? null) === 'unconfirmed_status', 'unknown custom status without evidence is held for review, not cancelled');
check(str_contains((string)($m['payment_detail']['notes'][0]['note'] ?? ''), 'shipped-custom'), 'unknown status note names the source status');
$m = OrderMapper::mapOrder($order('custom-x'), 1, 1, ['custom-x' => 'timeout'], true);
check($m['status'] === 'abnormal' && ($m['payment_detail']['import_unpaid_history']['reason'] ?? null) === 'unconfirmed_status', 'a custom status mapped to a repayable status is held for review, not cancelled');
$m = OrderMapper::mapOrder($order('pending'), 1, 1, ['pending' => 'offline_payment'], true);
check($m['status'] === 'cancelled', 'source pending stays cancellable whatever it maps to');
$m = OrderMapper::mapOrder($order('pending'), 1, 1, [], true);
$notes = $m['payment_detail']['notes'] ?? [];
check(is_array($notes) && count($notes) === 1 && array_keys($notes[0]) === ['note', 'type', 'time'], 'cancelled order gets one note in the core note shape');
check(str_contains($notes[0]['note'] ?? '', 'pending') && str_contains($notes[0]['note'] ?? '', '已取消'), 'cancelled note states the source status and the result');
check((bool)preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', (string)($notes[0]['time'] ?? '')), 'note time is a MySQL datetime');

// ── imported history orders stay outside the core's timers ──
// The core times out pending／offline_payment orders and, 30 days after a subscription enters payment hold, cancels the
// subscription and its current-period order (found by subscription_period_key or payment_detail.subscription_id).
// Imported cancelled／abnormal history orders must carry none of those links.
foreach ([['pending', []], ['failed', []], ['on-hold', []], ['shipped-custom', []], ['pending', ['transaction_id' => 'T1']]] as [$woo, $pay]) {
    $m = OrderMapper::mapOrder($order($woo, $pay), 1, 1, [], true);
    $flat = json_encode($m);
    check(in_array($m['status'], ['cancelled', 'abnormal'], true) && !in_array($m['status'], ['pending', 'offline_payment'], true)
        && !array_key_exists('subscription_period_key', $m) && !str_contains((string)$flat, 'subscription_id')
        && !str_contains((string)$flat, 'subscription_renewal') && !str_contains((string)$flat, 'charge_due_at'),
        "history order from {$woo} is not linked to a subscription period and is not timed out");
}

// ── option on, payment evidence: abnormal, never cancelled ──
$m = OrderMapper::mapOrder($order('pending', ['transaction_id' => 'T1']), 1, 1, [], true);
check($m['status'] === 'abnormal', 'transaction id: held as abnormal, not cancelled');
check(Policy::REVIEW_STATUS === 'abnormal' && !in_array(Policy::REVIEW_STATUS, OrderMapper::REPAYABLE_STATUSES, true), 'review status cannot be paid again');
check(($m['payment_detail']['import_unpaid_history'] ?? null) === ['source_status' => 'pending', 'mapped_status' => 'pending', 'has_payment_evidence' => true, 'action' => 'review', 'reason' => 'payment_evidence'], 'evidence order records action review');
check(($m['payment_detail']['import_status'] ?? null) === 'abnormal', 'evidence order marker is abnormal');
$note = (string)($m['payment_detail']['notes'][0]['note'] ?? '');
check(str_contains($note, '交易編號') && !str_contains($note, '付款時間') && str_contains($note, '對帳'), 'evidence note names the evidence found and asks for reconciliation');
check(!str_contains($note, 'T1'), 'note never copies the transaction id');
check(($m['payment_detail']['notes'][0]['type'] ?? '') === 'warning', 'evidence note is a warning');
check($m['gateway_trade_no'] === 'T1', 'transaction id stays in its own column');
$m = OrderMapper::mapOrder($order('on-hold', ['paid_at' => '2026-12-01T00:00:00+00:00']), 1, 1, [], true);
check($m['status'] === 'abnormal' && str_contains((string)$m['payment_detail']['notes'][0]['note'], '付款時間'), 'paid time alone counts as evidence');
$m = OrderMapper::mapOrder($order('failed', ['transaction_id' => '  ']), 1, 1, [], true);
check($m['status'] === 'cancelled', 'blank transaction id is not evidence');
$m = OrderMapper::mapOrder($order('custom-x', ['transaction_id' => 'T9']), 1, 1, ['custom-x' => 'timeout'], true);
check($m['status'] === 'abnormal', 'status map result is checked after mapping');
// The payment plugin stores its response (with the trade id) before a 3-D Secure callback; export sends only a yes/no.
$m = OrderMapper::mapOrder($order('pending', ['gateway_reference' => true]), 1, 1, [], true);
check($m['status'] === 'abnormal' && ($m['payment_detail']['import_evidence'] ?? null) === ['gateway_reference'], 'trade id in the stored payment response counts as evidence');
check(str_contains((string)($m['payment_detail']['notes'][0]['note'] ?? ''), '金流回應'), 'note names the payment response as the evidence');
foreach (['yes', 1, 'true', false] as $notTrue) {
    $m = OrderMapper::mapOrder($order('failed', ['gateway_reference' => $notTrue]), 1, 1, [], true);
    check($m['status'] === 'cancelled', 'only a boolean true payment response flag counts: ' . var_export($notTrue, true));
}
foreach (['processing', 'completed', 'cancelled', 'refunded'] as $woo) {
    $m = OrderMapper::mapOrder($order($woo, ['transaction_id' => 'T2']), 1, 1, [], true);
    check($m['status'] === OrderMapper::mapStatus($woo) && !isset($m['payment_detail']['import_unpaid_history']) && !isset($m['payment_detail']['notes']), "option on leaves {$woo} alone");
}

// ── report lines ──
$m = OrderMapper::mapOrder($order('pending', ['transaction_id' => 'T1', 'paid_at' => '2026-12-01T00:00:00+00:00']), 1, 1, [], true);
$lines = Policy::reportLines($m['payment_detail'], 55);
check($lines === [['code' => 'review:payment_evidence', 'context' => ['ys_order_id' => 55, 'source_status' => 'pending', 'evidence' => ['transaction_id', 'paid_at']]]], 'evidence order gets one review report line without the transaction id');
check(Policy::reportLines(OrderMapper::mapOrder($order('pending'), 1, 1, [], true)['payment_detail'], 56) === [], 'cancelled order gets no review line');
check(Policy::reportLines(['import_unpaid_history' => 'x'], 57) === [], 'malformed record gets no line');
$lines = Policy::reportLines(OrderMapper::mapOrder($order('on-hold'), 1, 1, [], true)['payment_detail'], 58);
check(($lines[0]['code'] ?? '') === 'review:on_hold' && ($lines[0]['context']['evidence'] ?? null) === [], 'on-hold order gets a review:on_hold line');
$lines = Policy::reportLines(OrderMapper::mapOrder($order('shipped-custom'), 1, 1, [], true)['payment_detail'], 59);
check(($lines[0]['code'] ?? '') === 'review:unconfirmed_status' && ($lines[0]['context']['source_status'] ?? '') === 'shipped-custom', 'unknown status order gets a review:unconfirmed_status line');
check((Policy::reportLines(['import_unpaid_history' => ['action' => 'review', 'reason' => 'bad reason!']], 60)[0]['code'] ?? '') === 'review:payment_evidence', 'an unreadable reason falls back to the evidence code');

// ── export side: the stored payment response becomes a yes/no, never its value ──
$exporter = (string)file_get_contents($root . '/src/Woo/OrderExporter.php');
check(str_contains($exporter, "'gateway_reference' =>") && str_contains($exporter, 'YSCwciTokenPicker::hasTradeReference('), 'order export sends the payment response flag through the picker');
check(!str_contains($exporter, 'rec_trade_id') && !str_contains($exporter, '-return'), 'order export never reads the payment response itself');

// ── overwrite: status plan ──
check(Policy::planStatus('pending', 'pending', 'pending') === 'none', 'same status: nothing to do');
check(Policy::planStatus('pending', 'pending', 'cancelled') === 'write', 'status still as imported: rewrite it');
check(Policy::planStatus('processing', 'pending', 'cancelled') === 'keep', 'status changed on this site: keep it');
check(Policy::planStatus('pending', '', 'cancelled') === 'keep', 'no import marker: keep it');
check(Policy::planStatus('abnormal', 'abnormal', 'processing') === 'write', 'review order can be rewritten while untouched');

// ── overwrite: payment_detail merge ──
$current = json_encode(['source' => 'woocommerce', 'method' => 'old', 'import_status' => 'pending', 'gateway_state' => ['keep' => 1], 'notes' => [['note' => 'site note', 'type' => 'info', 'time' => '2026-12-01 10:00:00']]]);
$mapped = OrderMapper::mapOrder($order('pending', ['transaction_id' => 'T1']), 1, 1, [], true)['payment_detail'];
$merged = Policy::mergeDetail($current, $mapped, 'abnormal');
check(($merged['gateway_state'] ?? null) === ['keep' => 1], 'merge keeps keys the site added');
check(($merged['method'] ?? null) === 'cwtpfw' && ($merged['import_status'] ?? null) === 'abnormal', 'merge refreshes source keys and the marker');
check(count($merged['notes'] ?? []) === 2 && ($merged['notes'][0]['note'] ?? '') === 'site note', 'merge keeps site notes and appends the import note');
$again = Policy::mergeDetail(json_encode($merged), $mapped, 'abnormal');
check(count($again['notes'] ?? []) === 2, 'rerun does not repeat the same note');
$kept = Policy::mergeDetail($current, $mapped, null);
check(($kept['import_status'] ?? null) === 'pending' && !isset($kept['import_unpaid_history']) && count($kept['notes'] ?? []) === 1, 'kept status keeps the old marker and adds no decision or note');
check(Policy::mergeDetail('not json', ['source' => 'woocommerce'], 'pending') === ['source' => 'woocommerce', 'import_status' => 'pending'], 'unreadable current detail starts from the mapped keys');

// ── overwrite: the site changed the status, the marker is not the current status ──
$storeDetail = json_encode(['source' => 'woocommerce', 'import_status' => 'cancelled', 'gateway_state' => ['keep' => 1]]);
$cancelledDetail = OrderMapper::mapOrder($order('pending'), 1, 1, [], true)['payment_detail'];
$run = Policy::overwrite('processing', $storeDetail, $cancelledDetail, 'cancelled');
check($run['plan'] === 'keep' && ($run['detail']['import_status'] ?? null) === 'cancelled', 'store changed the status: keep it and keep the import marker');
check(!isset($run['detail']['import_unpaid_history']) && !isset($run['detail']['notes']), 'kept status adds no import decision or note');
$second = Policy::overwrite('processing', json_encode($run['detail']), $cancelledDetail, 'cancelled');
check($second['plan'] === 'keep' && ($second['detail']['import_status'] ?? null) === 'cancelled', 'second overwrite still keeps the store status');
$third = Policy::overwrite('processing', $second['detail'], $cancelledDetail, 'cancelled');
check($third['plan'] === 'keep', 'third overwrite still keeps the store status');
// End to end with the first import: cancelled → store sets processing → two overwrites.
$first = OrderMapper::mapOrder($order('pending'), 1, 1, [], true);
$runA = Policy::overwrite('processing', json_encode($first['payment_detail']), $first['payment_detail'], $first['status']);
$runB = Policy::overwrite('processing', json_encode($runA['detail']), $first['payment_detail'], $first['status']);
check($first['status'] === 'cancelled' && $runA['plan'] === 'keep' && $runB['plan'] === 'keep', 'import, store change, two overwrites: the store status is never written back');
// Older imports without a marker get no marker when the status is kept.
$legacy = Policy::overwrite('processing', json_encode(['source' => 'woocommerce']), $cancelledDetail, 'cancelled');
check($legacy['plan'] === 'keep' && !array_key_exists('import_status', $legacy['detail']), 'older import without a marker: kept, and no marker is added');
// Still untouched: the import may rewrite and refresh the marker.
$untouched = Policy::overwrite('pending', json_encode(['import_status' => 'pending']), $cancelledDetail, 'cancelled');
check($untouched['plan'] === 'write' && ($untouched['detail']['import_status'] ?? null) === 'cancelled' && isset($untouched['detail']['import_unpaid_history']), 'status still as imported: rewrite it and record the decision');
$same = Policy::overwrite('cancelled', json_encode(['source' => 'woocommerce']), $cancelledDetail, 'cancelled');
check($same['plan'] === 'none' && ($same['detail']['import_status'] ?? null) === 'cancelled', 'same status: the marker is recorded');

// ── wiring (source checks) ──
$importer = (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
preg_match('/private function overwriteOrder[\s\S]*?\r?\n    }\r?\n/', $importer, $ow);
$ow = $ow[0] ?? '';
check($ow !== '' && (bool)preg_match("/unset\(\\\$data\['status'\]\)/", $ow), 'overwrite removes status before YSOrder::update');
check(str_contains($ow, 'Policy::overwrite(') && !str_contains($ow, 'Policy::mergeDetail('), 'overwrite plans the status and merges payment_detail in one policy call');
check((bool)preg_match('/UPDATE \{\$table\} SET status = %s, updated_at = %s WHERE id = %d AND status = %s/', $ow), 'status rewrite is conditional on the status it read');
check($ow !== '' && !str_contains($ow, 'update_status(') && !str_contains($ow, 'transition'), 'overwrite never runs a status transition');
check(str_contains($importer, "'status_kept'") && str_contains($importer, 'Policy::reportLines('), 'importer reports kept statuses and review orders');

echo "Order import history: {$pass} PASS / {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
