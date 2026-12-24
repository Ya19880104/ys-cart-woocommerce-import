<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Security;

defined('ABSPATH') || exit;

final class ProtectedDirectory
{
    private const DEFAULT_EXTENSIONS = ['.zip', '.json', '.jsonl', '.sql'];

    /**
     * Ensure a local storage directory exists and is not web-browsable.
     *
     * @param array<int, string> $blockedExtensions
     */
    public static function ensure(string $dir, array $blockedExtensions = self::DEFAULT_EXTENSIONS): void
    {
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            throw new \RuntimeException('Unable to create protected directory.');
        }

        $bodies = self::guardBodies($blockedExtensions);
        $base = rtrim($dir, DIRECTORY_SEPARATOR . '/') . DIRECTORY_SEPARATOR;

        $index = $base . 'index.php';
        if (!is_file($index)) {
            file_put_contents($index, $bodies['index.php']);
        }

        self::writeGuardFileIfNeeded($base . '.htaccess', $bodies['.htaccess'], ['Require all denied', 'Deny from all']);

        self::writeGuardFileIfNeeded(
            $base . 'web.config',
            $bodies['web.config'],
            array_map(static fn (string $ext): string => 'fileExtension="' . $ext . '"', self::extensions($blockedExtensions))
        );
    }

    /**
     * 本外掛寫出的 guard 檔原文。移除私有根時只刪內容和這裡完全相同的檔，
     * 被主機或管理者改過的 guard 檔一律留著。
     *
     * @param array<int, string> $blockedExtensions
     * @return array{'index.php': string, '.htaccess': string, 'web.config': string}
     */
    public static function guardBodies(array $blockedExtensions = self::DEFAULT_EXTENSIONS): array
    {
        $rules = '';
        foreach (self::extensions($blockedExtensions) as $ext) {
            $rules .= '<add fileExtension="' . htmlspecialchars($ext, ENT_QUOTES, 'UTF-8') . '" allowed="false" />';
        }

        return [
            'index.php' => "<?php\n// Silence is golden.\n",
            '.htaccess' => "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><requestFiltering><fileExtensions>{$rules}</fileExtensions></requestFiltering></security></system.webServer></configuration>\n",
        ];
    }

    /**
     * 這個檔是不是本外掛寫出、而且沒被改過的 guard 檔。
     *
     * @param array<int, string> $blockedExtensions
     */
    public static function isOwnGuardFile(string $path, array $blockedExtensions = self::DEFAULT_EXTENSIONS): bool
    {
        $bodies = self::guardBodies($blockedExtensions);
        $name = basename(str_replace('\\', '/', $path));
        if (!isset($bodies[$name]) || is_link($path) || !is_file($path)) {
            return false;
        }

        return @file_get_contents($path) === $bodies[$name];
    }

    /**
     * @param array<int, string> $blockedExtensions
     * @return array<int, string>
     */
    private static function extensions(array $blockedExtensions): array
    {
        return array_values(array_unique(array_filter(array_map(static function (string $ext): string {
            $ext = strtolower(trim($ext));
            return $ext === '' ? '' : (str_starts_with($ext, '.') ? $ext : '.' . $ext);
        }, $blockedExtensions))));
    }

    /**
     * Existing upgrade directories may already contain weak guard files.
     *
     * @param array<int, string> $requiredMarkers
     */
    private static function writeGuardFileIfNeeded(string $path, string $body, array $requiredMarkers): void
    {
        $current = is_file($path) ? ((string)file_get_contents($path)) : '';
        $valid = $current !== '';

        foreach ($requiredMarkers as $marker) {
            if (strpos($current, $marker) === false) {
                $valid = false;
                break;
            }
        }

        if (!$valid) {
            file_put_contents($path, $body);
        }
    }
}
