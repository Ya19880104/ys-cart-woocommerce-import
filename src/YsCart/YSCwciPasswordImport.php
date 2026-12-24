<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 會員密碼：把來源站的雜湊原樣寫進 user_pass，顧客照舊密碼登入。
 *
 * 只寫給「同一個來源站的匯入建立、建立後沒有人改過密碼」的帳號。建立帳號時在使用者 meta 留一個記號
 * （來源站代號、狀態、當時那組隨機密碼的摘要），所以中途失敗再匯一次，或訂單先匯、客戶後匯，都補得上；
 * 新站本來就有的帳號沒有記號，一律保留新站的密碼。
 *
 * 再匯一次選「覆蓋已匯入」時，新站的密碼還是匯入寫進去的那一組，才換成舊站現在的（舊站在兩次匯入之間改了密碼的顧客，
 * 切換後用新的密碼就登得進去）；新站改過、顧客在新站登入後 WordPress 換成新的格式、或帳號在新站能進後台的，保留新站的。
 * 記號另記寫進去那一組的摘要（written）；寫之前先記這次要寫的那一組的摘要（next），寫好了、記號卻沒換就中斷時，
 * 下一次認得出現在那一組是匯入寫的。有這個功能之前的包帶過的帳號（記號沒有 written）不再寫，也不拿新站現在的密碼補記摘要。
 *
 * 來源站的雜湊只出現在 user_pass 這一欄：不寫進記號、報告、對應表或任何紀錄，記號只有 sha256 摘要，回的只有原因碼。
 */
final class YSCwciPasswordImport
{
    /** 匯入建立的帳號（匯出時略過，舊版匯入也有）。 */
    public const IMPORTED_USER = '_ys_wc_imported_user';
    /**
     * 記號：source（來源站代號）、state（pending／imported）、digest（建立時 user_pass 的 sha256，只有 pending 有）、
     * written（匯入寫進去那一組的 sha256，imported 才有；有這個功能之前的包寫的記號沒有）、next（準備寫的那一組的 sha256，寫好後拿掉）。
     */
    public const MARKER = '_ys_wc_import_password';
    /** 能進後台的權限（同核心 YSCustomerRole::user_has_backend_access()）：有其中一個的帳號，再匯入不換密碼。 */
    private const BACKEND_CAPS = ['manage_options', 'manage_ys_ecommerce', 'edit_posts'];

    /** 這次匯入剛建立的帳號：留記號，等客戶資料帶密碼來。 */
    public static function markCreated(int $userId, string $fingerprint): void
    {
        update_user_meta($userId, self::IMPORTED_USER, 1);
        $current = self::current($userId);
        if ($current !== null) {
            update_user_meta($userId, self::MARKER, ['source' => $fingerprint, 'state' => 'pending', 'digest' => hash('sha256', $current)]);
        }
    }

    /** 這個帳號是不是這個來源站的匯入建立的（有記號、來源站代號相同）。 */
    public static function createdBy(int $userId, string $fingerprint): bool
    {
        $marker = get_user_meta($userId, self::MARKER, true);

        return $fingerprint !== '' && is_array($marker) && ($marker['source'] ?? null) === $fingerprint;
    }

