<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;

/**
 * 優惠券匯入報告的句子，與券表各欄的比較（覆蓋時列出蓋掉了新站改過的哪些欄）。
 * 報告只寫舊站的券編號與新站編號，不寫代碼、Email：代碼是可以拿去用的東西，報告會被下載、轉寄。
 */
final class YSCwciCouponReport
{
    public const ENTITY = 'coupon';

    /** 核心沒有匯入優惠券的介面（3.0.7 以前）。 */
    public const NEEDS_CORE = '優惠券要 YS CART 3.0.7 以上才能匯入，這次沒有匯入。';
    /** 核心的券表還沒補好 3.0.7 的欄位（核心沒補成時隔一小時會自己再試）。 */
    public const NOT_READY = '新站的優惠券資料表還沒升級好，這次沒有匯入優惠券。YS CART 會自己再升級一次，一小時後用同樣的設定再匯一次；'
        . '還是出現這一句，請技術人員看「系統日誌」裡資料庫升級的紀錄。';
    public const NOT_IN_PACKAGE = '這份套件裡沒有優惠券，這次沒有匯入。下一步：到舊站的「YS CART WC 匯入」按「匯出優惠券」，再用那份套件匯一次。';

    /** 新站的優惠券頁。 */
    private const PAGE = '「優惠促銷 → 優惠券」';
    private const RETRY = '用同樣的設定再匯一次（已匯入的不會重複建）；還是失敗，請把這一列交給技術人員';

    /** 清單（YSCwciFieldReport 的游標清單）。 */
    public const LIST_UNMATCHED = 'coupon_uses_without_member';
    public const LIST_DELETED = 'coupon_deleted_on_site';
    public const LIST_OLDER = 'coupon_uses_older_package';
    public const LIST_NOT_SENT = 'coupon_not_in_package';
    public const LIST_FREE_SHIPPING = 'coupon_free_shipping';
    public const LIST_PER_MEMBER = 'coupon_per_member_limit';

    /** 匯入會寫的欄 => 新站優惠券頁上的名稱。 */
    private const COLUMNS = [
        'code' => '優惠券代碼', 'description' => '說明', 'discount_type' => '折扣類型', 'discount_value' => '折扣值', 'with_free_shipping' => '同時免運費',
        'min_amount' => '最低消費金額', 'max_discount' => '折扣上限', 'type' => '使用類型', 'max_uses' => '總使用次數上限', 'max_uses_per_user' => '每人使用次數',
        'product_ids' => '指定商品', 'category_ids' => '指定分類', 'exclude_product_ids' => '排除商品', 'exclude_category_ids' => '排除分類',
        'valid_from' => '開始時間', 'valid_to' => '結束時間', 'is_active' => '狀態', 'first_purchase_only' => '僅限初次消費',
    ];
    /** 只寫欄名、不寫內容的欄。 */
    private const NAME_ONLY = ['code', 'description'];
    private const MONEY = ['discount_value', 'min_amount', 'max_discount'];
    private const COUNTS = ['max_uses', 'max_uses_per_user'];
    private const SWITCHES = ['with_free_shipping', 'is_active', 'first_purchase_only'];
    private const WORDS = [
        'discount_type' => ['fixed' => '固定金額', 'percent' => '百分比', 'free_shipping' => '免運', 'attribution' => '只記錄代碼'],
        'type' => ['single' => '單次使用', 'multi' => '多次使用'],
        'is_active' => ['1' => '啟用', '0' => '停用'],
    ];

    /**
     * 券表的一列整理成好比較的字：金額兩位小數、清單排序、空白與 0 都當不限、換行統一。
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    public static function values(array $row): array
    {
        $out = [];
        foreach (array_keys(self::COLUMNS) as $column) {
            $value = is_scalar($row[$column] ?? null) ? (string)$row[$column] : '';
            if (in_array($column, self::MONEY, true)) {
                $value = (float)$value > 0 ? sprintf('%.2f', (float)$value) : '';
            } elseif (in_array($column, self::COUNTS, true)) {
                $value = (int)$value > 0 ? (string)(int)$value : '';
            } elseif (in_array($column, self::SWITCHES, true)) {
                $value = (int)$value === 1 ? '1' : '0';
            } elseif (str_ends_with($column, '_ids')) {
                $ids = json_decode($value, true);
                $ids = array_values(array_unique(array_map('intval', array_filter(is_array($ids) ? $ids : [], 'is_numeric'))));
                sort($ids);
                $value = implode(',', $ids);
            } else {
                $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
            }
            $out[$column] = $value;
        }

        return $out;
    }

    /**
     * 各欄現在的內容記成短雜湊，存在對應表，下次覆蓋時看得出哪些欄是新站改的（不存內容）。
     *
     * @param array<string, string> $values
     * @return array<string, string>
     */
    public static function digests(array $values): array
    {
        return array_map(static fn (string $value): string => substr(hash('sha256', $value), 0, 16), $values);
    }

