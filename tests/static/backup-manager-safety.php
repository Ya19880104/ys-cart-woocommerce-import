<?php
declare(strict_types=1);

/**
 * 0.8.0 改寫：SQL 備份不落地。
 *
 * 舊版斷言 `wp_upload_dir()`、`ys-cart-wc-import/backups`、`.htaccess`、`Deny from all`、`web.config`、
 * `pre_restore_backup` 都要存在，也就是把「整庫傾印放在 uploads、只靠 .htaccess」寫成合約。
 * 原則：線上不保留備份，尤其是資料庫。備份直接串流下載，還原時上傳。
 *
 * 去掉註解後比對：
 *   B1 SqlBackupManager 不碰 uploads、不建任何檔（沒有 file_put_contents、rename、.tmp、mkdir，
 *      也不用寫入模式 fopen；還原要邊讀邊切，允許用唯讀 'rb' 開 PHP 上傳暫存檔）。
 *   B2 有 streamTo($handle) 與 restoreUploaded()；還原只讀 PHP 上傳暫存檔（is_uploaded_file），
 *      finally 內刪掉暫存檔。
 *   B3 還原仍要求輸入 RESTORE，並檢查檔頭與完成標記。
 *   B4 沒有「還原前自動再備份一份」到主機（pre_restore_backup / $this->create()）。
 *   B5 傾印邊寫邊算 HMAC（專用 option 金鑰，不用 wp_salt），還原先驗章。
 *   B6 傾印用一致性快照並依主鍵排序；還原先寫暫存表，最後一句 RENAME TABLE 交換。
 *   B7 還原開頭 set_time_limit(0) 與 ignore_user_abort(true)。
 */

$root = dirname(__DIR__, 2);
$path = $root . '/src/Backups/SqlBackupManager.php';
if (!is_file($path)) {
    throw new RuntimeException('SqlBackupManager must exist.');
}
$code = (string)preg_replace('~//[^\n]*~', '', (string)preg_replace('~/\*[\s\S]*?\*/~', '', (string)file_get_contents($path)));

$fail = [];
foreach (['wp_upload_dir', 'ys-cart-wc-import', 'file_put_contents(', 'rename(', ".tmp'", 'pre_restore_backup', '$this->create(', 'htaccess', 'web.config', 'mkdir', 'wp_salt('] as $forbidden) {
    if (str_contains($code, $forbidden)) {
        $fail[] = "B1/B4/B5 不該出現 {$forbidden}";
    }
}
if (preg_match_all('/fopen\(([^;]*)\)/', $code, $opens)) {
    foreach ($opens[1] as $args) {
        if (!preg_match("/,\s*'rb'\s*$/", $args)) {
            $fail[] = 'B1 只准用唯讀 rb 開檔：fopen(' . trim($args) . ')';
        }
    }
}
foreach ([
    'public function streamTo($handle)',
    'public function restoreUploaded(array $file, string $confirm)',
    'is_uploaded_file(',
    "\$confirm !== 'RESTORE'",
    'HEADER_PREFIX',
    'COMPLETE_MARKER',
    'hasManagedBackupHeader',
    'isCompleteBackup',
    'finally',
    'HASH_HMAC',
    'OPTION_SIGNING_KEY',
    'hash_equals(',
    'START TRANSACTION WITH CONSISTENT SNAPSHOT',
    "Key_name = 'PRIMARY'",
    ' ORDER BY ',
    'RENAME TABLE ',
    'set_time_limit(0)',
    'ignore_user_abort(true)',
] as $needle) {
    if (!str_contains($code, $needle)) {
        $fail[] = "B2/B3/B5/B6/B7 缺少 {$needle}";
    }
}
if (!preg_match('/finally\s*\{[\s\S]{0,200}unlink\(/', $code)) {
    $fail[] = 'B2 finally 內沒有刪掉上傳暫存檔';
}
if (!preg_match('/function restoreUploaded\([\s\S]{0,900}set_time_limit\(0\)[\s\S]{0,200}ignore_user_abort\(true\)/', $code)) {
    $fail[] = 'B7 restoreUploaded 開頭沒有 set_time_limit(0) 與 ignore_user_abort(true)';
}

if ($fail !== []) {
    throw new RuntimeException("backup-manager-safety FAILED:\n- " . implode("\n- ", $fail));
}

echo "PASS SQL backups stream to the browser, are signed, and restore through staging tables\n";