    /**
     * $mode 是匯入的模式：'skip'（「忽略已匯入」）只補還沒帶到的，其他（「覆蓋已匯入」）另外換掉新站還是匯入寫的那一組。
     *
     * @return string imported（這次寫入）／already_imported（之前帶過）／password_updated（換成舊站現在的）／
     *                password_kept（新站的已經不是匯入寫的那一組）／password_kept_admin（帳號在新站能進後台）／
     *                missing／kept_existing（新站原本的帳號）／changed_after_import／created_by_older_import／
     *                created_by_other_source／unsupported_format／needs_newer_wordpress／write_failed
     */
    public static function bring(int $userId, mixed $hash, string $fingerprint, string $mode = 'update'): string
    {
        $status = YSCwciMigrationFields::passwordHashStatus($hash, function_exists('wp_password_needs_rehash'), defined('PASSWORD_ARGON2I'));
        if ($status === 'missing') {
            return 'missing';
        }
        $marker = get_user_meta($userId, self::MARKER, true);
        if (!is_array($marker)) {
            return get_user_meta($userId, self::IMPORTED_USER, true) ? 'created_by_older_import' : 'kept_existing';
        }
        if (($marker['source'] ?? null) !== $fingerprint) {
            return 'created_by_other_source';
        }
        $imported = ($marker['state'] ?? '') === 'imported';
        $written = self::digest($marker, 'written');
        // 帶過的：有這個功能之前的記號（沒有寫進去那一組的摘要）一律不再寫；「忽略已匯入」也不換。
        if ($imported && ($written === '' || $mode === 'skip')) {
            return 'already_imported';
        }
        if ($status !== 'ok') {
            return $status;
        }
        $current = self::current($userId);
        if ($current === null) {
            return 'write_failed';
        }
        $now = hash('sha256', $current);
        $next = self::digest($marker, 'next');
        // 上一次寫好了、記號沒換就中斷：現在那一組就是上一次準備寫的。
        $landed = $next !== '' && hash_equals($next, $now);
        if (hash_equals($current, (string)$hash)) {
            if (!$imported || $landed) {
                update_user_meta($userId, self::MARKER, self::done($fingerprint, $now));
            }
            return 'already_imported';
        }
        $replacing = $imported || $landed;
        $ours = $landed || hash_equals($imported ? $written : self::digest($marker, 'digest'), $now);
        if (!$ours) {
            return $replacing ? 'password_kept' : 'changed_after_import';
        }
        if ($landed && $mode === 'skip') {
            update_user_meta($userId, self::MARKER, self::done($fingerprint, $now));
            return 'already_imported';
        }
        if (self::backendUser($userId)) {
            return 'password_kept_admin';
        }
        $incoming = hash('sha256', (string)$hash);
        update_user_meta($userId, self::MARKER, array_replace($marker, ['next' => $incoming]));
        $result = self::write($userId, (string)$hash, $current);
        if ($result === 1) {
            update_user_meta($userId, self::MARKER, self::done($fingerprint, $incoming));
            return $replacing ? 'password_updated' : 'imported';
        }
        if ($result === 0) {
            return $replacing ? 'password_kept' : 'changed_after_import';
        }

        return 'write_failed';
    }

    /** 帶好的記號：寫進去那一組的摘要。 */
    private static function done(string $fingerprint, string $written): array
    {
        return ['source' => $fingerprint, 'state' => 'imported', 'written' => $written];
    }

    /** 記號裡的一個摘要（64 碼小寫十六進位）；沒有或不對回空字串。 */
    private static function digest(array $marker, string $key): string
    {
        $value = $marker[$key] ?? '';

        return is_string($value) && preg_match('/^[0-9a-f]{64}\z/', $value) === 1 ? $value : '';
    }

    /** 帳號在新站能不能進後台（管理員、店務人員、能編輯文章的）。 */
    private static function backendUser(int $userId): bool
    {
        if (!function_exists('user_can')) {
            return false;
        }
        foreach (self::BACKEND_CAPS as $cap) {
            if (user_can($userId, $cap)) {
                return true;
            }
        }

        return false;
    }

    /** 條件式寫入：user_pass 還是剛才讀到的那一組才寫。資料庫出錯時不讓帶著雜湊的 SQL 進錯誤日誌。 */
    private static function write(int $userId, string $hash, string $current): int|false
    {
        global $wpdb;
        $suppressed = $wpdb->suppress_errors(true);
        try {
            $written = $wpdb->update($wpdb->users, ['user_pass' => $hash, 'user_activation_key' => ''], ['ID' => $userId, 'user_pass' => $current]);
        } finally {
            $wpdb->suppress_errors($suppressed);
        }
        if (function_exists('clean_user_cache')) {
            clean_user_cache($userId);
        }

        return $written;
    }

    /** 直接讀資料庫，不走使用者快取。 */
    private static function current(int $userId): ?string
    {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare("SELECT user_pass FROM {$wpdb->users} WHERE ID = %d", $userId));

        return is_string($value) && $value !== '' ? $value : null;
    }
}
