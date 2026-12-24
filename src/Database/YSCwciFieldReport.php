<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields;

/**
 * 匯入報告的欄位摘要：每批的計數（欄位 → 原因碼 → 筆數）累加在工作游標裡，匯入做完時每個欄位寫一列
 * （entity＝field_summary），說明哪些已匯入、哪些沒有寫入與原因。報告列表把摘要列排在最前面。
 * 只寫筆數與原因碼，不寫任何一筆的值。
 */
final class YSCwciFieldReport
{
    public const ENTITY = 'field_summary';
    public const CURSOR_KEY = 'fields';
    /** 這一輪沒有做的資料（固定句，客戶匯入做完時寫一列）。 */
    public const NOT_THIS_ROUND = '購物金、點數：這一輪不匯入，新站的購物金與點數不會因為匯入而改變。';

    /** 游標裡記清單（單號、編號）的鍵；每張清單最多記 LIST_MAX 個，多的只計數。 */
    public const LIST_KEY = 'listed';
    public const LIST_MAX = 1000;

    /** 報告一列最多幾個字：同 YSCwciReportText::MAX（畫面與 CSV 超過就截）。清單照這個上限分列（rows()）。 */
    public const ROW_MAX = 2000;

    /** 一個編號連同句子就超過一列的上限時，句尾寫的張數（編號最長 80 字，實際不會發生）。 */
    private const TOO_LONG = '（另有 %d 筆編號太長沒列出）';

    /** @var array<string, array<string, int>> */
    private array $counts = [];

    /** @var array<string, list<string>> */
    private array $lists = [];

    /** @var array<string, array<string, true>> 這一批拿掉的編號（併游標時從之前的累計拿掉）。 */
    private array $unlisted = [];

    public function add(string $field, string $code): void
    {
        $this->counts[$field][$code] = ($this->counts[$field][$code] ?? 0) + 1;
    }

    /** 清單一項最多幾個字：超過的截成 ITEM_MAX - 1 個字加「…」（編號寫在前面，截掉的是名稱的尾巴）。 */
    public const ITEM_MAX = 80;

    /** 記一個編號進清單（例如沒轉的訂單編號）；只放編號與代碼，不放內容。同一張清單重複的只記一次。 */
    public function listId(string $list, string $id): void
    {
        $id = self::item($id);
        if (!in_array($id, $this->lists[$list] ?? [], true)) {
            $this->lists[$list][] = $id;
        }
    }

    /**
     * 從清單拿掉一個編號（例如同一位會員後來由別張訂單補上了正常的生日）：這一批記的與之前幾批累計的都拿掉；
     * 之後同一批再記一次的照記。
     */
    public function unlistId(string $list, string $id): void
    {
        $id = self::item($id);
        if (isset($this->lists[$list])) {
            $this->lists[$list] = array_values(array_filter($this->lists[$list], static fn (string $listed): bool => $listed !== $id));
        }
        $this->unlisted[$list][$id] = true;
    }

    /** 清單的一項：超過 ITEM_MAX 個字截短（不截的話併進游標時會被當成不合格、整項不見）。 */
    private static function item(string $id): string
    {
        return mb_strlen($id) > self::ITEM_MAX ? mb_substr($id, 0, self::ITEM_MAX - 1) . '…' : $id;
    }

    /**
     * 這一批的清單併進游標裡的累計。
     *
     * @param array<string, mixed> $cursor
     * @return array<string, array{ids: list<string>, more: int}>
     */
    public function listsWith(array $cursor): array
    {
        $total = [];
        $previous = is_array($cursor[self::LIST_KEY] ?? null) ? $cursor[self::LIST_KEY] : [];
        foreach ($previous as $list => $set) {
            if (is_string($list) && preg_match('/^[a-z_]{1,60}\z/', $list) === 1 && is_array($set)) {
                $ids = array_values(array_filter(is_array($set['ids'] ?? null) ? $set['ids'] : [], 'is_string'));
                $gone = $this->unlisted[$list] ?? [];
                $ids = array_values(array_filter($ids, static fn (string $id): bool => !isset($gone[$id])));
                $total[$list] = ['ids' => array_slice($ids, 0, self::LIST_MAX), 'more' => max(0, (int)($set['more'] ?? 0))];
            }
        }
        foreach ($this->lists as $list => $ids) {
            if (preg_match('/^[a-z_]{1,60}\z/', $list) !== 1) {
                continue;
            }
            $total[$list] ??= ['ids' => [], 'more' => 0];
            foreach ($ids as $id) {
                if (preg_match('/^[^\x00-\x1F\x7F]{1,80}\z/u', $id) !== 1 || in_array($id, $total[$list]['ids'], true)) {
                    continue;
                }
                if (count($total[$list]['ids']) < self::LIST_MAX) {
                    $total[$list]['ids'][] = $id;
                } else {
                    $total[$list]['more']++;
                }
            }
        }

        return $total;
    }