    /**
     * 覆蓋前後不同、而且覆蓋前不是上次匯入寫的那個內容（新站改過的）：一欄一項。沒有上次的紀錄時，不同的都列。
     *
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @param array<string, mixed>  $recorded digests() 存的
     * @return list<string>
     */
    public static function replaced(array $before, array $after, array $recorded): array
    {
        $digests = self::digests($before);
        $out = [];
        foreach (self::COLUMNS as $column => $label) {
            $old = $before[$column] ?? '';
            $new = $after[$column] ?? '';
            if ($old === $new || ($recorded[$column] ?? null) === $digests[$column]) {
                continue;
            }
            $out[] = in_array($column, self::NAME_ONLY, true) ? $label : $label . '（' . self::word($column, $old) . ' → ' . self::word($column, $new) . '）';
        }

        return $out;
    }

    private static function word(string $column, string $value): string
    {
        if (isset(self::WORDS[$column])) {
            return self::WORDS[$column][$value] ?? $value;
        }
        if (in_array($column, self::SWITCHES, true)) {
            return $value === '1' ? '有' : '沒有';
        }
        if (str_starts_with($column, 'exclude_')) {
            return $value === '' ? '不排除' : (substr_count($value, ',') + 1) . ' 個';
        }
        if ($value === '') {
            return '不限';
        }
        if (str_ends_with($column, '_ids')) {
            return (substr_count($value, ',') + 1) . ' 個';
        }

        return in_array($column, self::MONEY, true) ? YSCwciCouponMapper::money($value) : $value;
    }

    /**
     * 有事要說的券一張一列：停用的原因、要讓店家知道的事、略過的項目、覆蓋掉新站改過的欄位、重新建立。都沒有就不寫。
     *
     * @param list<string> $stop
     * @param list<string> $notes
     * @param list<string> $skipped
     * @param list<string> $replaced
     */
    public static function record(int $jobId, string $ref, int $couponId, array $stop, array $notes, array $skipped, array $replaced, bool $rebuilt): void
    {
        $parts = [];
        if ($rebuilt) {
            $parts[] = '在新站刪掉過，這次照舊站重新建立';
        }
        if ($stop !== []) {
            $parts[] = '建成停用，因為：' . implode('；', $stop) . '。到新站' . self::PAGE . '看過、改好再啟用';
        }
        $parts = array_merge($parts, $notes);
        if ($replaced !== []) {
            $parts[] = '新站改過的地方照舊站換回：' . implode('、', $replaced);
        }
        if ($skipped !== []) {
            $parts[] = '略過：' . implode('；', $skipped);
        }
        if ($parts !== []) {
            (new ErrorRepository())->record($jobId, self::ENTITY, $ref, '新站編號 ' . $couponId . '：' . implode('。', $parts) . '。', ['ys_id' => $couponId]);
        }
    }

    /** 拿掉句尾的句號（後面還要接字）。用 /u 比對整個字：rtrim() 一次剪一個位元組，「時」「需」最後一個位元組和「。」的一樣，會被切壞。 */
    private static function open(string $text): string
    {
        return preg_replace('/。+\z/u', '', $text) ?? $text;
    }

    /** 沒有匯入的一張：為什麼、下一步。 */
    public static function failed(int $jobId, string $ref, string $why, string $next = self::RETRY): void
    {
        (new ErrorRepository())->record($jobId, self::ENTITY, $ref, '這張沒有匯入：' . self::open($why) . '。下一步：' . $next . '。', []);
    }

    /**
     * 核心沒收下這張（YSCouponImport 的結果）。核心的句子只在 invalid 時用：那幾句不含代碼。
     *
     * @param array<string, mixed> $result
     */
    public static function refused(int $jobId, string $ref, array $result): void
    {
        $status = (string)($result['status'] ?? '');
        if ($status === 'code_taken') {
            $other = (int)($result['coupon_id'] ?? 0);
            self::failed($jobId, $ref, '新站已經有同一個代碼的優惠券（新站編號 ' . $other . '）',
                '要用新站那一張就不用處理；要用舊站這一張，到新站' . self::PAGE . '把新站編號 ' . $other . ' 的代碼改掉，再用同樣的設定匯一次');
            return;
        }
        if ($status === 'invalid') {
            $message = strtr((string)preg_replace('/，(未儲存任何變更|沒有寫入)。?\z/u', '', trim((string)($result['message'] ?? ''))), self::COLUMNS);
            self::failed($jobId, $ref, '新站不收這張的設定（' . self::open($message) . '）', '到舊站改好這張優惠券、重新匯出，再匯一次');
            return;
        }
        self::failed($jobId, $ref, $status === 'schema_not_ready' ? '新站的優惠券資料表還沒升級好' : '新站寫入資料庫沒有成功');
    }

