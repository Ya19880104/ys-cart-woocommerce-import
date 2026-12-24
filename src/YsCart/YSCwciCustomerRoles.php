<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 會員在舊站的角色（客戶套件的 roles）帶到新站。
 *
 * - 只給同一個來源站的匯入新建的帳號（YSCwciPasswordImport 的記號），新站本來就有的帳號、管理員不動。
 * - 新站要已經有這個角色，而且這個角色給的權限沒有超過新站的一般顧客（customer、subscriber 角色給的權限，加上 read）；
 *   超過的（例如能進後台）不加。
 * - 新站沒有的角色不建，帳號照一般顧客建立，報告列出原角色與舊站會員編號。
 * customer、subscriber 是匯入新建帳號本來就給的，不另外處理。
 */
final class YSCwciCustomerRoles
{
    public const BASE = ['customer', 'subscriber'];

    /**
     * 角色代號：1～50 字的英數（大小寫照原樣，WordPress 照寫的比）、底線、連字號，中間可以有空白，頭尾不能是空白。
     * CustomerExporter::ROLE_PATTERN、YSCwciImportOptions::ROLE_PATTERN 是同一個寫法（各自載入時不必先載這支）。
     */
    public const ROLE_PATTERN = '/^[A-Za-z0-9_-](?:[A-Za-z0-9 _-]{0,48}[A-Za-z0-9_-])?\z/';

    /**
     * 套件裡的角色清單：每個要是角色代號（ROLE_PATTERN），其他不收；沒有這一欄回 null。
     *
     * @return list<string>|null
     */
    public static function fromRecord(array $record): ?array
    {
        if (!is_array($record['roles'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($record['roles'] as $role) {
            if (is_string($role) && preg_match(self::ROLE_PATTERN, $role) === 1 && !in_array($role, $out, true)) {
                $out[] = $role;
            }
        }

        return $out;
    }

    /**
     * @return array{code: string, not_brought: array<string, string>}
     *   code：missing（套件沒有角色，例如舊版匯出包）、base_only（只有一般顧客的角色）、imported（加上了）、
     *   already_imported（之前已經加過）、kept_existing（不是這次來源匯入新建的帳號，或是管理員，不動）、
     *   role_not_brought（有角色沒加，照一般顧客）、write_failed。
     *   not_brought：角色 → not_on_new_site（新站沒有）或 more_capabilities（新站的這個角色權限比一般顧客多）。
     */
    public static function bring(int $userId, array $record, string $fingerprint): array
    {
        $roles = self::fromRecord($record);
        if ($roles === null) {
            return ['code' => 'missing', 'not_brought' => []];
        }
        $extra = array_values(array_diff($roles, self::BASE));
        if ($extra === []) {
            return ['code' => 'base_only', 'not_brought' => []];
        }
        if ($userId <= 0 || !YSCwciPasswordImport::createdBy($userId, $fingerprint) || user_can($userId, 'manage_options')) {
            return ['code' => 'kept_existing', 'not_brought' => []];
        }
        $user = get_user_by('id', $userId);
        if (!is_object($user) || !method_exists($user, 'add_role')) {
            return ['code' => 'write_failed', 'not_brought' => []];
        }
        $allowed = self::customerCapabilities();
        $notBrought = [];
        $added = false;
        $had = false;
        foreach ($extra as $role) {
            if (in_array($role, (array)($user->roles ?? []), true)) {
                $had = true;
                continue;
            }
            $found = get_role($role);
            if (!is_object($found)) {
                $notBrought[$role] = 'not_on_new_site';
                continue;
            }
            $granted = array_keys(array_filter(is_array($found->capabilities ?? null) ? $found->capabilities : [], static fn (mixed $on): bool => (bool)$on));
            if (array_diff($granted, $allowed) !== []) {
                $notBrought[$role] = 'more_capabilities';
                continue;
            }
            $user->add_role($role);
            if (!in_array($role, (array)($user->roles ?? []), true)) {
                return ['code' => 'write_failed', 'not_brought' => $notBrought];
            }
            $added = true;
        }

        return ['code' => $notBrought !== [] ? 'role_not_brought' : ($added ? 'imported' : ($had ? 'already_imported' : 'role_not_brought')),
            'not_brought' => $notBrought];
    }

    /**
     * 新站一般顧客的權限：customer、subscriber 角色給的，加上 read 與 level_0。
     *
     * @return list<string>
     */
    private static function customerCapabilities(): array
    {
        $caps = ['read', 'level_0'];
        foreach (self::BASE as $base) {
            $role = get_role($base);
            foreach (is_object($role) && is_array($role->capabilities ?? null) ? $role->capabilities : [] as $cap => $on) {
                if ($on && is_string($cap)) {
                    $caps[] = $cap;
                }
            }
        }

        return array_values(array_unique($caps));
    }
}
