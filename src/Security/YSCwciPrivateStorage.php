<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Security;

defined('ABSPATH') || exit;

/**
 * 0.8.0：搬站檔案（匯出套件、上傳的套件）的私有存放位置。
 *
 * 判斷順序：
 *   1. 常數 YS_CWCI_PRIVATE_DIR：管理者明確指定「上一層」，實際的根固定是 <常數>/ys-cwci-private
 *      （不接手、不 chmod、不在常數那層寫任何檔）。常數等於或是 ABSPATH、wp-content、
 *      uploads、DOCUMENT_ROOT 的上層時一律拒絕（override_unsafe_location）。根若在網站讀得到的範圍內，
 *      必須探測證明擋得住才用；常數有設就以它為準，不可用時停止寫入，不改用其他位置。
 *   2. 網站根目錄外 dirname(ABSPATH)/ys-cwci-private：上一層不能是對外服務的根目錄、不能有別的
 *      WordPress、歸屬記號要相符；不能是 symlink、擁有者要是 PHP 執行帳號；
 *      已存在但沒有記號、裡面有東西的資料夾不接手。
 *   3. uploads 內不可猜的目錄 ys-cart-wc-import-<32 hex>：只有探測結果是 denied（受保護 canary
 *      讀不到，而且同一次探測裡 uploads 根的對照 canary 讀得到、內容相符）才用。
 *   4. 都不成立就是 blocked：不寫磁碟，也不退回 uploads 的公開位置。
 *
 * 探測（會發 HTTP）只在後台的存放狀態端點與排程裡做；一般讀寫路徑只讀 option 裡的探測紀錄。
 * 路徑一律正規化成正斜線、不帶結尾斜線。
 */
final class YSCwciPrivateStorage
{
    public const PLACEMENT_OVERRIDE = 'override';
    public const PLACEMENT_OUTSIDE = 'outside';
    public const PLACEMENT_UPLOADS = 'uploads';
    public const PLACEMENT_BLOCKED = 'blocked';

    public const AREA_PACKAGES = 'packages';
    public const AREA_INCOMING = 'incoming';

    public const OWNER_FILE = '.ys-cwci-owner';
    public const OUTSIDE_DIR = 'ys-cwci-private';
    public const UPLOADS_PREFIX = 'ys-cart-wc-import-';
    public const LEGACY_DIR = 'ys-cart-wc-import';

    public const OPTION_UPLOADS_SLOT = 'ys_cwci_storage_uploads_slot';
    public const OPTION_PROBES = 'ys_cwci_storage_probes';
    /** 網頁請求看過的 DOCUMENT_ROOT，CLI／系統 cron 沒有這個值時照樣套用。 */
    public const OPTION_DOCROOTS = 'ys_cwci_storage_docroots';
    /** 0.7.x 舊目錄清空後寫入，之後舊位置的 zip 一律不收。 */
    public const OPTION_LEGACY_DONE = 'ys_cwci_storage_legacy_done';

    public const TEMP_SUFFIX = '.ys-migrating';
    public const TEMP_TTL = 3600;

    /** 上一層出現這些檔，代表上一層本身就是對外服務的根目錄。 */
    private const PARENT_PUBLIC_MARKERS = ['index.php', 'index.html', 'index.htm', 'wp-load.php', 'wp-blog-header.php'];
    private const GUARD_FILES = ['index.php', '.htaccess', 'web.config'];
    private const GUARD_EXTENSIONS = ['.zip', '.json', '.jsonl', '.sql', '.txt'];
    private const MAX_PROBE_RECORDS = 8;
    private const MAX_DOCROOTS = 4;

    private static ?self $current = null;

    /** @var array<string, mixed> */
    private array $ctx;

    /** @var array<string, string> */
    private array $memo = [];

    /**
     * @param array<string, mixed> $context abspath、uploads_basedir、uploads_baseurl、content_dir、content_url、
     *                                      site_url、home、secret、override、network_subsite、document_root、
     *                                      document_roots（記下來的 DOCUMENT_ROOT 清單）、
     *                                      process_uid（PHP 執行帳號的 uid，取不到時 null 不核）
     */
    public function __construct(array $context)
    {
        $documentRoots = [];
        foreach (array_merge([(string)($context['document_root'] ?? '')], (array)($context['document_roots'] ?? [])) as $docroot) {
            $docroot = self::normalizeDir((string)$docroot);
            if ($docroot !== '' && !in_array($docroot, $documentRoots, true)) {
                $documentRoots[] = $docroot;
            }
        }
        $uid = $context['process_uid'] ?? null;

        $this->ctx = [
            'abspath' => self::normalizeDir((string)($context['abspath'] ?? '')),
            'uploads_basedir' => self::normalizeDir((string)($context['uploads_basedir'] ?? '')),
            'uploads_basedir_raw' => self::norm((string)($context['uploads_basedir'] ?? '')),
            'uploads_baseurl' => rtrim((string)($context['uploads_baseurl'] ?? ''), '/'),
            'content_dir' => self::normalizeDir((string)($context['content_dir'] ?? '')),
            'content_url' => rtrim((string)($context['content_url'] ?? ''), '/'),
            'site_url' => rtrim((string)($context['site_url'] ?? ''), '/'),
            'home' => rtrim((string)($context['home'] ?? ''), '/'),
            'secret' => (string)($context['secret'] ?? ''),
            'override' => trim((string)($context['override'] ?? '')),
            'network_subsite' => !empty($context['network_subsite']),
            'document_roots' => $documentRoots,
            'process_uid' => is_int($uid) ? $uid : null,
        ];
    }

