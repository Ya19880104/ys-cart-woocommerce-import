<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Security;

defined('ABSPATH') || exit;

/**
 * 0.8.0：處理 0.7.x 放在 uploads/ys-cart-wc-import/ 的舊檔。
 *
 * - SQL 備份（.sql）與不完整的傾印（.sql.tmp）一律刪除，不搬。
 * - 匯出工作目錄（jsonl、manifest.json）直接刪除，內容和 zip 重複。
 * - zip（匯出套件、上傳的套件）：超過保存時間就刪；未滿時，私有根可用就逐檔
 *   「複製 → 核 sha256 → 改名 → 再核 → 刪來源」搬進去。
 *   私有根不可用（blocked）時，只有進行中工作引用的 zip 留在原處（後台顯示數量與大小），
 *   其餘直接刪掉——留在公開的舊目錄就是曝露。
 * - run() 可限制每輪搬幾個 zip、跑幾秒；SQL、工作檔與過期檔不受上限影響，一律照刪。
 * - 認不得的檔不動，只計數。
 * - 只記筆數，不記檔名或路徑。
 * - 舊目錄清空後連 guard 檔一起移除；同時寫下完成記號，舊位置的唯讀相容就此關閉。
 */
final class YSCwciLegacyStorageMigrator
{
    public const OPTION_RESULT = 'ys_cwci_storage_legacy_result';

    private const GUARD_FILES = ['index.php', '.htaccess', 'web.config'];

    private YSCwciPrivateStorage $storage;

    /** @var callable(array<int, string>, string): void */
    private $onMoved;

    /** @var array<string, true> 進行中工作引用的路徑（正規化後的 realpath） */
    private array $active = [];

    /**
     * @param callable(array<int, string>, string): void $onMoved 搬完一個 zip 時呼叫（舊路徑的各種寫法、新路徑），
     *                                                          用來更新工作資料表裡的 file_path。
     * @param array<int, string> $activePaths 進行中工作引用的路徑；blocked 時只有這些 zip 留在原處。
     */
    public function __construct(YSCwciPrivateStorage $storage, callable $onMoved, array $activePaths = [])
    {
        $this->storage = $storage;
        $this->onMoved = $onMoved;
        foreach ($activePaths as $path) {
            $path = (string)$path;
            if ($path === '') {
                continue;
            }
            $real = realpath($path);
            $this->active[YSCwciPrivateStorage::norm($real !== false ? $real : $path)] = true;
        }
    }

    /**
     * @param int $maxMoves   每輪最多搬幾個 zip（0 = 不限）
     * @param int $maxSeconds 每輪最多花幾秒搬 zip（0 = 不限）
     * @return array<string, int>
     */
    public function run(int $maxMoves = 0, int $maxSeconds = 0): array
    {
        $counts = ['moved' => 0, 'deleted_sql' => 0, 'deleted_other' => 0, 'kept' => 0, 'unmanaged' => 0, 'failed' => 0];
        $dir = $this->storage->legacyDir();
        if ($dir === '' || !is_dir($dir)) {
            return $counts;
        }

        $started = time();
        $cutoff = time() - YSCwciStorageMaintenance::packageTtl();

        foreach ($this->classify($dir) as [$path, $kind]) {
            switch ($kind) {
                case 'sql':
                    if (@unlink($path)) {
                        ++$counts['deleted_sql'];
                    } else {
                        ++$counts['failed'];
                    }
                    break;
                case 'work':
                    if (@unlink($path)) {
                        ++$counts['deleted_other'];
                    } else {
                        ++$counts['failed'];
                    }
                    break;
                case 'package':
                case 'upload':
                    if ((int)@filemtime($path) <= $cutoff) {
                        if (@unlink($path)) {
                            ++$counts['deleted_other'];
                        } else {
                            ++$counts['failed'];
                        }
                        break;
                    }
                    $area = $kind === 'upload' ? YSCwciPrivateStorage::AREA_INCOMING : YSCwciPrivateStorage::AREA_PACKAGES;
                    $target = $this->storage->ensureArea($area);
                    if ($target === '') {
                        if ($this->isActive($path)) {
                            ++$counts['kept'];
                        } elseif (@unlink($path)) {
                            ++$counts['deleted_other'];
                        } else {
                            ++$counts['failed'];
                        }
                        break;
                    }
                    if (($maxMoves > 0 && $counts['moved'] >= $maxMoves)
                        || ($maxSeconds > 0 && time() - $started >= $maxSeconds)) {
                        // 這一輪的上限到了，留到下一輪。
                        ++$counts['kept'];
                        break;
                    }
                    $variants = $this->pathVariants($path);
                    $new = $this->move($path, $target);
                    if ($new === '') {
                        ++$counts['kept'];
                        ++$counts['failed'];
                        break;
                    }
                    ++$counts['moved'];
                    ($this->onMoved)($variants, $new);
                    break;
                default:
                    ++$counts['unmanaged'];
            }
        }

        $this->cleanup($dir);
        // 後台每次載入都會跑一次：沒有實際搬移或刪除時不重寫紀錄。
        if ($counts['moved'] + $counts['deleted_sql'] + $counts['deleted_other'] > 0 || get_option(self::OPTION_RESULT, false) === false) {
            $this->record($counts);
        }
        $this->markDoneIfGone($dir);

        return $counts;
    }

