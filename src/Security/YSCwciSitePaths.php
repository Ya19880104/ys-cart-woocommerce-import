<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Security;

defined('ABSPATH') || exit;

/**
 * 某個檔案位置從網址讀不讀得到：網站根目錄底下的任何位置都算，不只 WordPress 自己的資料夾。
 *
 * WordPress 裝在子目錄時，網站根目錄在它的上層。根目錄用下面幾種線索找，找到幾個就擋幾個：
 *   1. WordPress、wp-content、uploads、外掛資料夾本身。
 *   2. 網頁請求看過的 DOCUMENT_ROOT（指令列沒有這個值，讀存放位置判斷時記下來的）。
 *   3. 網站網址帶路徑時（https://example.com/shop），由 WordPress 的資料夾往上扣掉同名的幾層。
 *   4. 上層資料夾裡有首頁檔，或名稱就是主機慣用的網站根目錄名稱。
 *   5. 上面每一個資料夾第一層的資料夾連結指到的位置（網址照樣走得進去）。
 *
 * 要檢查的路徑沿路每個符號連結都跟著走一次，連結前後的位置都要在外面才算外面。
 * 只讀資料夾，不發網路請求、不寫任何東西。
 */
final class YSCwciSitePaths
{
    /** 上層出現這些檔，代表那一層自己就對外服務。 */
    private const HOME_FILES = ['index.php', 'index.html', 'index.htm', 'wp-load.php', 'wp-blog-header.php'];
    /** 主機慣用的網站根目錄名稱。 */
    private const ROOT_NAMES = ['public_html', 'htdocs', 'httpdocs', 'wwwroot', 'webroot', 'www', 'html'];
    private const MAX_LINKS = 40;

    /** @var array<string, true> 比對用的寫法（見 key()）。 */
    private array $roots = [];

    /** @param array<string, mixed> $context abspath、content_dir、uploads_dir、plugin_dir、site_url、document_roots */
    public function __construct(array $context)
    {
        $wordpress = (string)($context['abspath'] ?? '');
        foreach ([$wordpress, (string)($context['content_dir'] ?? ''), (string)($context['uploads_dir'] ?? ''), (string)($context['plugin_dir'] ?? '')] as $dir) {
            $this->add($dir, true);
        }
        foreach ((array)($context['document_roots'] ?? []) as $dir) {
            $this->add((string)$dir);
        }
        foreach (array_unique([self::lexical($wordpress), self::real($wordpress)]) as $dir) {
            $this->add(self::aboveByAddress($dir, (string)($context['site_url'] ?? '')));
            foreach (self::aboveByLooks($dir) as $above) {
                $this->add($above);
            }
        }
        foreach (array_keys($this->roots) as $dir) {
            $this->addLinkTargets($dir);
        }
    }

    public static function fromWordPress(): self
    {
        // ABSPATH 用原本的寫法，不用解開連結之後的：連結兩邊都要擋。
        return new self([
            'abspath' => ABSPATH,
            'plugin_dir' => defined('WP_PLUGIN_DIR') ? (string)constant('WP_PLUGIN_DIR') : '',
        ] + YSCwciPrivateStorage::fromWordPress()->siteDirs());
    }

    /** 這個檔案（還沒建立也可以）放在這裡，從網址讀不讀得到。 */
    public function exposes(string $file): bool
    {
        foreach (self::places($file) as $place) {
            $place = self::key($place);
            foreach ($this->roots as $root => $_) {
                if ($place === $root || str_starts_with($place, rtrim((string)$root, '/') . '/')) {
                    return true;
                }
            }
        }

        return false;
    }

    /** $wholeDisk＝false 時不收整顆磁碟：有些環境的 DOCUMENT_ROOT 是「/」，不代表整台都對外。 */
    private function add(string $dir, bool $wholeDisk = false): void
    {
        if (trim($dir) === '') {
            return;
        }
        foreach ([self::lexical($dir), self::real($dir)] as $path) {
            if ($wholeDisk || preg_match('#^(?:[a-z]:)?/?\z#i', $path) !== 1) {
                $this->roots[self::key($path)] = true;
            }
        }
    }

    /** 網站資料夾第一層的資料夾連結：連到哪裡，那裡就跟著對外。 */
    private function addLinkTargets(string $dir): void
    {
        foreach (@scandir($dir === '' ? '/' : $dir) ?: [] as $name) {
            $path = rtrim($dir, '/') . '/' . $name;
            if ($name === '.' || $name === '..' || !@is_dir($path)) {
                continue;
            }
            // Windows 的資料夾連結不一定被認成符號連結，所以比實際位置。
            if (self::key(self::real($path)) !== self::key(self::real($dir) . '/' . $name)) {
                $this->add($path, true);
            }
        }
    }

