<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

use YangSheep\YsCartWooImport\Database\MapRepository;

defined('ABSPATH') || exit;

/**
 * 補正已經匯入的姓名順序：舊版把中文姓名接成「名 姓」（例如「小明 王」），這裡改成「王小明」（規則見 YSCwciPersonName::repaired()）。
 *
 * 只看這個外掛匯入的資料（對應表裡的訂單、會員、訂閱），只改還是「名 姓」樣子的值：新站上顧客或店家改過、
 * 已經是新接法、英文、中英混寫的都不動。再跑一次是 0 筆。
 *
 * - 訂單：帳單姓名、訂購人姓名用核心的訂單寫入（YSOrder::update()）；收件人走核心改收件人的受控寫入
 *   （YSOrderDestinationRevision，和後台改收件人同一把鎖與同一組拒絕條件），已經有物流單或已寄出的不改收件人。
 * - 會員：帳單、收件姓名與顯示名稱用核心的會員寫入（YSCustomer::update()）；帳號的顯示名稱和會員的一樣時一起改（wp_update_user()）。
 * - 匯入的發票紀錄（個人）：買受人姓名用核心的發票寫入（YSInvoice::update()）。
 * - 訂閱：已綁好的收件設定檔匯入端改不了，只列出來，請店家到訂閱詳情頁改收件人。
 * 每一筆寫完都讀回比對。
 */
final class YSCwciNameRepair
{
    private const ORDER = '\YangSheep\Ecommerce\Models\YSOrder';
    private const CUSTOMER = '\YangSheep\Ecommerce\Models\YSCustomer';
    private const INVOICE = '\YangSheep\Ecommerce\Models\YSInvoice';
    private const SUBSCRIPTION = '\YangSheep\Ecommerce\Models\YSSubscription';
    private const AUTHORITY = '\YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority';
    private const REVISION = '\YangSheep\Ecommerce\Services\Shipping\YSOrderDestinationRevision';

    /** 訂單上看的欄位：帳單與訂購人直接寫，收件人走受控寫入。 */
    private const ORDER_FIELDS = ['billing_name', 'orderer_name', 'shipping_name'];
    private const CUSTOMER_FIELDS = ['billing_name', 'shipping_name', 'display_name'];
    private const PAGE = 200;

    /**
     * 只讀：列出會改成什麼。訂單裡還沒寄出的（收件人也能改）排前面。
     *
     * @return array{orders: list<array{id: int, number: string, unshipped: bool, changes: array<string, array{0: string, 1: string}>, kept: list<string>}>,
     *     customers: list<array{id: int, user_id: int, changes: array<string, array{0: string, 1: string}>}>,
     *     invoices: list<array{id: int, order_id: int, changes: array<string, array{0: string, 1: string}>}>,
     *     subscriptions: list<array{id: int, from: string, to: string}>}
     */
    public static function plan(): array
    {
        $orders = [];
        $invoices = [];
        foreach (self::targets('order', 'ys_order') as $orderId) {
            $row = self::find(self::ORDER, $orderId);
            if ($row === null) {
                continue;
            }
            $changes = self::changes($row, self::ORDER_FIELDS);
            $unshipped = self::unshipped($row);
            $kept = [];
            if (isset($changes['shipping_name']) && !$unshipped) {
                unset($changes['shipping_name']);
                $kept[] = 'shipping_name';
            }
            if ($changes !== [] || $kept !== []) {
                $orders[] = ['id' => $orderId, 'number' => (string)($row->order_number ?? $orderId), 'unshipped' => $unshipped, 'changes' => $changes, 'kept' => $kept];
            }
            foreach (self::importedInvoices($orderId) as $invoice) {
                $fix = self::changes($invoice, ['buyer_name']);
                if ($fix !== []) {
                    $invoices[] = ['id' => (int)$invoice->id, 'order_id' => $orderId, 'changes' => $fix];
                }
            }
        }
        usort($orders, static fn (array $a, array $b): int => [$b['unshipped'], $a['id']] <=> [$a['unshipped'], $b['id']]);

        $customers = [];
        foreach (self::targets('customer', 'ys_customer') as $customerId) {
            $row = self::find(self::CUSTOMER, $customerId);
            $changes = $row === null ? [] : self::changes($row, self::CUSTOMER_FIELDS);
            if ($changes !== []) {
                $customers[] = ['id' => $customerId, 'user_id' => (int)($row->user_id ?? 0), 'changes' => $changes];
            }
        }

        $subscriptions = [];
        foreach (self::targets('subscription', 'ys_subscription') as $subscriptionId) {
            $row = self::find(self::SUBSCRIPTION, $subscriptionId);
            $profile = $row === null ? null : ($row->fulfillment_profile ?? null);
            $profile = is_string($profile) ? json_decode($profile, true) : $profile;
            $name = is_array($profile) && is_array($profile['billing'] ?? null) && is_string($profile['billing']['name'] ?? null) ? $profile['billing']['name'] : '';
            $to = YSCwciPersonName::repaired($name);
            if ($to !== null) {
                $subscriptions[] = ['id' => $subscriptionId, 'from' => $name, 'to' => $to];
            }
        }

        return ['orders' => $orders, 'customers' => $customers, 'invoices' => $invoices, 'subscriptions' => $subscriptions];
    }

