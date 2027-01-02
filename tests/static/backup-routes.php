<?php
declare(strict_types=1);

/**
 * 0.8.0 改寫：備份路由只剩「串流下載」與「上傳還原」。
 *
 * 舊版釘的是 `/backups/(?P<file>...)/download|restore` 這組「伺服器上有備份檔」的路由；
 * 主機不再保留備份，這組路由一併拿掉。
 *
 * 下載整庫傾印與還原上傳的 SQL 敏感度相同，兩條路由改用同一道
 * Permission::databaseAdmin（GET 也要 nonce；單站 manage_options、多站網路 super admin；不吃核心委派）。
 */

$root = dirname(__DIR__, 2);
// 換行一律當 LF 比對：Windows 取出（core.autocrlf）的工作目錄是 CRLF，下面的函式本體比對用 \n 切。
$source = static fn (string $path): string => str_replace("\r\n", "\n", (string)file_get_contents($path));
$rest = $source($root . '/src/Rest/RestController.php');
$controllerPath = $root . '/src/Rest/BackupController.php';
$permission = $source($root . '/src/Rest/Permission.php');

if (!is_file($controllerPath)) {
    throw new RuntimeException('BackupController must exist.');
}
$controller = $source($controllerPath);

$fail = [];
foreach ([
    "use YangSheep\\YsCartWooImport\\Rest\\BackupController;",
    "new BackupController()",
] as $needle) {
    if (strpos($rest, $needle) === false) {
        $fail[] = "缺少 {$needle}";
    }
}
if (!preg_match("#'/backups/download'[\\s\\S]{0,200}'methods' => 'GET'[\\s\\S]{0,200}'databaseAdmin'#", $rest)) {
    $fail[] = '/backups/download 要是 GET 並用 databaseAdmin（GET 也要 nonce）';
}
if (!preg_match("#'/backups/restore'[\\s\\S]{0,200}'methods' => 'POST'[\\s\\S]{0,200}Permission::class, 'databaseAdmin'#", $rest)) {
    $fail[] = '/backups/restore 要是 POST 並用 databaseAdmin';
}
if (!preg_match("#'/backups/errors'[\\s\\S]{0,200}'methods' => 'GET'[\\s\\S]{0,200}'databaseAdmin'#", $rest)) {
    $fail[] = '/backups/errors 要是 GET 並用 databaseAdmin';
}
if (str_contains($rest, "'/backups/(?P<file>") || preg_match("#'/backups',\\s*\\[#", $rest)) {
    $fail[] = '不該再有伺服器端備份列表、刪除或依檔名下載／還原的路由';
}
foreach (['public function download(', 'public function restore(', 'streamTo(', 'restoreUploaded(', 'Permission::canManageDatabase()'] as $needle) {
    if (!str_contains($controller, $needle)) {
        $fail[] = "BackupController 缺少 {$needle}";
    }
}
foreach (['readfile(', 'safeBackupPath(', '->list(', '->delete('] as $forbidden) {
    if (str_contains($controller, $forbidden)) {
        $fail[] = "BackupController 不該再有 {$forbidden}";
    }
}

// databaseAdmin：一律核 nonce，再核 is_super_admin（多站）或 manage_options（單站），中間不得委派給 YSAdminRestAuth。
$databaseAdmin = '';
if (preg_match('/public static function databaseAdmin\([\s\S]*?\n    }\n/', $permission, $m)) {
    $databaseAdmin = $m[0];
}
$canManage = '';
if (preg_match('/public static function canManageDatabase\([\s\S]*?\n    }\n/', $permission, $m)) {
    $canManage = $m[0];
}
if ($databaseAdmin === '' || !str_contains($databaseAdmin, "wp_verify_nonce(") || !str_contains($databaseAdmin, 'self::canManageDatabase()')) {
    $fail[] = 'databaseAdmin 要先核 nonce 再呼叫 canManageDatabase()';
}
if ($canManage === '' || !str_contains($canManage, 'is_super_admin()') || !str_contains($canManage, "current_user_can('manage_options')")) {
    $fail[] = 'canManageDatabase 要在多站核 is_super_admin()、單站核 manage_options';
}
if (str_contains($databaseAdmin . $canManage, 'YSAdminRestAuth')) {
    $fail[] = 'databaseAdmin／canManageDatabase 不能吃核心的權限委派';
}

if ($fail !== []) {
    throw new RuntimeException("backup-routes FAILED:\n- " . implode("\n- ", $fail));
}

echo "PASS backup routes are stream download and upload restore only, behind databaseAdmin\n";