    /** 建好了、使用次數沒寫進去：先停用。 */
    public static function usageFailed(int $jobId, string $ref, int $couponId, bool $created): void
    {
        $what = $created ? '已經建立、先停用，但使用次數沒有寫進去' : '使用次數沒有寫進去，這張的其他內容也沒有改';
        (new ErrorRepository())->record($jobId, self::ENTITY, $ref, '新站編號 ' . $couponId . '：' . $what . '。下一步：用同樣的設定再匯一次會補完'
            . ($created ? '、照舊站啟用' : '') . '；還是失敗，請把這一列交給技術人員。', ['ys_id' => $couponId]);
    }

    /**
     * 工作做完的一句：幾張新建、更新、沒變、沒動、沒有匯入，其中幾張停用。
     *
     * @param array<string, int> $counts
     */
    public static function total(array $counts): string
    {
        $n = static fn (string $key): int => (int)($counts[$key] ?? 0);
        $parts = [];
        foreach (['created' => '新建 %d 張', 'updated' => '更新 %d 張', 'unchanged' => '%d 張沒有變', 'kept' => '%d 張已經匯入過、內容沒有動', 'deleted' => '%d 張在新站刪掉過、沒有建回來',
            'failed' => '%d 張沒有匯入'] as $key => $text) {
            if ($n($key) > 0) {
                $parts[] = sprintf($text, $n($key));
            }
        }
        $off = $n('off');

        return implode('、', $parts) . '。' . ($off > 0 ? '其中 ' . $off . ' 張停用，匯入報告寫每一張的原因；到新站' . self::PAGE . '看過再啟用。' : '');
    }

    /**
     * 清單各一句（一列放不下時分列，每列都是整句）。
     *
     * @param array<string, array{ids: list<string>, more: int}> $lists
     */
    public static function lists(int $jobId, array $lists): void
    {
        $repo = new ErrorRepository();
        foreach ([self::LIST_FREE_SHIPPING, self::LIST_PER_MEMBER, self::LIST_NOT_SENT, self::LIST_DELETED, self::LIST_OLDER, self::LIST_UNMATCHED] as $list) {
            $set = $lists[$list] ?? ['ids' => [], 'more' => 0];
            if ($set['ids'] === []) {
                continue;
            }
            $count = count($set['ids']) + (int)$set['more'];
            $rest = (int)$set['more'] > 0 ? '…（另有 ' . (int)$set['more'] . ' 張沒列出）' : '';
            $rows = YSCwciFieldReport::rows(static fn (array $ids): string => self::listSentence($list, $count, implode('、', $ids) . $rest), $set['ids']);
            foreach ($rows as $row) {
                $repo->record($jobId, YSCwciFieldReport::ENTITY, '', $row['text'], ['list' => $list, 'ids' => $row['ids'], 'more' => (int)$set['more']]);
            }
        }
    }

    private static function listSentence(string $list, int $count, string $ids): string
    {
        return match ($list) {
            self::LIST_FREE_SHIPPING => '優惠券有 ' . $count . ' 張勾了免運：舊站編號 ' . $ids . '。新站用這些券時，每一種運送方式都免運費；舊站只有開放用優惠券的「免費運送」方式才免運'
                . '（看運送地區與滿額設定）。比舊站寬、不想這樣給的，到新站' . self::PAGE . '停用。',
            self::LIST_PER_MEMBER => '優惠券有 ' . $count . ' 張限制每人使用次數：舊站編號 ' . $ids . '。這種券在新站要先登入會員才能用；在舊站，訪客不登入也能用。',
            self::LIST_NOT_SENT => '優惠券有 ' . $count . ' 張之前從舊站匯入、新站還開著，這份套件裡卻沒有（舊站已經停用、刪掉、到期，或匯出時填了不匯出）：新站編號 ' . $ids
                . '。這次沒有改；不要用的到新站' . self::PAGE . '停用。',
            self::LIST_DELETED => '優惠券有 ' . $count . ' 張之前匯入過、在新站刪掉了，沒有建回來：舊站編號 ' . $ids . '。要建回來，用「覆蓋已匯入」再匯一次。',
            self::LIST_OLDER => '優惠券有 ' . $count . ' 張的使用次數沒有改：這份套件比上次匯入的舊，改了次數會倒退。舊站編號 ' . $ids . '。要更新使用次數，到舊站重新匯出優惠券再匯一次。',
            default => '每人限用次數的優惠券有 ' . $count . ' 張，部分使用紀錄對不到新站會員（訪客，或還沒匯入的會員），那幾次只算進總次數：舊站編號 ' . $ids
                . '。先匯會員與訂單，再用「忽略已匯入」匯一次優惠券，對得到的會補上。',
        };
    }
}