    /**
     * 照 plan() 的結果寫入。每一欄寫之前再確認還是計畫時的值（不是就跳過，算 changed_meanwhile）。
     *
     * @param array{orders: list<array<string, mixed>>, customers: list<array<string, mixed>>, invoices: list<array<string, mixed>>} $plan
     * @return array{written: array<string, int>, refused: list<string>}
     */
    public static function apply(array $plan): array
    {
        $written = ['orders' => 0, 'customers' => 0, 'invoices' => 0];
        $refused = [];
        foreach ($plan['orders'] as $order) {
            $code = self::applyOrder((int)$order['id'], $order['changes']);
            $code === 'written' ? $written['orders']++ : $refused[] = 'order #' . $order['number'] . ' ' . $code;
        }
        foreach ($plan['customers'] as $customer) {
            $code = self::applyCustomer((int)$customer['id'], (int)$customer['user_id'], $customer['changes']);
            $code === 'written' ? $written['customers']++ : $refused[] = 'customer ' . $customer['id'] . ' ' . $code;
        }
        foreach ($plan['invoices'] as $invoice) {
            $code = self::applyInvoice((int)$invoice['id'], $invoice['changes']);
            $code === 'written' ? $written['invoices']++ : $refused[] = 'invoice ' . $invoice['id'] . ' ' . $code;
        }

        return ['written' => $written, 'refused' => $refused];
    }

    /** @param array<string, array{0: string, 1: string}> $changes */
    private static function applyOrder(int $orderId, array $changes): string
    {
        $authority = self::AUTHORITY;
        $order = self::ORDER;
        if (!method_exists($authority, 'with_order_serialization') || !method_exists($authority, 'with_order_guard') || !method_exists($order, 'update')) {
            return 'core_order_write_missing';
        }
        try {
            $serialized = $authority::with_order_serialization($orderId, static fn (): array => $authority::with_order_guard(
                $orderId,
                static fn (): array => self::writeLockedOrder($orderId, $changes)
            ));
        } catch (\Throwable $e) {
            unset($e);
            return 'write_failed';
        }
        $guarded = is_array($serialized['result'] ?? null) ? $serialized['result'] : [];
        if (($serialized['guard'] ?? false) !== true || ($guarded['guard'] ?? false) !== true || !is_array($guarded['result'] ?? null)) {
            return ($guarded['reason'] ?? '') === 'commit_outcome_unknown' ? 'commit_outcome_unknown' : 'order_busy';
        }
        $result = $guarded['result'];
        if (($result['code'] ?? '') === 'written' && isset($result['before'], $result['after']) && $result['after'] !== []) {
            // 和後台改收件人同一個通知（倉儲、物流外掛跟著更新收件人）。
            do_action('ys_ec_order_destination_revised', $orderId, 'import_name_order', $result['before'], $result['after']);
        }

        return (string)($result['code'] ?? 'write_failed');
    }

