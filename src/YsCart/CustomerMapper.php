<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

final class CustomerMapper
{
    /** $taiwan：台灣地址換成 YS CART 的放法（預設）；false 是舊版寫進會員資料的值，重匯時比對用（見 OrderMapper::mapAddress()）。 */
    public static function mapCustomer(array $record, int $userId, bool $taiwan = true): array
    {
        $billing = is_array($record['billing'] ?? null) ? OrderMapper::mapAddress($record['billing'], $taiwan) : [];
        $shipping = is_array($record['shipping'] ?? null) ? OrderMapper::mapAddress($record['shipping'], $taiwan) : [];

        return [
            'user_id' => $userId,
            'display_name' => self::displayName($record),
            'email' => strtolower((string)($record['email'] ?? '')),
            'phone' => (string)($billing['phone'] ?? ''),
            'country' => (string)($billing['country'] ?? 'TW'),
            'billing_name' => (string)($billing['name'] ?? ''),
            'billing_phone' => (string)($billing['phone'] ?? ''),
            'billing_country' => (string)($billing['country'] ?? ''),
            'billing_postcode' => (string)($billing['postcode'] ?? ''),
            'billing_state' => (string)($billing['state'] ?? ''),
            'billing_city' => (string)($billing['city'] ?? ''),
            'billing_district' => (string)($billing['district'] ?? ''),
            'billing_address' => (string)($billing['address'] ?? ''),
            'billing_address2' => (string)($billing['address2'] ?? ''),
            'shipping_name' => (string)($shipping['name'] ?? ''),
            'shipping_phone' => (string)($shipping['phone'] ?? ''),
            'shipping_country' => (string)($shipping['country'] ?? ''),
            'shipping_postcode' => (string)($shipping['postcode'] ?? ''),
            'shipping_state' => (string)($shipping['state'] ?? ''),
            'shipping_city' => (string)($shipping['city'] ?? ''),
            'shipping_district' => (string)($shipping['district'] ?? ''),
            'shipping_address' => (string)($shipping['address'] ?? ''),
            'shipping_address2' => (string)($shipping['address2'] ?? ''),
        ];
    }

    /** 顯示名稱：看得出是中文姓名的照「姓名」接（見 YSCwciPersonName::display()），沒有就用 Email。 */
    public static function displayName(array $record): string
    {
        $display = (string)($record['display_name'] ?? $record['email'] ?? '');

        return YSCwciPersonName::display($display, (string)($record['first_name'] ?? ''), (string)($record['last_name'] ?? ''));
    }
}