    public static function current(): self
    {
        if (self::$current === null) {
            self::$current = self::fromWordPress();
        }

        return self::$current;
    }

    /** 測試與同一請求內重新判斷用；傳 null 代表下次重新從 WordPress 環境建立。 */
    public static function setCurrent(?self $storage): void
    {
        self::$current = $storage;
    }

    /** 本外掛唯一取得 uploads 位置的地方（測試 S7 釘住）。 */
    public static function fromWordPress(): self
    {
        $upload = wp_upload_dir(null, false);
        $documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? (string)wp_unslash($_SERVER['DOCUMENT_ROOT']) : '';

        return new self([
            'document_roots' => self::rememberDocumentRoot($documentRoot),
            // 沒有 posix 擴充（例如 Windows）就不核擁有者。
            'process_uid' => function_exists('posix_geteuid') ? (int)posix_geteuid() : null,
            'abspath' => ABSPATH,
            'uploads_basedir' => is_array($upload) ? (string)($upload['basedir'] ?? '') : '',
            'uploads_baseurl' => is_array($upload) ? (string)($upload['baseurl'] ?? '') : '',
            'content_dir' => defined('WP_CONTENT_DIR') ? (string)WP_CONTENT_DIR : '',
            'content_url' => function_exists('content_url') ? (string)content_url() : '',
            'site_url' => (string)get_option('siteurl'),
            // 用 option 原值，不經 home_url 的濾鏡（多語系外掛會改寫），歸屬記號才穩定。
            'home' => (string)get_option('home'),
            'secret' => (string)wp_salt('auth'),
            'override' => defined('YS_CWCI_PRIVATE_DIR') ? (string)YS_CWCI_PRIVATE_DIR : '',
            'network_subsite' => function_exists('is_multisite') && is_multisite() && function_exists('is_main_site') && !is_main_site(),
            'document_root' => $documentRoot,
        ]);
    }

    /**
     * 網站對外的資料夾線索，給 YSCwciSitePaths 判斷某個檔案位置從網址讀不讀得到。
     *
     * @return array{content_dir: string, uploads_dir: string, site_url: string, document_roots: list<string>}
     */
    public function siteDirs(): array
    {
        return [
            'content_dir' => $this->ctx['content_dir'],
            'uploads_dir' => $this->ctx['uploads_basedir_raw'],
            'site_url' => $this->ctx['site_url'],
            'document_roots' => $this->ctx['document_roots'],
        ];
    }

    /**
     * DOCUMENT_ROOT 只在網頁請求裡有。看到新的就記進 option（最多 4 筆），
     * CLI 與系統 cron 判斷「位置在不在網站讀得到的範圍」時一併套用。
     *
     * @return array<int, string>
     */
    private static function rememberDocumentRoot(string $documentRoot): array
    {
        $stored = get_option(self::OPTION_DOCROOTS, []);
        $stored = is_array($stored) ? array_values(array_filter(array_map('strval', $stored), 'strlen')) : [];

        $current = self::normalizeDir($documentRoot);
        if ($current !== '' && !in_array($current, $stored, true)) {
            array_unshift($stored, $current);
            $stored = array_slice($stored, 0, self::MAX_DOCROOTS);
            update_option(self::OPTION_DOCROOTS, $stored, false);
        }

        return $stored;
    }

