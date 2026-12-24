<?php
declare(strict_types=1);

// The sources stop at once without ABSPATH (only WordPress loads them): define it first, or this file runs nothing.
define('ABSPATH', __DIR__ . '/');

$root = dirname(__DIR__, 2);
$writerFile = $root . '/src/Packages/PackageWriter.php';
$readerFile = $root . '/src/Packages/PackageReader.php';
$protectedDirFile = $root . '/src/Security/ProtectedDirectory.php';
// 0.8.0：PackageWriter 的代號檢查與工作目錄刪除交給私有儲存類別。
$privateStorageFile = $root . '/src/Security/YSCwciPrivateStorage.php';

if (!is_file($writerFile) || !is_file($readerFile) || !is_file($protectedDirFile) || !is_file($privateStorageFile)) {
    throw new RuntimeException('Package writer or reader is missing.');
}

if (!function_exists('wp_mkdir_p')) {
    function wp_mkdir_p($path): bool
    {
        return is_dir($path) || mkdir((string)$path, 0777, true);
    }
}

if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, $flags = 0): string
    {
        return (string)json_encode($data, (int)$flags);
    }
}

if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4(): string
    {
        return '00000000-0000-4000-8000-000000000000';
    }
}

$pass = 0;
$fail = 0;
function check(bool $ok, string $label): void
{
    $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail'];
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
}

require_once $readerFile;
require_once $protectedDirFile;
require_once $privateStorageFile;
require_once $writerFile;

$writerClass = 'YangSheep\\YsCartWooImport\\Packages\\PackageWriter';
$storageClass = 'YangSheep\\YsCartWooImport\\Security\\YSCwciPrivateStorage';
check(class_exists($writerClass) && method_exists($writerClass, 'resetPackage'), 'PW0 PackageWriter loads and has resetPackage()');

$dir = sys_get_temp_dir() . '/ys-cwci-package-writer-reset-' . bin2hex(random_bytes(4));
// The folder is removed however the test ends.
register_shutdown_function(static function () use ($dir, $storageClass): void {
    if (class_exists($storageClass)) {
        $storageClass::removeTree($dir);
    }
});
$read = static function (string $id) use ($dir): array {
    $lines = @file($dir . '/' . $id . '/orders.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    return is_array($lines) ? $lines : [];
};

$writer = new $writerClass($dir);
// 0.8.0：套件代號只收伺服器產生的 32 hex（舊值 'same-second-package' 會被拒絕）。
$packageId = str_repeat('5', 32);
$otherId = str_repeat('6', 32);

$writer->appendJsonLine($packageId, 'orders.jsonl', ['source_id' => 'stale']);
file_put_contents($dir . '/' . $packageId . '.zip', 'stale zip');
$writer->appendJsonLine($otherId, 'orders.jsonl', ['source_id' => 'other']);
file_put_contents($dir . '/' . $otherId . '.zip', 'other zip');

$error = '';
try {
    $writer->resetPackage($packageId);
    $writer->appendJsonLine($packageId, 'orders.jsonl', ['source_id' => 'fresh']);
} catch (Throwable $e) {
    $error = $e->getMessage();
}
check($error === '', 'PW1 a reset of a written package goes through' . ($error === '' ? '' : ': ' . $error));

$lines = $read($packageId);
check(count($lines) === 1 && str_contains($lines[0], 'fresh'), 'PW2 a reset removes the stale lines before a new export starts');
check(!is_file($dir . '/' . $packageId . '.zip'), 'PW3 a reset removes the stale zip');
check($read($otherId) !== [] && is_file($dir . '/' . $otherId . '.zip'), 'PW4 another package in the same folder is kept');

$error = '';
try {
    $writer->resetPackage(str_repeat('7', 32));
} catch (Throwable $e) {
    $error = $e->getMessage();
}
check($error === '', 'PW5 a reset of a package that was never written does nothing');

// The id leads back into this same folder to the other package, so a reset that skipped the id check would remove it.
$refused = false;
try {
    $writer->resetPackage('../' . basename($dir) . '/' . $otherId);
} catch (RuntimeException $e) {
    $refused = true;
}
check($refused && $read($otherId) !== [] && is_file($dir . '/' . $otherId . '.zip'),
    'PW6 a package id that is not 32 hex is refused before anything is removed, even one that leads back to another package');

echo "Package writer reset: {$pass} PASS / {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
