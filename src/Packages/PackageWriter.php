<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Packages;

defined('ABSPATH') || exit;

use RuntimeException;
use ZipArchive;
use YangSheep\YsCartWooImport\Security\ProtectedDirectory;
use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;

/**
 * 匯出套件的工作檔與 zip。
 *
 * 0.8.0：位置一律向 YSCwciPrivateStorage 要（私有根的 packages 區）；拿不到位置就丟例外，
 * 不再退回 uploads。套件代號只收伺服器產生的 32 hex。zip 成功後立刻刪掉工作目錄。
 */
final class PackageWriter
{
    private string $dir;

    /** @param string|null $dir 只給測試指定暫存目錄用；正式流程一律傳 null。 */
    public function __construct(?string $dir = null)
    {
        if ($dir === null) {
            $storage = YSCwciPrivateStorage::current();
            $dir = $storage->ensureArea(YSCwciPrivateStorage::AREA_PACKAGES);
            if ($dir === '') {
                throw new RuntimeException($storage->blockedMessage());
            }
        } else {
            ProtectedDirectory::ensure($dir, ['.zip', '.json', '.jsonl']);
        }

        $this->dir = rtrim($dir, '/\\');
    }

    public function appendJsonLine(string $packageId, string $fileName, array $record): void
    {
        if (!PackageReader::isSafeEntryName($fileName)) {
            throw new RuntimeException('Unsafe package file name.');
        }

        $path = $this->workingPath($packageId, $fileName);
        $line = wp_json_encode($record, JSON_UNESCAPED_UNICODE) . "\n";
        file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
    }

    public function writeManifest(string $packageId, array $manifest): void
    {
        file_put_contents(
            $this->workingPath($packageId, 'manifest.json'),
            wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }

    public function ensureFile(string $packageId, string $fileName): void
    {
        if (!PackageReader::isSafeEntryName($fileName)) {
            throw new RuntimeException('Unsafe package file name.');
        }

        $path = $this->workingPath($packageId, $fileName);
        if (!is_file($path)) {
            file_put_contents($path, '');
        }
    }

    public function resetPackage(string $packageId): void
    {
        $base = $this->dir . '/' . $this->safePackageId($packageId);
        if (is_dir($base)) {
            YSCwciPrivateStorage::removeTree($base);
            if (is_dir($base)) {
                throw new RuntimeException('Unable to reset package working directory.');
            }
        }

        $zipPath = $this->dir . '/' . $this->safePackageId($packageId) . '.zip';
        if (is_file($zipPath) && !unlink($zipPath)) {
            throw new RuntimeException('Unable to reset package zip.');
        }
    }

    public function zip(string $packageId): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP zip extension is required to create migration packages.');
        }

        $base = $this->workingDir($packageId);
        // v0.2.4 path traversal fix；0.8.0 起代號只收 32 hex。
        $zipPath = $this->dir . '/' . $this->safePackageId($packageId) . '.zip';
        $zip = new ZipArchive();

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create package zip.');
        }

        foreach (YSCwciPrivateStorage::entries($base) as $name) {
            $file = $base . '/' . $name;
            if (is_file($file) && self::isPackageEntry($name)) {
                $zip->addFile($file, $name);
            }
        }

        if (!$zip->close()) {
            @unlink($zipPath);
            throw new RuntimeException('Unable to write package zip.');
        }
        @chmod($zipPath, 0600);

        // 工作檔的內容都已在 zip 裡：打包成功就刪掉整個工作目錄。
        YSCwciPrivateStorage::removeTree($base);

        return $zipPath;
    }

    private static function isPackageEntry(string $name): bool
    {
        return PackageReader::isSafeEntryName($name)
            && ($name === 'manifest.json' || str_ends_with($name, '.jsonl'));
    }

    private function workingPath(string $packageId, string $fileName): string
    {
        return $this->workingDir($packageId) . '/' . $fileName;
    }

    private function workingDir(string $packageId): string
    {
        $path = $this->dir . '/' . $this->safePackageId($packageId);
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Unable to create package working directory.');
        }

        return $path;
    }

    private function safePackageId(string $packageId): string
    {
        if (!YSCwciPrivateStorage::isRef($packageId)) {
            throw new RuntimeException('Invalid package id. Please create a new export job.');
        }

        return $packageId;
    }
}