    public static function newRef(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isRef(string $ref): bool
    {
        // 結尾用 \z；「$」會放過 32 hex 加一個結尾換行。
        return preg_match('/^[a-f0-9]{32}\z/', $ref) === 1;
    }

    // ── 放置判斷 ──────────────────────────────────────────────────────────

    public function placement(): string
    {
        if ($this->ctx['override'] !== '') {
            return $this->overrideState() === 'override_ok' ? self::PLACEMENT_OVERRIDE : self::PLACEMENT_BLOCKED;
        }

        if ($this->outsideState() === 'usable') {
            return self::PLACEMENT_OUTSIDE;
        }

        if ('denied' === $this->uploadsState()) {
            return self::PLACEMENT_UPLOADS;
        }

        return self::PLACEMENT_BLOCKED;
    }

    /** 目前可寫入的私有根；blocked 時回空字串。 */
    public function root(): string
    {
        return match ($this->placement()) {
            self::PLACEMENT_OVERRIDE => $this->overrideRoot(),
            self::PLACEMENT_OUTSIDE => $this->outsideCandidate(),
            self::PLACEMENT_UPLOADS => $this->uploadsSlotPath(),
            default => '',
        };
    }

    /**
     * 目前私有根的指紋（HMAC，不含路徑原文）。匯出工作建立套件時記下，
     * 之後每一批核對；blocked 時回空字串。
     */
    public function rootFingerprint(): string
    {
        $root = $this->root();
        if ($root === '') {
            return '';
        }

        return hash_hmac('sha256', $this->placement() . '|' . $root, $this->ctx['secret']);
    }

    /** 目前的位置是不是靠探測結果才成立（uploads 內，或常數指到網站讀得到的範圍）。 */
    public function reliesOnProbe(): bool
    {
        $placement = $this->placement();
        if ($placement === self::PLACEMENT_UPLOADS) {
            return true;
        }

        return $placement === self::PLACEMENT_OVERRIDE && $this->isWebReachable($this->overrideRoot());
    }

    /**
     * 只回代碼，不回任何路徑（後台顯示白話說明用）。
     *
     * @return array{placement: string, outside: string, uploads: string, override: string}
     */
    public function diagnosis(): array
    {
        return [
            'placement' => $this->placement(),
            'outside' => $this->outsideState(),
            'uploads' => $this->uploadsState(),
            'override' => $this->overrideState(),
        ];
    }

    public function ownerSignature(): string
    {
        return hash_hmac('sha256', $this->ctx['abspath'] . '|' . $this->ctx['home'], $this->ctx['secret']);
    }

    /** 建立並回傳區域目錄；blocked 或建立失敗時回空字串，呼叫端必須停止寫入。 */
    public function ensureArea(string $area): string
    {
        if (!in_array($area, [self::AREA_PACKAGES, self::AREA_INCOMING], true)) {
            return '';
        }

        $root = $this->root();
        if ($root === '' || !$this->ensureRoot($root)) {
            return '';
        }

        $dir = $root . '/' . $area;
        if (!$this->makeDir($dir)) {
            return '';
        }
        ProtectedDirectory::ensure($dir, self::GUARD_EXTENSIONS);

        return $dir;
    }

    public function blockedMessage(): string
    {
        return __('目前找不到安全的位置存放搬站檔案，已停止寫入。請切到「手動模式」查看「檔案存放位置」的原因並按「重新檢查」，或在 wp-config.php 設定 YS_CWCI_PRIVATE_DIR 指到網站根目錄外、已存在的資料夾（外掛會在裡面建 ys-cwci-private 子資料夾）。', 'ys-cart-woocommerce-import');
    }

    // ── 已存在檔案的對照 ──────────────────────────────────────────────────

    /**
     * 歸屬記號相符、而且目錄存在的私有根（常數位置、根目錄外、uploads 內各一個候選）。
     *
     * @return array<int, string>
     */
    public function managedRoots(): array
    {
        $roots = [];
        foreach ([$this->overrideRoot(), $this->outsideCandidate(), $this->uploadsSlotPath()] as $path) {
            if ($path !== '' && !@is_link($path) && @is_dir($path) && $this->markerState($path) === 'match') {
                $roots[] = $path;
            }
        }

        return array_values(array_unique($roots));
    }

    /** 私有根區域目錄底下第一層的 <32 hex>.zip 才算本外掛管理的套件。 */
    public function isManagedPackagePath(string $path): bool
    {
        $real = $path !== '' ? realpath($path) : false;
        if ($real === false || !is_file($real)) {
            return false;
        }

        $real = self::norm($real);
        if (preg_match('/^[a-f0-9]{32}\.zip\z/', basename($real)) !== 1) {
            return false;
        }

        $dir = dirname($real);
        foreach ($this->managedRoots() as $root) {
            foreach ([self::AREA_PACKAGES, self::AREA_INCOMING] as $area) {
                if ($dir === $root . '/' . $area) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 0.7.x 舊目錄內的 zip（升級搬移期間唯讀相容；只認 zip）。 */
    public function isLegacyPackagePath(string $path): bool
    {
        // 舊目錄清空之後就不再相容，之後放回舊位置的 zip 一律不收。
        if (get_option(self::OPTION_LEGACY_DONE, false) !== false) {
            return false;
        }

        $legacy = $this->legacyDir();
        $real = $path !== '' ? realpath($path) : false;
        if ($legacy === '' || $real === false || !is_file($real)) {
            return false;
        }

        $real = self::norm($real);
        if (!str_starts_with($real, $legacy . '/')) {
            return false;
        }

        return preg_match('#^(?:uploads/)?[^/]+\.zip\z#i', substr($real, strlen($legacy) + 1)) === 1;
    }

    /** 給 REST 讀取用：回傳 realpath（OS 原樣），不在私有根或舊目錄的 zip 一律 null。 */
    public function readablePackagePath(string $rawPath): ?string
    {
        $rawPath = trim($rawPath);
        if ($rawPath === '' || str_contains($rawPath, "\0")) {
            return null;
        }

        $real = realpath($rawPath);
        if ($real === false || !is_file($real)) {
            return null;
        }

        if ($this->isManagedPackagePath($real) || $this->isLegacyPackagePath($real)) {
            return $real;
        }

        return null;
    }

    public function pathForRef(string $ref): string
    {
        if (!self::isRef($ref)) {
            return '';
        }

        foreach ($this->managedRoots() as $root) {
            foreach ([self::AREA_INCOMING, self::AREA_PACKAGES] as $area) {
                $candidate = $root . '/' . $area . '/' . $ref . '.zip';
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        return '';
    }

    public function refForPath(string $path): string
    {
        if (!$this->isManagedPackagePath($path)) {
            return '';
        }

        return basename(self::norm((string)realpath($path)), '.zip');
    }

    /**
     * 匯出工作的工作目錄與 zip 在每個私有根裡的位置（不論存不存在）。
     *
     * @return array<int, string>
     */
    public function exportArtifactPaths(string $packageId): array
    {
        if (!self::isRef($packageId)) {
            return [];
        }

        $paths = [];
        foreach ($this->managedRoots() as $root) {
            $paths[] = $root . '/' . self::AREA_PACKAGES . '/' . $packageId;
            $paths[] = $root . '/' . self::AREA_PACKAGES . '/' . $packageId . '.zip';
        }

        return $paths;
    }

    public function removePackageArtifacts(string $packageId): void
    {
        foreach ($this->exportArtifactPaths($packageId) as $path) {
            if (is_dir($path)) {
                self::removeTree($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
    }

    // ── 清除 ──────────────────────────────────────────────────────────────

    /**
     * 刪掉超過保存時間的套件、工作目錄與搬移暫存檔；keep 清單裡的路徑不動。
     *
     * @param array<int, string> $keep 進行中的工作還在用的路徑
     * @return int 刪掉的項目數（一個工作目錄算一項）
     */
    public function purgeExpired(int $ttl, array $keep = []): int
    {
        $now = time();
        $ttl = max(0, $ttl);
        $cutoff = $now - $ttl;
        $tempCutoff = $now - min(self::TEMP_TTL, $ttl);
        $keepSet = [];
        foreach ($keep as $path) {
            $path = (string)$path;
            if ($path === '') {
                continue;
            }
            $real = realpath($path);
            $keepSet[self::norm($real !== false ? $real : $path)] = true;
        }

        $deleted = 0;
        foreach ($this->managedRoots() as $root) {
            foreach ([self::AREA_PACKAGES, self::AREA_INCOMING] as $area) {
                $dir = $root . '/' . $area;
                if (!is_dir($dir)) {
                    continue;
                }
                foreach (self::entries($dir) as $name) {
                    if (in_array($name, self::GUARD_FILES, true)) {
                        continue;
                    }
                    $path = $dir . '/' . $name;
                    if (isset($keepSet[$path])) {
                        continue;
                    }
                    if (is_dir($path)) {
                        if (self::isRef($name) && self::newestMtime($path) <= $cutoff) {
                            self::removeTree($path);
                            ++$deleted;
                        }
                        continue;
                    }
                    if (!is_file($path)) {
                        continue;
                    }
                    $mtime = (int)filemtime($path);
                    if (str_ends_with($name, self::TEMP_SUFFIX)) {
                        if ($mtime <= $tempCutoff && @unlink($path)) {
                            ++$deleted;
                        }
                        continue;
                    }
                    if (preg_match('/^[a-f0-9]{32}\.zip\z/', $name) === 1 && $mtime <= $cutoff && @unlink($path)) {
                        ++$deleted;
                    }
                }
            }
        }

        return $deleted;
    }

    /**
     * 停用、解除安裝用：先核歸屬記號，只刪本外掛建的東西。
     *
     * 根目錄這層的 guard 檔只刪「內容和外掛寫出版本完全相同」的；被改過的 guard 檔、
     * 別人放的檔都留著。還有別的東西時記號也留著、根不刪，回 false。
     */
    public function removeRoot(string $root): bool
    {
        if ($root === '' || @is_link($root) || !is_dir($root) || $this->markerState($root) !== 'match') {
            return false;
        }

        foreach ([self::AREA_PACKAGES, self::AREA_INCOMING] as $area) {
            $dir = $root . '/' . $area;
            if (@is_link($dir)) {
                @unlink($dir);
            } elseif (is_dir($dir)) {
                self::removeTree($dir);
            }
        }
        foreach (self::GUARD_FILES as $name) {
            if (ProtectedDirectory::isOwnGuardFile($root . '/' . $name, self::GUARD_EXTENSIONS)) {
                @unlink($root . '/' . $name);
            }
        }
        $this->memo = [];

        if (self::entries($root) !== [self::OWNER_FILE]) {
            return false;
        }

        @unlink($root . '/' . self::OWNER_FILE);
        $this->forgetProbe($root);

        return @rmdir($root) || !is_dir($root);
    }

    // ── 舊目錄（0.7.x：uploads/ys-cart-wc-import） ─────────────────────────

    public function legacyDir(): string
    {
        return $this->ctx['uploads_basedir'] !== '' ? $this->ctx['uploads_basedir'] . '/' . self::LEGACY_DIR : '';
    }

    /** 舊工作資料表可能存的另一種寫法（未經 realpath 的 uploads 位置）。 */
    public function legacyDirRaw(): string
    {
        return $this->ctx['uploads_basedir_raw'] !== '' ? $this->ctx['uploads_basedir_raw'] . '/' . self::LEGACY_DIR : '';
    }

    // ── 探測 ──────────────────────────────────────────────────────────────

    /**
     * 探測目前要靠探測才能用的位置（常數指到網站讀得到的範圍，或 uploads 內的目錄）。
     *
     * 回傳 denied／open／unknown；不需要探測時回 not_needed，沒有位置可探測時回 unavailable。
     * 只准在後台的存放狀態端點與排程裡呼叫（測試 S8b 釘住）。
     */
    public function probe(): string
    {
        $target = $this->probeTarget();
        if ($target === '') {
            return $this->probeNeeded() ? 'unavailable' : 'not_needed';
        }

        $uploads = $this->ctx['uploads_basedir'];
        if ($uploads === '' || !is_dir($uploads) || !$this->ensureRoot($target)) {
            return 'unavailable';
        }

        $token = bin2hex(random_bytes(16));
        $canary = $target . '/ys-cwci-canary-' . bin2hex(random_bytes(8)) . '.txt';
        $control = $uploads . '/ys-cwci-probe-control-' . bin2hex(random_bytes(8)) . '.txt';
        $state = 'unknown';

        try {
            $wroteCanary = @file_put_contents($canary, $token) !== false;
            $wroteControl = @file_put_contents($control, $token) !== false;
            // canary 用一般檔案權限，代表「檔案本身可讀時，位置還擋不擋得住」。
            @chmod($canary, 0644);
            @chmod($control, 0644);
            $canaryUrl = $this->urlFor($canary);
            $controlUrl = $this->urlFor($control);
            // 對照組要和受保護位置在同一個主機才有意義（uploads 被改到 CDN 時不是），
            // 不同主機就維持 unknown、不發請求。
            $canaryHost = self::urlHost($canaryUrl);
            $sameHost = $canaryHost !== '' && $canaryHost === self::urlHost($controlUrl);

            if ($wroteCanary && $wroteControl && $sameHost) {
                $protected = $this->fetch($canaryUrl);
                $reference = $this->fetch($controlUrl);
                $controlOk = $reference['code'] >= 200 && $reference['code'] < 300 && str_contains($reference['body'], $token);

                if ($protected['code'] >= 200 && $protected['code'] < 300 && str_contains($protected['body'], $token)) {
                    $state = 'open';
                } elseif (in_array($protected['code'], [401, 403, 404], true)) {
                    // 正向對照組：對照讀不到時，受保護位置的 404/403 不能當成擋得住。
                    $state = $controlOk ? 'denied' : 'unknown';
                }
            }
        } finally {
            if (is_file($canary)) {
                @unlink($canary);
            }
            if (is_file($control)) {
                @unlink($control);
            }
        }

        $this->recordProbe($target, $state);
        if ($state === 'open') {
            // 位置被證明讀得到：裡面已有的套件立刻刪掉，不讓它繼續公開。
            foreach ([self::AREA_PACKAGES, self::AREA_INCOMING] as $area) {
                if (is_dir($target . '/' . $area)) {
                    self::removeTree($target . '/' . $area);
                }
            }
        }
        $this->memo = [];

        return $state;
    }

    /** 目前的位置要靠探測，而且還沒有探測紀錄。 */
    public function needsProbe(): bool
    {
        if (!$this->probeNeeded()) {
            return false;
        }

        $path = $this->probeTargetWithoutSideEffects();

        return $path === '' || $this->probeRecord($path) === null;
    }

    /** 排程用：要靠探測的位置，紀錄超過 maxAge 秒就重測。 */
    public function probeDue(int $maxAge): bool
    {
        if (!$this->probeNeeded()) {
            return false;
        }

        $path = $this->probeTargetWithoutSideEffects();
        $record = $path !== '' ? $this->probeRecord($path) : null;

        return $record === null || (time() - (int)($record['at'] ?? 0)) >= $maxAge;
    }

    // ── 內部：各候選位置的狀態 ────────────────────────────────────────────

    private function outsideCandidate(): string
    {
        if ($this->ctx['abspath'] === '') {
            return '';
        }

        return self::norm(dirname($this->ctx['abspath'])) . '/' . self::OUTSIDE_DIR;
    }

    /** 常數 YS_CWCI_PRIVATE_DIR 指的資料夾（只當上一層，外掛不在這層寫任何檔）。 */
    private function overrideBase(): string
    {
        $raw = $this->ctx['override'];
        if ($raw === '') {
            return '';
        }

        return self::normalizeDir($raw);
    }

    /** 常數位置實際的私有根：<常數>/ys-cwci-private。 */
    private function overrideRoot(): string
    {
        $base = $this->overrideBase();

        return $base === '' ? '' : $base . '/' . self::OUTSIDE_DIR;
    }

    /** 常數等於或是 ABSPATH、wp-content、uploads、DOCUMENT_ROOT（或它們的上層）時不安全。 */
    private function isUnsafeOverrideBase(string $base): bool
    {
        $sensitive = array_merge(
            [$this->ctx['abspath'], $this->ctx['content_dir'], $this->ctx['uploads_basedir']],
            $this->ctx['document_roots']
        );
        foreach ($sensitive as $dir) {
            if ($dir !== '' && self::isWithin($dir, $base)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 根目錄外與常數位置的候選根共用的檢查。沒問題回空字串，否則回
     * <kind>_symlink／<kind>_owner_uid／<kind>_owner_mismatch／<kind>_not_dedicated。
     */
    private function candidateRootIssue(string $root, string $kind): string
    {
        if (@is_link($root)) {
            return $kind . '_symlink';
        }
        if (!@is_dir($root)) {
            return @file_exists($root) ? $kind . '_not_dedicated' : '';
        }

        $uid = $this->ctx['process_uid'];
        if ($uid !== null) {
            $owner = @fileowner($root);
            if ($owner !== false && (int)$owner !== $uid) {
                return $kind . '_owner_uid';
            }
        }

        $marker = $this->markerState($root);
        if ($marker === 'mismatch') {
            return $kind . '_owner_mismatch';
        }
        if ($marker === 'absent' && self::entries($root) !== []) {
            return $kind . '_not_dedicated';
        }

        return '';
    }

    private function uploadsSlotPath(): string
    {
        $slot = (string)get_option(self::OPTION_UPLOADS_SLOT, '');
        if (!self::isRef($slot) || $this->ctx['uploads_basedir'] === '') {
            return '';
        }

        return $this->ctx['uploads_basedir'] . '/' . self::UPLOADS_PREFIX . $slot;
    }

    private function outsideState(): string
    {
        if (isset($this->memo['outside'])) {
            return $this->memo['outside'];
        }

        return $this->memo['outside'] = $this->computeOutsideState();
    }

    private function computeOutsideState(): string
    {
        if ($this->ctx['network_subsite']) {
            return 'network_subsite';
        }

        $candidate = $this->outsideCandidate();
        if ($candidate === '') {
            return 'outside_unavailable';
        }

        $sitePath = (string)parse_url($this->ctx['site_url'], PHP_URL_PATH);
        if (trim($sitePath, '/') !== '') {
            return 'subdirectory_install';
        }

        if ($this->isWebReachable($candidate)) {
            return 'outside_inside_webroot';
        }

        // 上一層可能被 open_basedir 擋住：檢查一律不出警告；讀不到就會落到「不可寫」而不使用。
        $parent = dirname($candidate);
        foreach (self::PARENT_PUBLIC_MARKERS as $marker) {
            if (@file_exists($parent . '/' . $marker)) {
                return 'outside_parent_public';
            }
        }

        if ($this->hasOtherWordPress($parent)) {
            return 'outside_other_wordpress';
        }

        $issue = $this->candidateRootIssue($candidate, 'outside');
        if ($issue !== '') {
            return $issue;
        }

        if (@is_dir($candidate) ? !@is_writable($candidate) : !@is_writable($parent)) {
            return 'outside_not_writable';
        }

        return 'usable';
    }

    private function overrideState(): string
    {
        if (isset($this->memo['override'])) {
            return $this->memo['override'];
        }

        return $this->memo['override'] = $this->computeOverrideState();
    }

    private function computeOverrideState(): string
    {
        $base = $this->overrideBase();
        if ($base === '') {
            return 'not_set';
        }

        if ($this->isUnsafeOverrideBase($base)) {
            return 'override_unsafe_location';
        }

        // 常數那層要管理者自己建好；外掛不替它建上一層。
        if (!@is_dir($base)) {
            return 'override_missing';
        }

        $root = $this->overrideRoot();
        $issue = $this->candidateRootIssue($root, 'override');
        if ($issue !== '') {
            return $issue;
        }

        if (@is_dir($root) ? !@is_writable($root) : !@is_writable($base)) {
            return 'override_not_writable';
        }

        if (!$this->isWebReachable($root)) {
            return 'override_ok';
        }

        $record = $this->probeRecord($root);

        return match ((string)($record['state'] ?? '')) {
            'denied' => 'override_ok',
            'open' => 'override_public',
            'unknown' => 'override_unknown',
            default => 'override_unproven',
        };
    }

    private function uploadsState(): string
    {
        if (isset($this->memo['uploads'])) {
            return $this->memo['uploads'];
        }

        return $this->memo['uploads'] = $this->computeUploadsState();
    }

    private function computeUploadsState(): string
    {
        $path = $this->uploadsSlotPath();
        if ($path === '') {
            return 'unproven';
        }

        if ($this->markerState($path) === 'mismatch') {
            return 'owner_mismatch';
        }

        $record = $this->probeRecord($path);
        $state = (string)($record['state'] ?? '');

        return in_array($state, ['denied', 'open', 'unknown'], true) ? $state : 'unproven';
    }

    /** 目前的判斷是否要靠探測（常數指到網站讀得到的範圍，或根目錄外不可用）。 */
    private function probeNeeded(): bool
    {
        if ($this->ctx['override'] !== '') {
            // 只有「位置本身沒問題、只差探測證明」的狀態才探測；不安全、不存在、不是專用資料夾等一律不探測。
            $state = $this->overrideState();
            if (!in_array($state, ['override_ok', 'override_unproven', 'override_public', 'override_unknown'], true)) {
                return false;
            }

            return $this->isWebReachable($this->overrideRoot());
        }

        return $this->outsideState() !== 'usable';
    }

    private function probeTargetWithoutSideEffects(): string
    {
        if ($this->ctx['override'] !== '') {
            return $this->probeNeeded() ? $this->overrideRoot() : '';
        }

        if (!$this->probeNeeded()) {
            return '';
        }

        $path = $this->uploadsSlotPath();

        return ($path !== '' && $this->markerState($path) !== 'mismatch') ? $path : '';
    }

    /** 探測目標；uploads 內還沒有目錄（或記號不符）時，換一個新的不可猜名稱。 */
    private function probeTarget(): string
    {
        if (!$this->probeNeeded()) {
            return '';
        }

        if ($this->ctx['override'] !== '') {
            return $this->overrideRoot();
        }

        $uploads = $this->ctx['uploads_basedir'];
        if ($uploads === '' || !is_dir($uploads) || !is_writable($uploads)) {
            return '';
        }

        $path = $this->uploadsSlotPath();
        if ($path === '' || $this->markerState($path) === 'mismatch') {
            update_option(self::OPTION_UPLOADS_SLOT, self::newRef(), false);
            $this->memo = [];
            $path = $this->uploadsSlotPath();
        }

        return $path;
    }

    private function isWebReachable(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if (self::isWithin($path, $this->ctx['abspath']) || $this->urlFor($path) !== '') {
            return true;
        }
        foreach ($this->ctx['document_roots'] as $docroot) {
            if (self::isWithin($path, $docroot)) {
                return true;
            }
        }

        return false;
    }

    /** 由檔案位置推網址；推不出來（不在 uploads、wp-content、ABSPATH 底下）回空字串。 */
    private function urlFor(string $path): string
    {
        $path = self::norm($path);
        $bases = [
            [$this->ctx['uploads_basedir'], $this->ctx['uploads_baseurl']],
            [$this->ctx['content_dir'], $this->ctx['content_url']],
            [$this->ctx['abspath'], $this->ctx['site_url']],
        ];

        foreach ($bases as [$dir, $url]) {
            if ($dir === '' || $url === '' || !self::isWithin($path, $dir)) {
                continue;
            }
            $relative = ltrim(substr($path, strlen($dir)), '/');
            $segments = $relative === '' ? [] : array_map('rawurlencode', explode('/', $relative));

            return $url . ($segments === [] ? '' : '/' . implode('/', $segments));
        }

        return '';
    }

    private function hasOtherWordPress(string $parent): bool
    {
        $found = @glob($parent . '/' . '*' . '/wp-load.php') ?: [];
        foreach ($found as $file) {
            $dir = realpath(dirname($file));
            $dir = self::norm($dir !== false ? $dir : dirname($file));
            if ($dir !== $this->ctx['abspath']) {
                return true;
            }
        }

        return false;
    }

    /** absent／match／mismatch */
    private function markerState(string $dir): string
    {
        $file = $dir . '/' . self::OWNER_FILE;
        if (!@is_file($file)) {
            return 'absent';
        }

        $stored = trim((string)@file_get_contents($file));

        return hash_equals($this->ownerSignature(), $stored) ? 'match' : 'mismatch';
    }

    private function ensureRoot(string $root): bool
    {
        if (!$this->makeDir($root) || @is_link($root)) {
            return false;
        }

        $state = $this->markerState($root);
        if ($state === 'mismatch') {
            return false;
        }

        if ($state === 'absent') {
            // 已存在、沒有記號、裡面有東西的資料夾不接手。
            if (self::entries($root) !== [] || !$this->claimMarker($root)) {
                return false;
            }
            $this->memo = [];
        }

        ProtectedDirectory::ensure($root, self::GUARD_EXTENSIONS);

        return true;
    }

    /**
     * 用 fopen 'x'（檔案已存在就失敗）寫歸屬記號，兩站同時搶同一個位置時只有一個寫得進去；
     * 搶輸的一方讀回比對，是本站的簽章才算成功。
     */
    private function claimMarker(string $root): bool
    {
        $marker = $root . '/' . self::OWNER_FILE;
        $signature = $this->ownerSignature();

        $handle = @fopen($marker, 'x');
        if ($handle === false) {
            $stored = trim((string)@file_get_contents($marker));

            return $stored !== '' && hash_equals($signature, $stored);
        }

        $written = fwrite($handle, $signature);
        fclose($handle);
        if ($written !== strlen($signature)) {
            @unlink($marker);
            return false;
        }
        @chmod($marker, 0600);

        return true;
    }

    /**
     * 不遞迴建立；只對自己剛建立的目錄 chmod，既有目錄（例如常數指的那層）的權限一律不動。
     */
    private function makeDir(string $dir): bool
    {
        if (@is_dir($dir)) {
            return true;
        }
        if (!@mkdir($dir, 0700)) {
            return @is_dir($dir);
        }
        @chmod($dir, 0700);

        return true;
    }

    /** @return array{code: int, body: string} */
    private function fetch(string $url): array
    {
        $response = wp_remote_get($url, [
            'timeout' => 10,
            'redirection' => 0,
            'sslverify' => (bool)apply_filters('https_local_ssl_verify', false),
            'headers' => ['Cache-Control' => 'no-cache'],
        ]);

        if (is_wp_error($response)) {
            return ['code' => 0, 'body' => ''];
        }

        return [
            'code' => (int)wp_remote_retrieve_response_code($response),
            'body' => (string)wp_remote_retrieve_body($response),
        ];
    }

    /** @return array{state?: string, at?: int}|null */
    private function probeRecord(string $path): ?array
    {
        $all = get_option(self::OPTION_PROBES, []);
        $key = sha1($path);

        return (is_array($all) && isset($all[$key]) && is_array($all[$key])) ? $all[$key] : null;
    }

    private function recordProbe(string $path, string $state): void
    {
        $all = get_option(self::OPTION_PROBES, []);
        $all = is_array($all) ? $all : [];
        $all[sha1($path)] = ['state' => $state, 'at' => time()];
        uasort($all, static fn ($a, $b): int => (int)($b['at'] ?? 0) <=> (int)($a['at'] ?? 0));
        update_option(self::OPTION_PROBES, array_slice($all, 0, self::MAX_PROBE_RECORDS, true), false);
    }

    private function forgetProbe(string $path): void
    {
        $all = get_option(self::OPTION_PROBES, []);
        if (is_array($all) && isset($all[sha1($path)])) {
            unset($all[sha1($path)]);
            update_option(self::OPTION_PROBES, $all, false);
        }
    }

    // ── 小工具 ────────────────────────────────────────────────────────────

    /** 網址的主機名稱（小寫）；解析不出主機時回空字串。 */
    private static function urlHost(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    public static function norm(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $trimmed = rtrim($path, '/');

        return ($trimmed === '' && $path !== '') ? '/' : $trimmed;
    }

    private static function normalizeDir(string $path): string
    {
        if (trim($path) === '') {
            return '';
        }

        $real = @realpath($path);

        return self::norm($real !== false ? $real : $path);
    }

    private static function isWithin(string $path, string $base): bool
    {
        if ($base === '' || $path === '') {
            return false;
        }

        return $path === $base || str_starts_with($path, rtrim($base, '/') . '/');
    }

    /** @return array<int, string> */
    public static function entries(string $dir): array
    {
        $names = @scandir($dir);
        if (!is_array($names)) {
            return [];
        }

        return array_values(array_filter($names, static fn (string $name): bool => $name !== '.' && $name !== '..'));
    }

    public static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (self::entries($dir) as $name) {
            self::removeTree($dir . '/' . $name);
        }
        @rmdir($dir);
    }

    private static function newestMtime(string $dir): int
    {
        $newest = (int)@filemtime($dir);
        $hasFile = false;
        foreach (self::entries($dir) as $name) {
            $path = $dir . '/' . $name;
            $mtime = is_dir($path) ? self::newestMtime($path) : (int)@filemtime($path);
            if (!$hasFile || $mtime > $newest) {
                $newest = $mtime;
                $hasFile = true;
            }
        }

        return $newest;
    }
}