    /**
     * 清單一張寫一列摘要（entity＝field_summary），句子見 YSCwciMigrationFields::listSentence()。
     * 一句放不下時分成幾列（rows()），每列都是整句、帶整張清單的筆數，細節記這一列的編號與第幾列。
     *
     * @param array<string, array{ids: list<string>, more: int}> $lists
     */
    public static function flushLists(int $jobId, array $lists): void
    {
        $repo = new ErrorRepository();
        foreach ($lists as $list => $set) {
            if ($set['ids'] === []) {
                continue;
            }
            $list = (string)$list;
            $more = (int)$set['more'];
            $listed = count($set['ids']);
            $rows = self::rows(static fn (array $part): string => YSCwciMigrationFields::listSentence($list, $part, $more, $listed), $set['ids']);
            foreach ($rows as $k => $row) {
                $repo->record($jobId, self::ENTITY, '', $row['text'], ['list' => $list, 'ids' => $row['ids'], 'more' => $more]
                    + (count($rows) > 1 ? ['part' => $k + 1, 'parts' => count($rows)] : []));
            }
        }
    }

    /**
     * 編號清單分成幾列，每列不超過 ROW_MAX 字（畫面與 CSV 都不截）：每列是完整的一句（筆數、說明、下一步都在），
     * 只有編號分段，照原來的順序；兩列以上時句尾加「（共 n 列，這是第 k 列）」。$sentence 收這一列的編號、回這一列的句子
     * （筆數要用整張清單的）。一個編號連同句子就放不下的不列，每列句尾寫「另有 N 筆編號太長沒列出」。
     *
     * @param callable(list<string>): string $sentence
     * @param list<string>                   $ids
     * @return list<array{text: string, ids: list<string>}>
     */
    public static function rows(callable $sentence, array $ids): array
    {
        $note = static fn (int $part, int $parts): string => $parts > 1 ? sprintf('（共 %d 列，這是第 %d 列）', $parts, $part) : '';
        // 先留句尾的位子（列數用編號數估，位數只會多不會少）。
        $room = self::ROW_MAX - mb_strlen($note(count($ids) + 1, count($ids) + 1)) - mb_strlen(sprintf(self::TOO_LONG, count($ids)));
        $chunks = [];
        $chunk = [];
        $dropped = 0;
        foreach ($ids as $id) {
            if (mb_strlen($sentence([$id])) > $room) {
                ++$dropped;
                continue;
            }
            if ($chunk !== [] && mb_strlen($sentence([...$chunk, $id])) > $room) {
                $chunks[] = $chunk;
                $chunk = [];
            }
            $chunk[] = $id;
        }
        if ($chunk !== [] || $chunks === []) {
            $chunks[] = $chunk;
        }
        $tail = $dropped > 0 ? sprintf(self::TOO_LONG, $dropped) : '';
        $rows = [];
        foreach ($chunks as $k => $part) {
            $rows[] = ['text' => $sentence($part) . $tail . $note($k + 1, count($chunks)), 'ids' => $part];
        }

        return $rows;
    }

    /**
     * 這一批的計數併進游標裡的累計。
     *
     * @param array<string, mixed> $cursor
     * @return array<string, array<string, int>>
     */
    public function mergedWith(array $cursor): array
    {
        $total = [];
        $previous = is_array($cursor[self::CURSOR_KEY] ?? null) ? $cursor[self::CURSOR_KEY] : [];
        foreach ([$previous, $this->counts] as $set) {
            foreach ($set as $field => $codes) {
                if (!is_string($field) || !is_array($codes)) {
                    continue;
                }
                foreach ($codes as $code => $count) {
                    if (is_string($code) && preg_match('/^[a-z_]{1,60}\z/', $code) === 1) {
                        $total[$field][$code] = ($total[$field][$code] ?? 0) + max(0, (int)$count);
                    }
                }
            }
        }

        return $total;
    }

    /**
     * 匯入做完：每個欄位一列摘要，再加固定句。
     *
     * @param array<string, array<string, int>> $total
     * @param list<string>                       $fixed
     */
    public static function flush(int $jobId, array $total, array $fixed = []): void
    {
        $repo = new ErrorRepository();
        foreach ($total as $field => $codes) {
            $repo->record($jobId, self::ENTITY, '', YSCwciMigrationFields::summary((string)$field, $codes), ['field' => (string)$field, 'counts' => $codes]);
        }
        foreach ($fixed as $sentence) {
            $repo->record($jobId, self::ENTITY, '', $sentence, []);
        }
    }
}
