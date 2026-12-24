<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\MapRepository;
use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
use YangSheep\YsCartWooImport\Packages\PackageReader;
use YangSheep\YsCartWooImport\Woo\YSCwciMeianSource;

/**
 * 把套件裡的美安推薦資料交給新站的美安外掛（ys_meian_import_v1）。
 * - 訂單匯入交兩次，資料都取自同一份套件（跟匯進來的訂單狀態是同一個時間點）：
 *   1. 開工、還沒改任何訂單之前（beforeOrders()）：新站已經有對應的訂單先交一次，美安那邊的紀錄先跟上舊站的進度。
 *      這樣第二次匯入途中遇到美安外掛每小時那一輪，不會對舊站已經回報過的取消再送一次。
 *      這一次新站找不到的訂單（美安外掛回 order_missing）只記筆數。
 *   2. 匯完（afterImport()）：整份再交一次，給這次新建的訂單。之前交過的回「原本就有」，報告照第一次的結果算。
 *      這一次還有新站找不到的訂單就列出舊站訂單編號。
 * - 商品匯入只在匯完交一次（商品標記、設定）。
 * - 來源 ID 換成新站 ID（對應表）；新站沒有對應的不送，報告寫原因。每 200 筆送一次；設定只跟第一次送。
 * - 新站的美安外掛要夠新（receiverState()）：沒啟用時報告寫「啟用後再匯一次」，不擋匯入。太舊時訂單匯入在第一批之前停下、
 *   不改任何訂單（ordersStop()，更新後「執行下一批」接著跑）；商品匯入照常匯完、不交美安資料，報告寫「先更新」。
 * - 每個請求最多花 SECONDS 秒交美安資料，時間到就存進度（工作的 options），下一批接著交；匯完的那一次交完才標完成。
 * - 出錯不擋匯入，報告寫一句；只有核心說「這條連線的結果未證實」時往上丟，讓工作停下、不再用這條連線寫。
 * - 報告只寫筆數、原因與舊站訂單編號，不寫 RID、Click_ID。
 */
final class YSCwciMeianCarry
{
    public const HOOK = 'ys_meian_import_v1';
    public const BATCH = 200;
    /** 每個請求交美安資料最多花的秒數（工作鎖 60 秒，還要留給同一個請求裡的那一批匯入）。 */
    public const SECONDS = 20;
    /** 工作 options 裡記進度的鍵：開工前那一次、匯完那一次。 */
    public const STATE_PRE = 'meian_pre';
    public const STATE_FINAL = 'meian_final';
    /** 匯完那一次列出新站找不到的訂單，最多列幾張（多的只計數）。 */
    public const LIST_MAX = 200;
    /** 核心說「這條連線的結果未證實」的例外：不吞，往上丟。 */
    private const UNCERTAIN = 'YangSheep\\Ecommerce\\Services\\Projection\\YSCatalogMutationUncertain';
    /**
     * 新站的美安外掛要有的能力（外掛的版本號分不出來，看這三個名字，三個都在才交）：
     * - 舊訂單再匯一次會往前走：YSMeianImporter::ORDER_DONE 含 updated。
     * - 匯入單的手動重送與測試環境下的成立，等改正式才送：YSMeianDispatcher::importAwaitingSwitch()。
     * - 匯入單取消結果不明時，說明要等改正式：YSMeianOrderPanel::ADJUST_UNKNOWN_NOTE_HELD。
     */
    public const RECEIVER_IMPORTER = 'YangSheep\\Meian\\Import\\YSMeianImporter';
    public const RECEIVER_DISPATCHER = 'YangSheep\\Meian\\Sync\\YSMeianDispatcher';
    public const RECEIVER_PANEL = 'YangSheep\\Meian\\Admin\\YSMeianOrderPanel';

