<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

/**
 * 新站上這一筆資料是不是另一個來源站匯入的（店家確定要另外匯入第二個來源時才查，見 YSCwciSourceGuard）。
 *
 * 對照表與核心的商品來源表都分來源，舊站編號相同不會混。會碰在一起的是新站自己用來認資料的欄位：
 * 商品的貨號與網址代稱（核心沒有來源紀錄時照這兩個找既有商品）、會員的 Email。這裡回答「那一筆是誰的」，
 * 匯入器再決定改用別的貨號，或只補不覆蓋。讀不到一律丟例外，那一筆不寫、報告列出來，不猜。
 */
final class YSCwciOtherSource
{
    /** 一個貨號或代稱最多看幾件既有商品（正常只有一件）。 */
    private const LOOK = 20;

    /** 加在貨號、網址代稱、沒有 Email 的訂單信箱後面的來源記號：同一個來源每次都一樣，再匯一次對得回來。 */
    public static function mark(string $fingerprint): string
    {
        return '-' . strtolower(substr((string)preg_replace('/[^A-Za-z0-9]/', '', $fingerprint), 0, 6));
    }

    /** 另一個來源匯入的商品（不算 $mine 這一件）已經用了這個貨號（sku）或網址代稱（slug）。 */
    public static function holdsProduct(string $fingerprint, string $column, string $value, int $mine): bool
    {
        global $wpdb;
        $column = $column === 'sku' ? 'sku' : 'slug';
        $products = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'products';
        $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$products} WHERE {$column} = %s AND id <> %d ORDER BY id LIMIT " . self::LOOK, $value, $mine)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由前綴組成，欄名是上面兩個之一。
        self::assertRead();
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (self::madeProduct($fingerprint, (int)$id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 這位會員是另一個來源先匯入的（看最早的一列對應）時，回這位會員的所有對應列；
     * 店家自己的會員、這個來源自己先匯的都回空陣列。
     *
     * @return list<object>
     */
    public static function customerRows(string $fingerprint, int $customerId): array
    {
        $rows = (new MapRepository())->findAllByTarget('customer', 'ys_customer', $customerId);

        return $rows !== [] && (string)($rows[0]->source_fingerprint ?? '') !== $fingerprint ? $rows : [];
    }

    /** 對照表或核心的商品來源表有另一個來源指到這件商品。 */
    private static function madeProduct(string $fingerprint, int $productId): bool
    {
        global $wpdb;
        $maps = TableMaker::mapsTable();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id FROM {$maps} WHERE entity = %s AND target_type = %s AND target_id = %d AND source_fingerprint <> %s ORDER BY id LIMIT 1",
            'product',
            'ys_product',
            $productId,
            $fingerprint
        ));
        self::assertRead();
        if ($row) {
            return true;
        }
        $core = '\\YangSheep\\Ecommerce\\Services\\Projection\\YSProductImportSource';
        $table = method_exists($core, 'tables') ? (string)($core::tables($wpdb->prefix)[0] ?? '') : '';
        if ($table === '') {
            return false;
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE product_id = %d AND source_kind = 'product' AND source_fingerprint <> %s LIMIT 1", $productId, $fingerprint)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由核心給。
        self::assertRead();

        return (bool)$row;
    }

    private static function assertRead(): void
    {
        global $wpdb;
        if ((string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('Woo migration source map read failed.');
        }
    }
}
