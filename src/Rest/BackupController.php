<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Backups\SqlBackupManager;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\YSCwciErrorFacts;
use YangSheep\YsCartWooImport\Database\YSCwciErrorLog;

/**
 * 0.8.0：SQL 備份只剩兩個動作。
 * - download：當場傾印並以附件串流給瀏覽器，主機不留檔（GET，GET 也要 nonce）。
 * - restore：管理者上傳 .sql 並輸入 RESTORE 才還原。
 *
 * 路由用 Permission::databaseAdmin；這裡自己再核一次同一道 canManageDatabase()，
 * 單站要 manage_options、多站網路要 super admin，不吃 YS CART 核心的權限委派。
 * 失敗時的訊息直接寫哪張資料表、什麼原因；外掛錯誤表只記我方的句子與 YSCwciErrorFacts 取出的錯誤碼、表名、例外類別與位置，
 * 不記原文。那份紀錄用 errorLog() 讀，後台「錯誤紀錄」顯示。
 * 下載前先跑 SqlBackupManager::assertDumpable()，拒絕時用 wp_die 顯示白話原因（409）。
 * 連線字元集不安全時，同一道檢查也會拒絕下載。
 */
final class BackupController
{
    /** @return \WP_Error|void 沒有權限時回 403，不輸出任何內容；成功時直接串流並結束請求。 */
    public function download($request)
    {
        if (!Permission::canManageDatabase()) {
            return Permission::databaseForbidden();
        }

        $manager = new SqlBackupManager();

        // 分辨不出哪些資料表屬於本站，或連線字元集不安全時，在送出下載標頭之前拒絕。
        // 直接開下載連結時，WordPress 的錯誤頁顯示白話原因與返回連結。
        // 後台頁面用 fetch 帶 Accept: application/json 取回，wp_die 改回 JSON（message 欄位），
        // 頁面顯示這段原因並維持還原鎖住。
        try {
            $manager->assertDumpable();
        } catch (\RuntimeException $e) {
            wp_die(
                esc_html($e->getMessage()),
                esc_html__('無法下載備份', 'ys-cart-woocommerce-import'),
                ['response' => 409, 'back_link' => true]
            );
            exit;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        nocache_headers();
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $manager->downloadFilename() . '"');
        header('X-Content-Type-Options: nosniff');

        $handle = fopen('php://output', 'wb');
        if (!is_resource($handle)) {
            status_header(500);
            exit;
        }

        try {
            $manager->streamTo($handle);
        } catch (\Throwable $e) {
            // 已經開始輸出，沒辦法改狀態碼；檔尾沒有簽章行，還原時會被擋下。原因寫在檔尾，後台頁面讀出來顯示。
            fwrite($handle, self::incompleteTail($e));
        } finally {
            fclose($handle);
        }
        exit;
    }

    /** 下載停在一半時的檔尾：沒有完成的標記，加上一行原因（我方的句子；其他例外只寫類別與位置）。 */
    public static function incompleteTail(\Throwable $e): string
    {
        $why = $e::class === \RuntimeException::class
            ? $e->getMessage()
            : (new SqlBackupManager())->dumpBroke($e);

        return "\n-- BACKUP INCOMPLETE\n-- ys-cwci-reason: " . trim((string)preg_replace('/[\r\n\t ]+/', ' ', $why)) . "\n";
    }

    /** 最近幾次下載備份與還原的錯誤；和下載、還原同一道權限。 */
    public function errorLog($request)
    {
        if (!Permission::canManageDatabase()) {
            return Permission::databaseForbidden();
        }

        return ['rows' => YSCwciErrorLog::recent()];
    }

    /**
     * 超過主機上傳上限的檔案，PHP 收不到內容（超過 post_max_size 時連檔案這一欄都沒有），看起來像沒有選檔案。
     *
     * @return string 說明；不是太大就回空字串
     */
    private static function overUploadLimit(mixed $file): string
    {
        $limit = (int)wp_max_upload_size();
        $error = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_OK) : UPLOAD_ERR_OK;
        $dropped = $file === null && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit;
        if (!$dropped && $error !== UPLOAD_ERR_INI_SIZE && $error !== UPLOAD_ERR_FORM_SIZE) {
            return '';
        }

        return sprintf(
            /* translators: %d: upload limit in MB */
            __('備份檔太大，這個主機一次最多上傳 %d MB，資料沒有變動。請改用主機的資料庫工具還原，或請主機商調高上傳上限。', 'ys-cart-woocommerce-import'),
            max(1, intdiv($limit, 1048576))
        );
    }

    public function restore($request)
    {
        // 上傳還原等於執行上傳的 SQL：除了路由權限，這裡再核一次同一道資料庫權限。
        if (!Permission::canManageDatabase()) {
            return Permission::databaseForbidden();
        }

        $files = method_exists($request, 'get_file_params') ? (array)$request->get_file_params() : [];
        $file = $files['backup'] ?? null;
        if (!is_array($file) || empty($file['tmp_name'])) {
            return new \WP_Error(
                'ys_cwci_backup_missing',
                self::overUploadLimit($file) ?: __('請選擇要還原的 SQL 備份檔。', 'ys-cart-woocommerce-import'),
                ['status' => 400]
            );
        }

        $confirm = method_exists($request, 'get_param') ? (string)$request->get_param('confirm') : '';

        try {
            return [
                'restored' => (new SqlBackupManager())->restoreUploaded($file, $confirm),
            ];
        } catch (\RuntimeException $e) {
            // SqlBackupManager 丟出的訊息都是白話、不含資料庫原文。
            return new \WP_Error('ys_cwci_backup_restore_failed', $e->getMessage(), ['status' => 400]);
        } catch (\Throwable $e) {
            $facts = YSCwciErrorFacts::fromThrowable($e);
            $kept = false;
            try {
                $kept = (new ErrorRepository())->record(0, 'backup_restore', '', SqlBackupManager::LOG_UNEXPECTED . YSCwciErrorFacts::describe($facts));
            } catch (\Throwable $ignored) {
                // 錯誤表寫不進去不影響回應。
            }
            return new \WP_Error(
                'ys_cwci_backup_restore_failed',
                __('還原失敗。', 'ys-cart-woocommerce-import') . YSCwciErrorFacts::plain($facts) . ($kept ? SqlBackupManager::recordedNote() : ''),
                ['status' => 400]
            );
        }
    }
}