    private const SETTING_LABELS = [
        'offer_id' => '商家代號',
        'advertiser_id' => '廣告商代號',
        'commission_rate' => '抽佣比例',
        'only_flagged' => '「只回報美安商品」',
        'debug_log' => '「記錄每一次送出」',
        'legacy_plugin_dir' => '舊外掛的資料夾名稱',
    ];
    private const ORDER_REASONS = [
        'unmapped' => '沒有匯入到新站',
        'invalid' => '資料格式不合',
        'order_missing' => '新站找不到這張訂單',
        'storage_unavailable' => '美安外掛的資料表還沒建好',
        'error' => '寫入時出錯',
        'no_answer' => '美安外掛沒有回覆這一筆',
    ];
    private const PRODUCT_REASONS = [
        'unmapped' => '沒有匯入到新站',
        'invalid' => '資料格式不合',
        'error' => '寫入時出錯',
        'no_answer' => '美安外掛沒有回覆',
    ];
    private const DONE = ['inserted', 'updated', 'exists', 'kept'];
    private const ERROR_SENTENCE = '美安資料沒有帶入：處理時出錯，這次匯入的商品、訂單照常完成。再匯入一次就會重新帶入。';
    private const PRE_ERROR_SENTENCE = '美安訂單（開工前）：先交美安資料時出錯，訂單照常匯入，匯完後會再交一次。這次匯入做完、報告看過之前，美安外掛請維持「測試」環境。';
    private const SETTINGS_FAILED = '美安設定沒有存進去，請再匯入一次。NetworkToken 不會帶入，請到新站的美安設定頁自己貼上。';
    private const FEED_FAILED = '美安舊網址的商品 XML 沒有放好：請到新站的美安設定頁確認「舊外掛資料夾名稱」，再按「立即產生商品 XML」。';
    private const MISSING_SENTENCE = '美安外掛說新站找不到這幾張訂單，美安資料沒有帶到（%1$d 張，舊站訂單編號）：%2$s。請確認這幾張在新站還在，再匯一次訂單。';

    /** 訂單匯入開工前，新站的美安外掛啟用了但太舊：不開工（畫面與報告都寫這一句）。 */
    public const OUTDATED_STOP = '美安外掛的版本太舊，請先更新美安外掛，再匯入訂單。';

    /**
     * 停在 OUTDATED_STOP 時接在後面的說明。工作與套件都留著；套件到期清除只留 24 小時內更新過的工作，
     * 停批時 JobRunner 會更新工作的時間（每按一次「執行下一批」就再算 24 小時）。
     */
    public const OUTDATED_RESUME = '這個工作和套件都留著。請在 24 小時內更新美安外掛，再按「執行下一批」。';

    /** 工作 options 裡記「太舊而停批的那一句已寫進報告」的鍵（JobRunner 停批時寫入）：同一個原因報告只留一列。 */
    public const STOP_NOTED = 'meian_outdated_noted';

    /** 測試用：每個請求的秒數上限（平常是 SECONDS）。 */
    private static float $budget = self::SECONDS;

    /** 測試用：認版本看的三個類別（平常是 RECEIVER_*）。 */
    private static array $receiver = [self::RECEIVER_IMPORTER, self::RECEIVER_DISPATCHER, self::RECEIVER_PANEL];

    /**
     * 訂單匯入開工前（開工前那一次還沒做完時）：新站的美安外掛啟用了但太舊就不開工，報告寫一句，回給畫面的說明；
     * 可以開工回 null。這時還沒改任何訂單、也沒交任何美安資料，更新美安外掛後同一個工作接著跑，開工前那一次照常會做。
     * 美安外掛沒啟用的站照常匯入。再按「執行下一批」又停下時（options 有 STOP_NOTED），畫面照樣回這一句，報告不再多寫一列。
     */
    public static function ordersStop(object $job): ?string
    {
        $options = self::options($job);
        $state = is_array($options[self::STATE_PRE] ?? null) ? $options[self::STATE_PRE] : [];
        if ((string)($job->type ?? '') !== 'import' || (string)($job->entity ?? '') !== 'orders' || ($state['finished'] ?? false) === true
            || self::receiverState() !== 'outdated') {
            return null;
        }
        if (($options[self::STOP_NOTED] ?? false) !== true) {
            self::say((int)($job->id ?? 0), self::OUTDATED_STOP . self::OUTDATED_RESUME, ['meian' => 'outdated_stop']);
        }

        return self::OUTDATED_STOP . self::OUTDATED_RESUME;
    }