    /** 網址路徑的最後幾層和資料夾同名時，扣掉那幾層；對不上就沒有線索。 */
    private static function aboveByAddress(string $dir, string $url): string
    {
        $parts = array_values(array_filter(explode('/', rawurldecode((string)parse_url($url, PHP_URL_PATH))), 'strlen'));
        $above = $dir;
        while ($parts !== [] && strcasecmp((string)end($parts), basename($above)) === 0) {
            array_pop($parts);
            $above = dirname($above);
        }

        return $above === $dir ? '' : $above;
    }

    /** @return list<string> */
    private static function aboveByLooks(string $dir): array
    {
        $found = [];
        $named = in_array(strtolower(basename($dir)), self::ROOT_NAMES, true);
        for ($above = dirname($dir); $above !== $dir && $above !== '.'; $dir = $above, $above = dirname($above)) {
            foreach (self::HOME_FILES as $file) {
                if (@file_exists(rtrim($above, '/') . '/' . $file)) {
                    $found[] = $above;
                    break;
                }
            }
            // 只認最靠近的一層；/var/www 是放很多網站的地方，不是某個網站的根目錄。
            if (!$named && in_array(strtolower(basename($above)), self::ROOT_NAMES, true) && $above !== '/var/www') {
                $named = true;
                $found[] = $above;
            }
        }

        return $found;
    }

    /**
     * 寫到這個路徑時，檔案會出現在哪些位置：打進來的寫法、沿路每個符號連結前後、最後的實際位置。
     *
     * @return list<string>
     */
    private static function places(string $file): array
    {
        $file = self::absolute($file);
        $places = [self::lexical($file)];
        [$at, $rest] = self::split($file);
        $links = 0;
        while ($rest !== []) {
            $name = array_shift($rest);
            if ($name === '..') {
                $at = str_contains($at, '/') ? substr($at, 0, (int)strrpos($at, '/')) : $at;
                continue;
            }
            $next = $at . '/' . $name;
            $target = $links < self::MAX_LINKS && @is_link($next) ? @readlink($next) : false;
            if (!is_string($target) || $target === '') {
                $at = $next;
                continue;
            }
            ++$links;
            $places[] = self::lexical($next . '/' . implode('/', $rest));
            $target = self::slashes($target);
            [$root, $steps] = self::split($target);
            $at = self::isAbsolute($target) ? $root : $at;
            $rest = array_merge($steps, $rest);
        }
        $places[] = $at;
        $places[] = self::real(dirname($file)) . '/' . basename($file);

        return array_values(array_unique($places));
    }

    private static function absolute(string $path): string
    {
        $path = self::slashes($path);

        return self::isAbsolute($path) ? $path : self::slashes((string)getcwd()) . '/' . $path;
    }

    private static function isAbsolute(string $path): bool
    {
        return preg_match('#^(?:[a-z]:)?/#i', $path) === 1;
    }

    private static function slashes(string $path): string
    {
        return (string)preg_replace('#^//\?/#', '', str_replace('\\', '/', $path));
    }

    /** @return array{0: string, 1: list<string>} 磁碟（沒有就空字串）與各層名稱；「.」和重複的斜線拿掉。 */
    private static function split(string $path): array
    {
        $disk = preg_match('#^[a-z]:#i', $path) === 1 ? substr($path, 0, 2) : '';

        return [$disk, array_values(array_filter(explode('/', substr($path, strlen($disk))), static fn (string $name): bool => $name !== '' && $name !== '.'))];
    }

    /** 只整理「.」「..」和斜線，不看磁碟上是不是連結。 */
    private static function lexical(string $path): string
    {
        if (trim($path) === '') {
            return '';
        }
        [$disk, $names] = self::split(self::absolute($path));
        $kept = [];
        foreach ($names as $name) {
            if ($name === '..') {
                array_pop($kept);
            } else {
                $kept[] = $name;
            }
        }

        return $disk . '/' . implode('/', $kept);
    }

    private static function real(string $path): string
    {
        $real = trim($path) === '' ? false : @realpath($path);

        return $real === false ? self::lexical($path) : self::lexical($real);
    }

    /** 比對用：Windows 的路徑不分大小寫。 */
    private static function key(string $path): string
    {
        $path = self::slashes($path);
        $path = $path === '/' ? $path : rtrim($path, '/');

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }
}
