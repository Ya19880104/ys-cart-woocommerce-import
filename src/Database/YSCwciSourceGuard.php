<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

/**
 * 來源指紋防呆：目標站已經有別的來源站的匯入紀錄時，新的匯入工作預設不跑。
 *
 * 來源指紋是來源站網址（home_url）的雜湊，匯出時寫進套件。同一個來源站再匯一次（正式同步）指紋相同，
 * 對照表會把每一筆對回第一次建的資料、改成更新；指紋不同（例如舊站網址改了才匯出），對照表一筆都對不到，
 * 商品、訂單、訂閱就會在新站各建一份。所以只要站上有別的指紋的匯入紀錄就停下並寫明原因。
 * 確定要當成另一個來源站匯入時，建立工作帶 allow_other_source：匯入頁跳出視窗問過店家才帶；兩個來源怎麼分開見 YSCwciOtherSource。
 * 店家答應過的來源，之後再匯由 withAgreed() 補上這個選項，不會每次都問。
 *
 * 匯入紀錄＝對照表的列，加上寫入過資料的匯入工作（商品交給核心記來源時，對照表裡沒有列）。
 */
final class YSCwciSourceGuard
{
    public const ALLOW_OPTION = 'allow_other_source';
    public const CONFLICT = 'source_fingerprint_conflict';
    public const MISSING = 'source_fingerprint_missing';
    public const UNREADABLE = 'source_records_unreadable';

    private const SHOWN = 5;
    /** 只檢查的工作（選項 dry_run）：沒有寫入，不算匯入紀錄；那時的回答只給那一次檢查，正式匯入照樣問。 */
    private const CHECK_ONLY = '%"dry_run":true%';

    /**
     * 可以匯入回 null；要停下回原因碼與整句說明（不含完整指紋、不含資料庫原文）。
     *
     * @param array<string, mixed> $options 已經過 YSCwciImportOptions::sanitize() 的工作選項
     * @return array{code: string, message: string}|null
     */
    public static function refusal(string $fingerprint, array $options): ?array
    {
        if ($fingerprint === '') {
            return self::refuse(self::MISSING, '這個匯入工作沒有來源指紋，對照表沒辦法分辨資料來自哪個站，照預設不匯入。'
                . '請用匯出產生的套件重新建立匯入工作（套件的 manifest 裡有 source.site_url_hash）。');
        }
        if (($options[self::ALLOW_OPTION] ?? false) === true) {
            return null;
        }

        global $wpdb;
        $maps = TableMaker::mapsTable();
        $jobs = TableMaker::jobsTable();
        $mapRows = $wpdb->get_results($wpdb->prepare(
            "SELECT source_fingerprint AS fp, COUNT(*) AS n FROM {$maps} WHERE source_fingerprint <> %s AND source_fingerprint <> '' GROUP BY source_fingerprint ORDER BY n DESC LIMIT " . self::SHOWN,
            $fingerprint
        ));
        $jobRows = $wpdb->get_results($wpdb->prepare(
            "SELECT source_fingerprint AS fp, COUNT(*) AS n FROM {$jobs} WHERE type = 'import' AND success_count > 0 AND source_fingerprint <> %s AND source_fingerprint <> '' AND COALESCE(options_json, '') NOT LIKE %s GROUP BY source_fingerprint ORDER BY n DESC LIMIT " . self::SHOWN,
            $fingerprint,
            self::CHECK_ONLY
        ));
        if ((string)($wpdb->last_error ?? '') !== '') {
            return self::refuse(self::UNREADABLE, '讀不到這個站的匯入紀錄（對照表或工作表），沒辦法確認是不是同一個來源站，照預設不匯入。'
                . '請確認外掛的資料表都在（停用再啟用外掛會補建），再重新建立匯入工作。');
        }

        $others = [];
        foreach ([['maps', $mapRows], ['jobs', $jobRows]] as [$kind, $rows]) {
            foreach (is_array($rows) ? $rows : [] as $row) {
                $fp = (string)($row->fp ?? '');
                $others[$fp] ??= ['maps' => 0, 'jobs' => 0];
                $others[$fp][$kind] += (int)($row->n ?? 0);
            }
        }
        if ($others === []) {
            return null;
        }

        $listed = [];
        foreach (array_slice($others, 0, self::SHOWN, true) as $fp => $count) {
            $listed[] = self::short((string)$fp) . '…（對照 ' . $count['maps'] . ' 筆、匯入工作 ' . $count['jobs'] . ' 個）';
        }

        return self::refuse(self::CONFLICT, '這個站已經有別的來源站的匯入紀錄：來源指紋 ' . implode('、', $listed)
            . '；這個套件的來源指紋是 ' . self::short($fingerprint) . '…，兩者不同。照這樣匯入，這個套件的商品、訂單、訂閱會在這個站另外建一份，'
            . '同一個舊站的話就重複了（兩筆訂閱都放行，顧客每期會被扣兩次），所以先停下。'
            . '同一個舊站再同步一次，要在舊站網址還沒改、網域還沒切走之前重新匯出；'
            . '確定這是另一個來源站、要另外匯入，在匯入頁重新開始匯入，會先問過你再繼續（用 REST 建立匯入工作時帶 ' . self::ALLOW_OPTION . '）。');
    }