    /**
     * 訂單匯入開工、還沒改任何訂單之前呼叫（JobRunner）：新站已經有對應的訂單先交一次。
     *
     * @param callable(array<string, mixed>):void $save 把進度存進工作的 options（鍵 STATE_PRE）
     * @return bool true＝做完或不用做，可以開始改訂單；false＝這個請求時間到，下一批接著交
     */
    public static function beforeOrders(object $job, callable $save): bool
    {
        $options = self::options($job);
        $state = is_array($options[self::STATE_PRE] ?? null) ? $options[self::STATE_PRE] : [];
        if ((string)($job->type ?? '') !== 'import' || (string)($job->entity ?? '') !== 'orders' || ($state['finished'] ?? false) === true) {
            return true;
        }
        $jobId = (int)($job->id ?? 0);
        try {
            return (new self())->pre($jobId, $options, $state, $save);
        } catch (Throwable $e) {
            self::rethrowUncertain($e);
            unset($e);
            self::say($jobId, self::PRE_ERROR_SENTENCE, ['meian' => 'pre_error']);
            // 前面幾個請求已經交過、記下的「新增／更新」照留，匯完那一次的報告才算得對。
            $save(['finished' => true, 'next' => max(0, (int)($state['next'] ?? 0)), 'changed' => is_array($state['changed'] ?? null) ? $state['changed'] : []]);
            return true;
        }
    }

    /**
     * 商品、訂單匯完時呼叫（JobRunner，標完成、刪套件之前）：整份再交一次。
     *
     * @param (callable(array<string, mixed>):void)|null $save 時間到時把進度存進工作的 options（鍵 STATE_FINAL）
     * @return bool true＝交完或不用交，可以標完成；false＝這個請求時間到，下一批接著交
     */
    public static function afterImport(object $job, ?callable $save = null): bool
    {
        $entity = (string)($job->entity ?? '');
        if ((string)($job->type ?? '') !== 'import' || !in_array($entity, ['products', 'orders'], true)) {
            return true;
        }
        $options = self::options($job);
        $state = is_array($options[self::STATE_FINAL] ?? null) ? $options[self::STATE_FINAL] : [];
        if (($state['finished'] ?? false) === true) {
            return true;
        }
        $jobId = (int)($job->id ?? 0);
        try {
            return (new self())->carry($jobId, $entity, $options, $state, $save);
        } catch (Throwable $e) {
            self::rethrowUncertain($e);
            unset($e);
            self::say($jobId, self::ERROR_SENTENCE, ['meian' => 'error']);
            return true;
        }
    }

    /**
     * 新站美安外掛的狀態：ready（啟用、夠新）、inactive（沒啟用）、outdated（啟用了但太舊，見 RECEIVER_*）。
     */
    public static function receiverState(): string
    {
        if (!function_exists('has_filter') || has_filter(self::HOOK) === false) {
            return 'inactive';
        }

        [$importer, $dispatcher, $panel] = self::$receiver;

        return self::capable($importer, $dispatcher, $panel) ? 'ready' : 'outdated';
    }