    /**
     * 只回數量與大小（後台警示用），不回檔名。
     *
     * @return array{files: int, bytes: int, sql_files: int, unmanaged: int}
     */
    public function inventory(): array
    {
        $inventory = ['files' => 0, 'bytes' => 0, 'sql_files' => 0, 'unmanaged' => 0];
        $dir = $this->storage->legacyDir();
        if ($dir === '' || !is_dir($dir)) {
            return $inventory;
        }

        foreach ($this->classify($dir) as [$path, $kind]) {
            if ($kind === 'package' || $kind === 'upload' || $kind === 'work') {
                ++$inventory['files'];
                $inventory['bytes'] += (int)@filesize($path);
            } elseif ($kind === 'sql') {
                ++$inventory['sql_files'];
                $inventory['bytes'] += (int)@filesize($path);
            } else {
                ++$inventory['unmanaged'];
            }
        }

        return $inventory;
    }

    /**
     * 「全部刪除」：舊目錄內本外掛的檔全部刪掉；認不得的檔保留。
     *
     * @return array<string, int>
     */
    public function purgeAll(): array
    {
        $counts = ['moved' => 0, 'deleted_sql' => 0, 'deleted_other' => 0, 'kept' => 0, 'unmanaged' => 0, 'failed' => 0];
        $dir = $this->storage->legacyDir();
        if ($dir === '' || !is_dir($dir)) {
            return $counts;
        }

        foreach ($this->classify($dir) as [$path, $kind]) {
            if ($kind === 'unmanaged') {
                ++$counts['unmanaged'];
                continue;
            }
            $key = $kind === 'sql' ? 'deleted_sql' : 'deleted_other';
            if (@unlink($path)) {
                ++$counts[$key];
            } else {
                ++$counts['failed'];
            }
        }

        $this->cleanup($dir);
        $this->record($counts);
        $this->markDoneIfGone($dir);

        return $counts;
    }

    private function isActive(string $path): bool
    {
        $real = realpath($path);

        return isset($this->active[YSCwciPrivateStorage::norm($real !== false ? $real : $path)]);
    }

    /** 舊目錄整個不見了：寫下完成記號，之後舊位置的 zip 一律不收。 */
    private function markDoneIfGone(string $dir): void
    {
        if (!is_dir($dir) && get_option(YSCwciPrivateStorage::OPTION_LEGACY_DONE, false) === false) {
            update_option(YSCwciPrivateStorage::OPTION_LEGACY_DONE, time(), true);
        }
    }