    /**
     * 店家答應過就不再問：這個來源之前建過帶 allow_other_source 的匯入工作（取消的、只檢查的不算），替這次的選項補上。
     * 回頭匯先來的那個來源時也一樣：它自己有匯入紀錄、站上其他來源又全都是答應過的，就補上。
     * 沒有答應過、站上沒有別的來源、或讀不到紀錄的，選項原樣交回，由 refusal() 判斷。
     *
     * @param array<string, mixed> $options 已經過 YSCwciImportOptions::sanitize() 的工作選項
     * @return array<string, mixed>
     */
    public static function withAgreed(string $fingerprint, array $options): array
    {
        if ($fingerprint === '' || ($options[self::ALLOW_OPTION] ?? false) === true) {
            return $options;
        }
        global $wpdb;
        $maps = TableMaker::mapsTable();
        $jobs = TableMaker::jobsTable();
        $agreed = self::fingerprints($wpdb->prepare(
            "SELECT DISTINCT source_fingerprint AS fp FROM {$jobs} WHERE type = 'import' AND status <> 'cancelled' AND source_fingerprint <> '' AND options_json LIKE %s AND COALESCE(options_json, '') NOT LIKE %s",
            '%"' . self::ALLOW_OPTION . '":true%',
            self::CHECK_ONLY
        ));
        if ($agreed === null || $agreed === []) {
            return $options;
        }
        if (!isset($agreed[$fingerprint])) {
            $mapped = self::fingerprints("SELECT DISTINCT source_fingerprint AS fp FROM {$maps} WHERE source_fingerprint <> ''");
            $wrote = self::fingerprints("SELECT DISTINCT source_fingerprint AS fp FROM {$jobs} WHERE success_count > 0 AND type = 'import' AND source_fingerprint <> '' AND COALESCE(options_json, '') NOT LIKE '" . self::CHECK_ONLY . "'");
            if ($mapped === null || $wrote === null) {
                return $options;
            }
            $others = $mapped + $wrote;
            $own = isset($others[$fingerprint]);
            unset($others[$fingerprint]);
            if (!$own || $others === [] || array_diff_key($others, $agreed) !== []) {
                return $options;
            }
        }
        $options[self::ALLOW_OPTION] = true;

        return $options;
    }

    /** @return array<int|string, true>|null 查到的來源指紋（當鍵）；讀不到回 null */
    private static function fingerprints(string $sql): ?array
    {
        global $wpdb;
        $rows = $wpdb->get_results($sql);
        $failed = (string)($wpdb->last_error ?? '') !== '' || !is_array($rows);

        return $failed ? null : array_fill_keys(array_map(static fn (object $row): string => (string)($row->fp ?? ''), $rows), true);
    }

    /** @return array{code: string, message: string} */
    private static function refuse(string $code, string $text): array
    {
        return ['code' => $code, 'message' => $code . '：' . $text];
    }

    /** 指紋只顯示前 12 碼，而且只留英數（對照表裡的值不一定是本外掛寫的）。 */
    private static function short(string $fingerprint): string
    {
        $clean = preg_replace('/[^A-Za-z0-9]/', '', $fingerprint) ?? '';

        return $clean === '' ? '?' : substr($clean, 0, 12);
    }
}
