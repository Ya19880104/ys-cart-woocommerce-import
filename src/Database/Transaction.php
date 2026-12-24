<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 單筆 entity 匯入的原子化包裹（0.5.0 起）。
 *
 * 問題：原本 OrderImporter / ProductImporter 在「建立訂單 → 逐筆加品項 → 寫 map →
 * 寫 source 列」之間沒有交易。若中途（例：第 3 個品項）拋例外，訂單列與前 2 個品項
 * 已落地、但 map / source 從未寫入 → 下次重跑時 dedup 查無對應 → 產生「重複訂單」。
 *
 * 修法：把「建立 + 子列 + map + source」整段包在 MySQL/InnoDB 交易裡。任一步失敗即
 * ROLLBACK，整筆不落地、可安全重跑；成功才 COMMIT。
 *
 * 巢狀安全：核心 YSOrder::create/add_item、YSProduct::create/update 內部「不」開交易
 *（唯一用 START TRANSACTION 的是 YSProduct::duplicate，匯入流程不會呼叫），故此處外層
 * 包裹不會與內層 implicit-commit 衝突。
 *
 * 網路 I/O 不應放在交易內（圖片 sideload 等請在 run() 之前完成、只把解析後的資料帶進來），
 * 以免長時間持有列鎖。
 *
 * 連線斷掉又接回：WordPress 的 $wpdb 遇到「連線已斷」會自己重新連線、把同一句再送一次。資料庫已經把舊連線上的交易
 * 收回，新連線沒有交易，之後每一句立刻生效，最後的 ROLLBACK 收不回來。所以開交易之前先在這條連線上記一個這次交易
 * 專用的隨機記號（連線變數 @ys_wc_import_tx，跟著連線走，重連之後是空的）：
 * - 呼叫端在第一個寫入之前、以及換訂單狀態那幾句的 WHERE 用它確認還在同一條連線上（sameConnection()、token()）；
 * - 提交前後各確認一次：提交前換過，不提交；提交那一句被送到新連線（新連線上的 COMMIT 什麼都沒提交也回成功），
 *   也不算成功。兩種都丟 CONNECTION_CHANGED；
 * - 途中任何一步失敗、而連線已經換過時，ROLLBACK 收不回接回之後的寫入，原本的例外改丟 CONNECTION_CHANGED
 *   （原本的例外放在 previous），報告照這個碼記這一筆要人工核對。
 */
final class Transaction
{
    /** COMMIT 失敗（資料庫沒有確認寫入）時丟出的原因碼；匯入報告照這個碼記這一筆。 */
    public const COMMIT_FAILED = 'transaction_commit_failed';

    /** START TRANSACTION 失敗（交易沒有開起來）時丟出的原因碼；這一筆沒有寫入任何東西。 */
    public const START_FAILED = 'transaction_start_failed';

    /** 交易途中資料庫連線換過（斷線後自動接回）時丟出的原因碼；這一筆可能寫了一部分，要人工核對。 */
    public const CONNECTION_CHANGED = 'transaction_connection_changed';

    /** 這次交易記在連線變數裡的記號；不在 run() 裡時是 null。 */
    private static ?string $token = null;

    /**
     * 在單一交易內執行 $fn；成功 COMMIT 並回傳其結果，失敗 ROLLBACK 後原樣重拋。
     *
     * COMMIT 回 false 時也算失敗：ROLLBACK 後丟出 COMMIT_FAILED，呼叫端把這一筆當作沒寫入、記進報告，
     * 不算匯入成功，也不接著做交易外的後續動作（例如指定溫層）。
     *
     * START TRANSACTION 回 false 時不執行 $fn、直接丟出 START_FAILED：否則之後的寫入會在交易外逐句生效，
     * 中途失敗時 ROLLBACK 收不回來。這時也不送 ROLLBACK：自己沒開交易，沒有東西要收回，也不去動這條連線上
     * 不屬於 run() 的交易狀態。
     *
     * 不能在呼叫端自己的交易內呼叫 run()：MySQL 的 START TRANSACTION 會先把連線上開著的交易隱含提交，
     * 呼叫端在這之前的寫入就此生效，呼叫端之後的 ROLLBACK 收不回來。
     *
     * 記號要在 START TRANSACTION 之前設：先開交易再設的話，兩句之間斷線接回，記號會設在沒有交易的新連線上、認不出來。
     * 設記號失敗與開交易失敗一樣丟 START_FAILED。
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function run(callable $fn)
    {
        global $wpdb;

        $token = bin2hex(random_bytes(16));
        $marked = $wpdb->query("SET @ys_wc_import_tx = '{$token}'") !== false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- 記號是本函式產生的 32 碼十六進位。
        if (!$marked || $wpdb->query('START TRANSACTION') === false) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            throw new \RuntimeException(self::START_FAILED);
        }
        self::$token = $token;

        try {
            $result = $fn();
            self::assertSameConnection();
            if ($wpdb->query('COMMIT') === false) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                throw new \RuntimeException(self::COMMIT_FAILED);
            }
            self::assertSameConnection();
            return $result;
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            if ($e->getMessage() !== self::CONNECTION_CHANGED && !self::sameConnection()) {
                throw new \RuntimeException(self::CONNECTION_CHANGED, 0, $e);
            }
            throw $e;
        } finally {
            self::$token = null;
        }
    }

    /** 還在這次交易的連線上（連線變數還是這次的記號）。不在 run() 裡一律回 false。 */
    public static function sameConnection(): bool
    {
        global $wpdb;

        return self::$token !== null && $wpdb->get_var('SELECT @ys_wc_import_tx') === self::$token; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
    }

    /** 連線換過就丟 CONNECTION_CHANGED。在 run() 裡、每個會寫入的步驟之前呼叫。 */
    public static function assertSameConnection(): void
    {
        if (!self::sameConnection()) {
            throw new \RuntimeException(self::CONNECTION_CHANGED);
        }
    }

    /**
     * 這次交易的記號，給換訂單狀態那幾句的 WHERE 用（AND @ys_wc_import_tx = %s）：接回之後的連線改不到列。
     * 不在 run() 裡時回空字串，比對不會成立。
     */
    public static function token(): string
    {
        return self::$token ?? '';
    }
}