    /**
     * 在核心的訂單鎖裡：FOR UPDATE 讀列、確認還是計畫時的值、寫入、讀回。讀回不符丟例外（整筆回滾）。
     *
     * @param array<string, array{0: string, 1: string}> $changes
     * @return array{code: string, before?: array<string, string>, after?: array<string, string>}
     */
    private static function writeLockedOrder(int $orderId, array $changes): array
    {
        global $wpdb;
        $order = self::ORDER;
        $table = $order::table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d FOR UPDATE", $orderId));
        if (!is_object($row)) {
            return ['code' => 'order_missing'];
        }
        $data = [];
        foreach ($changes as $field => [$from, $to]) {
            if ((string)($row->{$field} ?? '') !== $from) {
                return ['code' => 'changed_meanwhile'];
            }
            if ($field !== 'shipping_name') {
                $data[$field] = $to;
            }
        }
        $before = [];
        $after = [];
        if (isset($changes['shipping_name'])) {
            $revision = self::REVISION;
            if (!method_exists($revision, 'apply_locked') || !method_exists($revision, 'recipient_refusal')) {
                return ['code' => 'core_recipient_write_missing'];
            }
            if ($revision::recipient_refusal($row) !== null || (method_exists($revision, 'mismatch_refusal') && $revision::mismatch_refusal($row) !== null)) {
                return ['code' => 'recipient_locked'];
            }
            $revised = $revision::apply_locked($row, ['recipient_name' => $changes['shipping_name'][1]]);
            if (($revised['ok'] ?? false) !== true) {
                return ['code' => 'recipient_refused'];
            }
            $before = ['recipient_name' => $changes['shipping_name'][0]];
            $after = ['recipient_name' => $changes['shipping_name'][1]];
        }
        if ($data !== [] && $order::update($orderId, $data) !== true) {
            throw new \RuntimeException('name_update_failed');
        }
        $back = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $orderId));
        foreach ($changes as $field => [, $to]) {
            if (!is_object($back) || (string)($back->{$field} ?? '') !== $to) {
                throw new \RuntimeException('name_read_back_failed');
            }
        }

        return ['code' => 'written', 'before' => $before, 'after' => $after];
    }

    /** @param array<string, array{0: string, 1: string}> $changes */
    private static function applyCustomer(int $customerId, int $userId, array $changes): string
    {
        $class = self::CUSTOMER;
        $row = self::find($class, $customerId);
        if ($row === null || !method_exists($class, 'update')) {
            return 'customer_missing';
        }
        $data = [];
        foreach ($changes as $field => [$from, $to]) {
            if ((string)($row->{$field} ?? '') !== $from) {
                return 'changed_meanwhile';
            }
            $data[$field] = $to;
        }
        if ($class::update($customerId, $data) !== true) {
            return 'write_failed';
        }
        $back = self::find($class, $customerId);
        foreach ($data as $field => $to) {
            if ($back === null || (string)($back->{$field} ?? '') !== $to) {
                return 'read_back_mismatch';
            }
        }
        if (isset($changes['display_name']) && $userId > 0) {
            $user = get_userdata($userId);
            if (is_object($user) && (string)($user->display_name ?? '') === $changes['display_name'][0]) {
                $done = wp_update_user(['ID' => $userId, 'display_name' => $changes['display_name'][1]]);
                if (is_wp_error($done)) {
                    return 'account_display_name_failed';
                }
            }
        }

        return 'written';
    }

    /** @param array<string, array{0: string, 1: string}> $changes */
    private static function applyInvoice(int $invoiceId, array $changes): string
    {
        $class = self::INVOICE;
        $row = self::find($class, $invoiceId);
        if ($row === null || !method_exists($class, 'update')) {
            return 'invoice_missing';
        }
        [$from, $to] = $changes['buyer_name'];
        if ((string)($row->buyer_name ?? '') !== $from) {
            return 'changed_meanwhile';
        }
        if ($class::update($invoiceId, ['buyer_name' => $to]) !== true) {
            return 'write_failed';
        }
        $back = self::find($class, $invoiceId);

        return $back !== null && (string)($back->buyer_name ?? '') === $to ? 'written' : 'read_back_mismatch';
    }

    /**
     * @param list<string> $fields
     * @return array<string, array{0: string, 1: string}>
     */
    private static function changes(object $row, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $value = $row->{$field} ?? null;
            $to = is_string($value) ? YSCwciPersonName::repaired($value) : null;
            if ($to !== null) {
                $out[$field] = [$value, $to];
            }
        }

        return $out;
    }

    /** 還沒寄出：核心改收件人的拒絕條件不擋（沒有作用中的物流單、狀態還能改收件人）。 */
    private static function unshipped(object $row): bool
    {
        $revision = self::REVISION;

        return method_exists($revision, 'recipient_refusal') && $revision::recipient_refusal($row) === null;
    }

    /**
     * 匯入的個人發票紀錄（raw_response 標著來自 WooCommerce）。
     *
     * @return list<object>
     */
    private static function importedInvoices(int $orderId): array
    {
        $class = self::INVOICE;
        if (!method_exists($class, 'find_by_order')) {
            return [];
        }
        $out = [];
        foreach ((array)$class::find_by_order($orderId) as $invoice) {
            $raw = is_object($invoice) ? json_decode((string)($invoice->raw_response ?? ''), true) : null;
            if (is_array($raw) && ($raw['source'] ?? '') === 'woocommerce' && ($invoice->buyer_type ?? '') === 'personal') {
                $out[] = $invoice;
            }
        }

        return $out;
    }

    /** @return \Generator<int> 對應表裡的目標 id（不重複）。 */
    private static function targets(string $entity, string $targetType): \Generator
    {
        $maps = new MapRepository();
        $after = 0;
        $seen = [];
        do {
            $rows = $maps->listByEntity($entity, $targetType, $after, self::PAGE);
            foreach ($rows as $row) {
                $after = (int)$row->id;
                $id = (int)($row->target_id ?? 0);
                if ($id > 0 && !isset($seen[$id])) {
                    $seen[$id] = true;
                    yield $id;
                }
            }
        } while (count($rows) === self::PAGE);
    }

    private static function find(string $class, int $id): ?object
    {
        if (!method_exists($class, 'find')) {
            return null;
        }
        $row = $class::find($id);

        return is_object($row) ? $row : null;
    }
}