    /** 三個能力都在才算夠新（類別照外掛的自動載入去載）。 */
    private static function capable(string $importer, string $dispatcher, string $panel): bool
    {
        if (!class_exists($importer) || !defined($importer . '::ORDER_DONE')) {
            return false;
        }
        $done = constant($importer . '::ORDER_DONE');
        if (!is_array($done) || !in_array('updated', $done, true)) {
            return false;
        }
        if (!class_exists($dispatcher) || !method_exists($dispatcher, 'importAwaitingSwitch')) {
            return false;
        }

        return class_exists($panel) && defined($panel . '::ADJUST_UNKNOWN_NOTE_HELD');
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $state
     */
    private function pre(int $jobId, array $options, array $state, callable $save): bool
    {
        $path = (string)($options['file_path'] ?? '');
        $receiver = self::receiverState();
        if ($receiver === 'outdated') {
            // 太舊（JobRunner 先用 ordersStop() 擋下；這裡只在兩次檢查之間被換掉時才會到）：不記做完、不開工，下一批再擋。
            return false;
        }
        if ($path === '' || $receiver !== 'ready') {
            // 沒有套件、美安外掛沒啟用：開工前不交（匯完那一次寫報告）。
            $save(['finished' => true, 'next' => 0, 'changed' => []]);
            return true;
        }
        self::extendTime();
        $started = microtime(true);
        $records = self::records($path, 'orders');
        $entries = [];
        $maps = new MapRepository();
        $fingerprint = (string)($options['source_fingerprint'] ?? '');
        foreach ($records as $record) {
            // 新站還沒有的訂單（這次匯入才會建）這一次不送，也不寫「沒有匯入到新站」。
            $targetId = self::target($maps, $fingerprint, 'order', $record['source_id']);
            $entry = $targetId > 0 ? self::orderEntry($targetId, $record['meian']) : null;
            if ($entry !== null) {
                $entries[] = [$targetId, $entry];
            }
        }
        $next = max(0, (int)($state['next'] ?? 0));
        $sent = (int)($state['sent'] ?? 0);
        $missing = (int)($state['missing'] ?? 0);
        $other = (int)($state['other'] ?? 0);
        $changed = is_array($state['changed'] ?? null) ? $state['changed'] : [];
        while ($next < count($entries)) {
            $batch = array_slice($entries, $next, self::BATCH);
            $result = apply_filters(self::HOOK, null, ['orders' => array_map(static fn (array $pair): array => $pair[1], $batch)]);
            $outcomes = is_array($result) && is_array($result['orders'] ?? null) ? $result['orders'] : [];
            foreach ($batch as [$orderId]) {
                $outcome = is_array($outcomes[$orderId] ?? null) ? (string)($outcomes[$orderId]['outcome'] ?? '') : '';
                if (in_array($outcome, ['inserted', 'updated'], true)) {
                    $changed[(string)$orderId] = $outcome;
                }
                if (in_array($outcome, self::DONE, true)) {
                    ++$sent;
                } elseif ($outcome === 'order_missing') {
                    ++$missing;
                } else {
                    ++$other;
                }
            }
            $next += count($batch);
            if ($next < count($entries) && microtime(true) - $started >= self::$budget) {
                $save(['finished' => false, 'next' => $next, 'sent' => $sent, 'missing' => $missing, 'other' => $other, 'changed' => $changed]);
                return false;
            }
        }
        $save(['finished' => true, 'next' => $next, 'changed' => $changed]);
        if ($entries !== []) {
            self::say($jobId, self::preSentence($sent, $missing, $other), ['meian' => 'orders_pre', 'sent' => $sent, 'order_missing' => $missing, 'other' => $other]);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $state
     */
    private function carry(int $jobId, string $entity, array $options, array $state, ?callable $save): bool
    {
        $path = (string)($options['file_path'] ?? '');
        if ($path === '') {
            // 沒有套件（匯入器自己就結束了）：沒有東西可帶，也不寫報告。
            return true;
        }
        self::extendTime();
        $started = microtime(true);
        $reader = new PackageReader();
        $settings = self::settings($reader->readManifest($path)['meian']['settings'] ?? null);
        $records = self::records($path, $entity);
        if ($records === [] && $settings === null) {
            return true;
        }
        $receiver = self::receiverState();
        if ($receiver === 'outdated') {
            self::say($jobId, $records === []
                ? '新站的美安外掛版本太舊，這次沒有交美安設定；商品、訂單照常匯入。請把美安外掛更新到最新版之後再匯一次。'
                : '新站的美安外掛版本太舊，這次沒有交美安資料（這份匯出包有美安資料 ' . count($records) . ' 筆）；商品、訂單照常匯入。請把美安外掛更新到最新版之後再匯一次。',
                ['meian' => 'receiver_outdated', 'records' => count($records)]);
            return true;
        }

        $maps = new MapRepository();
        $fingerprint = (string)($options['source_fingerprint'] ?? '');
        $entries = [];
        $notCarried = is_array($state['not_carried'] ?? null) ? $state['not_carried'] : [];
        $fresh = !isset($state['next']);
        $renewals = 0;
        foreach ($records as $record) {
            if ($entity === 'orders' && ($record['meian']['renewal'] ?? false) === true) {
                ++$renewals;
            }
            $targetId = self::target($maps, $fingerprint, $entity === 'products' ? 'product' : 'order', $record['source_id']);
            if ($targetId <= 0) {
                if ($fresh) {
                    $notCarried['unmapped'] = ($notCarried['unmapped'] ?? 0) + 1;
                }
                continue;
            }
            $entry = $entity === 'products' ? self::productFlag($record['meian']) : self::orderEntry($targetId, $record['meian']);
            if ($entry === null) {
                if ($fresh) {
                    $notCarried['invalid'] = ($notCarried['invalid'] ?? 0) + 1;
                }
                continue;
            }
            $entries[] = [$targetId, $entry, $record['number']];
        }

        $preChanged = is_array($options[self::STATE_PRE]['changed'] ?? null) ? $options[self::STATE_PRE]['changed'] : [];
        $done = (is_array($state['done'] ?? null) ? $state['done'] : []) + ['inserted' => 0, 'updated' => 0, 'exists' => 0, 'kept' => 0, 'flagged' => 0, 'unflagged' => 0];
        $missing = is_array($state['missing'] ?? null) ? $state['missing'] : [];
        $missingMore = (int)($state['missing_more'] ?? 0);
        $settingsResult = is_array($state['settings'] ?? null) ? $state['settings'] : null;
        $feedFailed = ($state['feed_failed'] ?? false) === true;
        $next = max(0, (int)($state['next'] ?? 0));
        $sendSettings = $fresh && $settings !== null;
        while ($next < count($entries) || $sendSettings) {
            $batch = array_slice($entries, $next, self::BATCH);
            $bundle = [];
            if ($sendSettings) {
                $bundle['settings'] = $settings;
            }
            if ($batch !== []) {
                if ($entity === 'products') {
                    $bundle['products'] = [];
                    foreach ($batch as [$targetId, $flag]) {
                        $bundle['products'][$targetId] = $flag;
                    }
                } else {
                    $bundle['orders'] = array_map(static fn (array $row): array => $row[1], $batch);
                }
            }
            $result = apply_filters(self::HOOK, null, $bundle);
            if ($result === null && $fresh && $next === 0) {
                // 美安外掛沒啟用：不擋匯入，報告寫有幾筆、之後再匯一次。
                self::say($jobId, $records === []
                    ? '這份匯出包有美安設定，啟用美安外掛後再匯一次就會補上。'
                    : '這份匯出包有美安資料 ' . count($records) . ' 筆，啟用美安外掛後再匯一次就會補上。', ['meian' => 'receiver_inactive', 'records' => count($records)]);
                return true;
            }
            if (!is_array($result)) {
                $result = [];
            }
            if ($sendSettings) {
                $settingsResult = is_array($result['settings'] ?? null) ? $result['settings'] : [];
                $sendSettings = false;
            }
            $feed = $result['legacy_feed'] ?? null;
            if (is_array($feed) && (($feed['outcome'] ?? '') === 'error' || ($feed['feed'] ?? '') === 'error')) {
                $feedFailed = true;
            }
            if ($entity === 'products') {
                self::countProducts($batch, $result['products'] ?? null, $done, $notCarried);
            } else {
                self::countOrders($batch, $result['orders'] ?? null, $preChanged, $done, $notCarried, $missing, $missingMore);
            }
            $next += count($batch);
            if ($next < count($entries) && $save !== null && microtime(true) - $started >= self::$budget) {
                $save(['finished' => false, 'next' => $next, 'done' => $done, 'not_carried' => $notCarried, 'missing' => $missing, 'missing_more' => $missingMore,
                    'settings' => $settingsResult, 'feed_failed' => $feedFailed]);
                return false;
            }
        }
        if ($save !== null && !$fresh) {
            $save(['finished' => true]);
        }

        if ($settingsResult !== null) {
            self::say($jobId, self::settingsSentence($settingsResult), ['meian' => 'settings']);
        }
        if ($feedFailed) {
            self::say($jobId, self::FEED_FAILED, ['meian' => 'legacy_feed']);
        }
        if ($records !== []) {
            self::say($jobId, $entity === 'products'
                ? self::productSentence(count($records), $done, $notCarried)
                : self::orderSentence(count($records), $renewals, $done, $notCarried), ['meian' => $entity, 'records' => count($records), 'done' => $done, 'not_carried' => $notCarried]);
        }
        if ($missing !== []) {
            foreach (self::missingSentences($missing, $missingMore) as $sentence) {
                self::say($jobId, $sentence, ['meian' => 'order_missing', 'count' => count($missing) + $missingMore]);
            }
        }

        return true;
    }

    /**
     * 新站找不到的訂單那一句（MISSING_SENTENCE）：編號一句放不下時分成幾列，每列都是整句（張數、沒列的張數、下一步都在）。
     *
     * @param list<string> $missing 舊站訂單編號（最多 LIST_MAX 個）
     * @return list<string>
     */
    private static function missingSentences(array $missing, int $more): array
    {
        $sentence = static fn (array $part): string => sprintf(self::MISSING_SENTENCE, count($missing) + $more, implode('、', $part) . ($more > 0 ? '，另 ' . $more . ' 張' : ''));

        return array_column(YSCwciFieldReport::rows($sentence, $missing), 'text');
    }

    /**
     * 套件裡帶美安資料的那幾列：來源 ID、舊站訂單編號（報告用）、美安資料。
     *
     * @return list<array{source_id: string, number: string, meian: array<string, mixed>}>
     */
    private static function records(string $path, string $entity): array
    {
        $records = [];
        foreach ((new PackageReader())->streamJsonLines($path, $entity === 'products' ? 'products.jsonl' : 'orders.jsonl') as $record) {
            if (is_array($record['meian'] ?? null)) {
                $sourceId = (string)($record['source_id'] ?? '');
                $number = is_scalar($record['number'] ?? null) ? trim((string)$record['number']) : '';
                $records[] = ['source_id' => $sourceId, 'number' => $number !== '' ? $number : $sourceId, 'meian' => $record['meian']];
            }
        }

        return $records;
    }

    private static function target(MapRepository $maps, string $fingerprint, string $entity, string $sourceId): int
    {
        $map = $sourceId === '' ? null : $maps->find($fingerprint, $entity, $sourceId);

        return is_object($map) ? (int)($map->target_id ?? 0) : 0;
    }

    /**
     * 套件裡的設定：只收字串值，名稱含 token 的鍵不送。沒有回 null。
     *
     * @return array<string, string>|null
     */
    private static function settings(mixed $settings): ?array
    {
        if (!is_array($settings)) {
            return null;
        }
        $out = [];
        foreach ($settings as $name => $value) {
            $allowed = in_array($name, YSCwciMeianSource::SETTING_OPTIONS, true) || $name === 'legacy_plugin_dir';
            if (is_string($name) && $allowed && stripos($name, 'token') === false && is_string($value)) {
                $out[$name] = $value;
            }
        }

        return $out === [] ? null : $out;
    }

    /** @param array<string, mixed> $meian */
    private static function productFlag(array $meian): ?string
    {
        $flag = $meian['is_shopcom'] ?? null;

        return in_array($flag, ['1', '0'], true) ? $flag : null;
    }

    /**
     * 交給美安外掛的一張訂單：新站訂單 ID、五個 meta（續約單不帶 shopcom_order_total）、當初回報的訂單編號與日期。
     * 套件可能被手改過：只抄五個 meta 的文字值；shopcom_args 只留 transfer、cancelled、errorMessage 三個文字鍵。
     *
     * @param array<string, mixed> $meian
     * @return array<string, mixed>|null
     */
    private static function orderEntry(int $orderId, array $meian): ?array
    {
        if (!is_array($meian['meta'] ?? null)) {
            return null;
        }
        $meta = [];
        foreach (YSCwciMeianSource::ORDER_META as $key) {
            $value = $meian['meta'][$key] ?? null;
            if ($key === 'shopcom_args') {
                $args = [];
                foreach (YSCwciMeianSource::ARGS_KEYS as $argKey) {
                    if (is_array($value) && is_string($value[$argKey] ?? null)) {
                        $args[$argKey] = $argKey === 'errorMessage' ? YSCwciMeianSource::maskToken($value[$argKey]) : $value[$argKey];
                    }
                }
                if ($args !== []) {
                    $meta[$key] = $args;
                }
            } elseif (is_string($value)) {
                $meta[$key] = $value;
            }
        }
        if (($meian['renewal'] ?? false) === true) {
            unset($meta['shopcom_order_total']);
        }
        $entry = ['order_id' => $orderId, 'meta' => $meta];
        foreach (['reported_order_number', 'reported_order_date'] as $key) {
            if (is_string($meian[$key] ?? null) && $meian[$key] !== '') {
                $entry[$key] = $meian[$key];
            }
        }

        return $entry;
    }

    /**
     * 美安外掛對每張訂單的回覆：inserted（新增）、updated（照這次資料往前走）、exists（原本就有，資料一樣或比較舊）、
     * kept（新站已處理過，不動）都算帶到；開工前那一次新增或更新過的，這一次回 exists 時照開工前的結果算。
     * order_missing 另記舊站訂單編號；其他照原因記，認不得的算沒有回覆。
     *
     * @param list<array{0:int,1:mixed,2:string}> $batch
     * @param array<string, string>               $preChanged
     * @param array<string, int>                  $done
     * @param array<string, int>                  $notCarried
     * @param list<string>                        $missing
     */
    private static function countOrders(array $batch, mixed $outcomes, array $preChanged, array &$done, array &$notCarried, array &$missing, int &$missingMore): void
    {
        foreach ($batch as [$orderId, , $number]) {
            $outcome = is_array($outcomes) && is_array($outcomes[$orderId] ?? null) ? (string)($outcomes[$orderId]['outcome'] ?? '') : '';
            if ($outcome === 'exists' && in_array($preChanged[(string)$orderId] ?? null, ['inserted', 'updated'], true)) {
                $outcome = $preChanged[(string)$orderId];
            }
            if (in_array($outcome, self::DONE, true)) {
                ++$done[$outcome];
                continue;
            }
            if ($outcome === 'order_missing') {
                if (count($missing) < self::LIST_MAX) {
                    $missing[] = $number;
                } else {
                    ++$missingMore;
                }
            }
            $reason = isset(self::ORDER_REASONS[$outcome]) && $outcome !== 'unmapped' ? $outcome : 'no_answer';
            $notCarried[$reason] = ($notCarried[$reason] ?? 0) + 1;
        }
    }

    /**
     * @param list<array{0:int,1:mixed,2:string}> $batch
     * @param array<string, int>                  $done
     * @param array<string, int>                  $notCarried
     */
    private static function countProducts(array $batch, mixed $result, array &$done, array &$notCarried): void
    {
        if ($batch === []) {
            return;
        }
        $outcome = is_array($result) ? (string)($result['outcome'] ?? '') : '';
        if ($outcome === 'saved') {
            $done['flagged'] += max(0, (int)($result['flagged'] ?? 0));
            $done['unflagged'] += max(0, (int)($result['unflagged'] ?? 0));
            return;
        }
        $reason = in_array($outcome, ['invalid', 'error'], true) ? $outcome : 'no_answer';
        $notCarried[$reason] = ($notCarried[$reason] ?? 0) + count($batch);
    }

    /** @param array<string, mixed> $result */
    private static function settingsSentence(array $result): string
    {
        if (($result['outcome'] ?? '') === 'error') {
            return self::SETTINGS_FAILED;
        }
        $labels = static fn (mixed $keys): array => array_values(array_filter(array_map(
            static fn (mixed $key): ?string => is_string($key) ? (self::SETTING_LABELS[$key] ?? null) : null,
            is_array($keys) ? $keys : []
        )));
        $applied = $labels($result['applied'] ?? []);
        $skipped = $labels($result['skipped'] ?? []);
        $sentence = $applied === [] ? '美安設定：沒有帶入' : '美安設定：帶入舊外掛的' . implode('、', $applied);
        if ($skipped !== []) {
            $sentence .= ($applied === [] ? '，' : '；') . implode('、', $skipped) . '格式不合，沒有帶入';
        }

        return $sentence . '。NetworkToken 不會帶入，請到新站的美安設定頁自己貼上。';
    }

    private static function preSentence(int $sent, int $missing, int $other): string
    {
        $sentence = '美安訂單（開工前）：新站已經有的訂單先交給美安外掛，帶到 ' . $sent . ' 張，美安那邊先跟上舊站的進度，才開始改訂單';
        if ($missing > 0) {
            $sentence .= '；新站找不到 ' . $missing . ' 張';
        }
        if ($other > 0) {
            $sentence .= '；另有 ' . $other . ' 張這次沒交成';
        }

        return $sentence . ($missing + $other > 0 ? '，匯完後會再交一次' : '') . '。';
    }

    /**
     * @param array<string, int> $done
     * @param array<string, int> $notCarried
     */
    private static function orderSentence(int $records, int $renewals, array $done, array $notCarried): string
    {
        $sentence = '美安訂單：這份匯出包有 ' . $records . ' 張訂單帶美安資料'
            . ($renewals > 0 ? '（其中續約單 ' . $renewals . ' 張，續約單不帶第一張單的金額）' : '') . '。'
            . '新增 ' . $done['inserted'] . ' 張';
        foreach (['updated' => '更新 %d 張', 'exists' => '原本就有 %d 張', 'kept' => '沒動 %d 張（新站已處理過）'] as $key => $format) {
            if (($done[$key] ?? 0) > 0) {
                $sentence .= '、' . sprintf($format, $done[$key]);
            }
        }

        return $sentence . self::notCarried($notCarried, self::ORDER_REASONS, '張') . '。';
    }

    /**
     * @param array<string, int> $done
     * @param array<string, int> $notCarried
     */
    private static function productSentence(int $records, array $done, array $notCarried): string
    {
        $sentence = '美安商品：這份匯出包有 ' . $records . ' 個商品帶美安標記。'
            . '設成美安商品 ' . $done['flagged'] . ' 個、不是美安商品 ' . $done['unflagged'] . ' 個';

        return $sentence . self::notCarried($notCarried, self::PRODUCT_REASONS, '個') . '。';
    }

    /**
     * @param array<string, int>    $notCarried
     * @param array<string, string> $labels
     */
    private static function notCarried(array $notCarried, array $labels, string $unit): string
    {
        $total = array_sum($notCarried);
        if ($total <= 0) {
            return '';
        }
        $parts = [];
        foreach ($labels as $reason => $label) {
            if (($notCarried[$reason] ?? 0) > 0) {
                $parts[] = $label . ' ' . $notCarried[$reason] . ' ' . $unit;
            }
        }

        return '；沒帶 ' . $total . ' ' . $unit . '：' . implode('、', $parts);
    }

    /** @return array<string, mixed> */
    private static function options(object $job): array
    {
        $options = json_decode((string)($job->options_json ?? ''), true);

        return is_array($options) ? $options : [];
    }

    /** 交美安資料要讀整份套件、每張查一次對應：執行時間上限太短時拉長（每個請求還是只花 SECONDS 秒）。 */
    private static function extendTime(): void
    {
        $limit = (int)ini_get('max_execution_time');
        if ($limit > 0 && $limit < 120 && function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
    }

    /** 核心說「這條連線的結果未證實」：不吞，讓工作停下（JobRunner 保留鎖、不再用這條連線寫）。 */
    private static function rethrowUncertain(Throwable $e): void
    {
        if (is_a($e, self::UNCERTAIN)) {
            throw $e;
        }
    }

    /** 報告的一句（欄位摘要那一區）。寫不進去也不丟例外（連線未證實除外）。 */
    private static function say(int $jobId, string $sentence, array $context): void
    {
        try {
            (new ErrorRepository())->record($jobId, YSCwciFieldReport::ENTITY, '', $sentence, $context);
        } catch (Throwable $e) {
            self::rethrowUncertain($e);
            unset($e);
        }
    }
}