    /**
     * 列出舊目錄內每個檔案與類型：sql、work、package、upload、unmanaged（guard 檔不列）。
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function classify(string $dir): array
    {
        $items = [];
        foreach (YSCwciPrivateStorage::entries($dir) as $name) {
            $path = $dir . '/' . $name;
            if (is_file($path)) {
                if (in_array($name, self::GUARD_FILES, true)) {
                    continue;
                }
                $items[] = [$path, str_ends_with(strtolower($name), '.zip') ? 'package' : 'unmanaged'];
                continue;
            }
            if (!is_dir($path) || is_link($path)) {
                $items[] = [$path, 'unmanaged'];
                continue;
            }
            foreach (YSCwciPrivateStorage::entries($path) as $child) {
                $childPath = $path . '/' . $child;
                if (!is_file($childPath)) {
                    $items[] = [$childPath, 'unmanaged'];
                    continue;
                }
                if (in_array($child, self::GUARD_FILES, true)) {
                    continue;
                }
                $items[] = [$childPath, $this->childKind($name, strtolower($child))];
            }
        }

        return $items;
    }

    private function childKind(string $parent, string $child): string
    {
        if ($parent === 'backups') {
            return (str_ends_with($child, '.sql') || str_ends_with($child, '.sql.tmp')) ? 'sql' : 'unmanaged';
        }
        if ($parent === 'uploads') {
            return str_ends_with($child, '.zip') ? 'upload' : 'unmanaged';
        }

        return (str_ends_with($child, '.jsonl') || $child === 'manifest.json') ? 'work' : 'unmanaged';
    }

    /** 複製 → 核 sha256 → 改名 → 再核 → 刪來源；任何一步失敗都保留來源，回空字串。 */
    private function move(string $source, string $targetDir): string
    {
        $hash = @hash_file('sha256', $source);
        if (!is_string($hash)) {
            return '';
        }

        $final = $targetDir . '/' . YSCwciPrivateStorage::newRef() . '.zip';
        $temp = $final . YSCwciPrivateStorage::TEMP_SUFFIX;
        $mtime = (int)@filemtime($source);

        if (!@copy($source, $temp) || @hash_file('sha256', $temp) !== $hash) {
            @unlink($temp);
            return '';
        }
        @chmod($temp, 0600);
        if (!@rename($temp, $final)) {
            @unlink($temp);
            return '';
        }
        if (@hash_file('sha256', $final) !== $hash) {
            @unlink($final);
            return '';
        }
        // 保存時間從原檔建立時算起，搬家不會延長留存。
        if ($mtime > 0) {
            @touch($final, $mtime);
        }
        if (!@unlink($source)) {
            // 來源刪不掉：撤掉新檔，只留一份（工作資料表仍指向舊位置），下一輪再試或用「全部刪除」。
            @unlink($final);
            return '';
        }

        return $final;
    }

    /**
     * 工作資料表裡這個檔可能出現的寫法（realpath、正規化、未經 realpath 的 uploads 位置）。
     *
     * @return array<int, string>
     */
    private function pathVariants(string $path): array
    {
        $variants = [$path];
        $real = realpath($path);
        if ($real !== false) {
            $variants[] = $real;
            $variants[] = YSCwciPrivateStorage::norm($real);
        }
        $legacy = $this->storage->legacyDir();
        $legacyRaw = $this->storage->legacyDirRaw();
        if ($legacy !== '' && $legacyRaw !== '' && $legacyRaw !== $legacy && str_starts_with($path, $legacy . '/')) {
            $variants[] = $legacyRaw . substr($path, strlen($legacy));
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $variants[] = str_replace('/', '\\', $path);
        }

        return array_values(array_unique(array_filter($variants, 'strlen')));
    }

    /** 由下往上：子目錄只剩 guard 檔就連 guard 一起刪掉；最後舊目錄本身也一樣。 */
    private function cleanup(string $dir): void
    {
        foreach (YSCwciPrivateStorage::entries($dir) as $name) {
            $path = $dir . '/' . $name;
            if (is_dir($path) && !is_link($path)) {
                $this->removeIfOnlyGuards($path);
            }
        }
        $this->removeIfOnlyGuards($dir);
    }

    private function removeIfOnlyGuards(string $dir): void
    {
        foreach (YSCwciPrivateStorage::entries($dir) as $name) {
            if (!in_array($name, self::GUARD_FILES, true) || !is_file($dir . '/' . $name)) {
                return;
            }
        }
        foreach (self::GUARD_FILES as $name) {
            if (is_file($dir . '/' . $name)) {
                @unlink($dir . '/' . $name);
            }
        }
        @rmdir($dir);
    }

    /** @param array<string, int> $counts */
    private function record(array $counts): void
    {
        update_option(self::OPTION_RESULT, $counts + ['at' => time()], false);
    }
}
