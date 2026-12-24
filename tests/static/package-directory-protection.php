<?php
declare(strict_types=1);

/**
 * 0.8.0 改寫：搬站套件的保護要來自「放在哪裡」，不是 guard 檔。
 *
 * 舊版這支測試斷言 ProtectedDirectory 寫出 `Require all denied`、`Deny from all`、`web.config`，
 * 等於把「nginx 上無效的 .htaccess」寫成合格條件。guard 檔字串全綠，
 * 套件照樣在 uploads/ys-cart-wc-import/ 被直接下載。
 *
 * 改成釘下面四件事（去掉註解後比對，註解寫什麼都騙不過）：
 *   P1 PackageWriter／PackageController 不自己拿 uploads 路徑，也不寫死 ys-cart-wc-import 目錄，
 *      一律向 YSCwciPrivateStorage::ensureArea() 要位置。
 *   P2 ensureArea() 回空字串時停止寫入：PackageWriter 丟例外、上傳回 ys_cwci_storage_blocked；
 *      沒有任何退回 uploads 的分支。
 *   P3 YSCwciPrivateStorage 的放置順序：常數 → 網站根目錄外 → uploads（只有 denied）→ blocked；
 *      uploads 的 denied 必須經過正向對照組（$controlOk）。
 *   P4 根目錄外的位置要核上一層的對外服務記號、別的 WordPress、歸屬記號。
 *
 * 行為面（實際寫檔、探測、矩陣）在 tests/unit/private-storage-080.php。
 */

$root = dirname(__DIR__, 2);

$strip = static function (string $s): string {
    return (string)preg_replace('~//[^\n]*~', '', (string)preg_replace('~/\*[\s\S]*?\*/~', '', $s));
};
$read = static function (string $rel) use ($root, $strip): string {
    $path = $root . '/' . $rel;
    if (!is_file($path)) {
        throw new RuntimeException('Missing file: ' . $rel);
    }
    // 換行一律當 LF 比對：Windows 取出（core.autocrlf）的工作目錄是 CRLF，下面的函式本體比對用 \n 切。
    return $strip(str_replace("\r\n", "\n", (string)file_get_contents($path)));
};

$writer = $read('src/Packages/PackageWriter.php');
$controller = $read('src/Rest/PackageController.php');
$storage = $read('src/Security/YSCwciPrivateStorage.php');

$fail = [];

// P1
foreach (['PackageWriter' => $writer, 'PackageController' => $controller] as $name => $code) {
    if (str_contains($code, 'wp_upload_dir') || str_contains($code, "'ys-cart-wc-import")) {
        $fail[] = "P1 {$name} 仍自己組 uploads 路徑";
    }
    if (!str_contains($code, 'ensureArea(')) {
        $fail[] = "P1 {$name} 沒有向 YSCwciPrivateStorage::ensureArea() 要位置";
    }
}

// P2
if (!preg_match('/ensureArea\([^)]*\)[\s\S]{0,200}===\s*\'\'[\s\S]{0,200}throw new RuntimeException/', $writer)) {
    $fail[] = 'P2 PackageWriter 在 ensureArea() 回空時沒有丟例外';
}
if (!preg_match('/ensureArea\([^)]*\)[\s\S]{0,200}===\s*\'\'[\s\S]{0,300}ys_cwci_storage_blocked/', $controller)) {
    $fail[] = 'P2 PackageController 在 ensureArea() 回空時沒有回 ys_cwci_storage_blocked';
}

// P3
$placement = '';
if (preg_match('/function placement\(\)[\s\S]*?\n    }\n/', $storage, $m)) {
    $placement = $m[0];
}
$posOverride = strpos($placement, 'PLACEMENT_OVERRIDE');
$posOutside = strpos($placement, 'PLACEMENT_OUTSIDE');
$posUploads = strpos($placement, 'PLACEMENT_UPLOADS');
$posBlocked = strrpos($placement, 'PLACEMENT_BLOCKED');
if ($placement === '' || $posOverride === false || $posOutside === false || $posUploads === false || $posBlocked === false
    || !($posOverride < $posOutside && $posOutside < $posUploads && $posUploads < $posBlocked)) {
    $fail[] = 'P3 placement() 的順序不是 常數 → 根目錄外 → uploads → blocked';
}
if (!preg_match("/'denied'\s*===\s*\\\$this->uploadsState\(\)/", $placement)) {
    $fail[] = 'P3 uploads 只能在探測結果為 denied 時使用';
}
if (substr_count($storage, "\$state = \$controlOk ? 'denied' : 'unknown';") !== 1) {
    $fail[] = 'P3 探測的 denied 沒有經過正向對照組';
}

// P4（別的 WordPress 用 glob 上一層每個子目錄的 wp-load.php；字面不能寫成斜線星號，去註解時會被吃掉）
foreach (["'index.php'", "'index.html'", "'index.htm'", "'wp-load.php'", "'wp-blog-header.php'", 'glob(', "'/wp-load.php'", 'OWNER_FILE', 'hash_hmac(', 'hash_equals('] as $needle) {
    if (!str_contains($storage, $needle)) {
        $fail[] = "P4 根目錄外的判斷缺少 {$needle}";
    }
}

// P5 常數只當上一層：實際的根是 <常數>/ys-cwci-private；指到網站範圍的根或上層一律拒絕；
//    只對自己剛建立的目錄 chmod。
$overrideRoot = '';
if (preg_match('/function overrideRoot\(\)[\s\S]*?\n    }\n/', $storage, $m)) {
    $overrideRoot = $m[0];
}
if ($overrideRoot === '' || !str_contains($overrideRoot, 'self::OUTSIDE_DIR')) {
    $fail[] = 'P5 常數位置的根不是 <常數>/ys-cwci-private';
}
if (!str_contains($storage, "'override_unsafe_location'")) {
    $fail[] = 'P5 常數指到 ABSPATH、wp-content、uploads 或它們的上層時沒有拒絕';
}
$makeDir = '';
if (preg_match('/function makeDir\([\s\S]*?\n    }\n/', $storage, $m)) {
    $makeDir = $m[0];
}
if ($makeDir === '' || preg_match('/is_dir\([^)]*\)[\s\S]{0,40}\)\s*\{\s*return true;/', $makeDir) !== 1) {
    $fail[] = 'P5 makeDir() 遇到既有目錄要直接回 true、不 chmod';
}

if ($fail !== []) {
    throw new RuntimeException("package-directory-protection FAILED:\n- " . implode("\n- ", $fail));
}

echo "PASS package storage protection comes from placement, not guard files\n";
