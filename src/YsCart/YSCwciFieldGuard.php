<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\MapRepository;

/**
 * 商品與規格再匯入（「覆蓋已匯入」）時，新站改過的欄位不覆蓋。
 *
 * 每次寫入，把寫進去的每個欄位整理成同一種寫法後算雜湊，記在匯入自己的對應表（entity product_fields／variant_fields，
 * extra 只放雜湊、不放內容）。下次匯入時新站現在的值整理後還等於紀錄：新站沒改過，照舊站寫；不等於：新站改過，
 * 保留新站的值、報告列出商品與欄位名。保留的欄位紀錄留原本那次匯入的雜湊，下下次也照樣保留。
 *
 * - 庫存、規格的顯示名稱（跟著規格選項）、所屬商品、時間不比對，一律照舊站寫（ALWAYS）。
 * - 啟用狀態：新站後台存規格一律寫成啟用，所以只有新站停用才算改過（kept()）。
 * - 原價、特價一起看：其中一個新站改過，兩個都保留（PAIRED）。
 * - 多規格與訂閱商品的規格選項（商品的規格屬性列：名稱、選項、顯示方式、順序）記在 axes（見 axisRows()）。
 * - 寫入前先記「這次要寫的」（pending）：核心寫好、紀錄還沒寫就中斷時，下次看到的是匯入自己寫的值，不算新站改過。
 *   再下一次寫入前，新站現在的值還等於上一次的 pending，就先記成匯入寫的（連續兩次沒寫完也不會誤判）。
 * - 規格紀錄另記所屬的 YS 商品（product）：規格列不在、紀錄記的商品就是現在的母商品，才是店家在新站刪掉的（deletedOnSite()）。
 * - 整理規則照新站後台存檔的整理（canon()），單純按一次儲存不算改過：空值與 0 視為相同（重量、尺寸、價格）；
 *   價格照新站幣別的小數位數（台幣整數）；商品介紹、簡短描述過核心的同一套 HTML 清理；網址、相簿照核心的整理；
 *   規格選項不分編碼寫法；換行符號統一。
 */
final class YSCwciFieldGuard
{
    public const PRODUCT = 'product_fields';
    public const VARIANT = 'variant_fields';
    /** 0.9.0：匯入建的分類（YSCwciCategoryImporter），欄位名用 cat_ 開頭，整理規則照新站分類後台存檔。 */
    public const CATEGORY = 'category_fields';

    private const ALWAYS = ['stock_qty', 'label', 'product_id', 'updated_at', 'created_at'];
    private const AMOUNTS = ['price', 'sale_price'];
    /** 一起保留的欄位：只保留新站的原價、照舊站寫特價（或反過來），特價可能高過原價。 */
    private const PAIRED = ['price', 'sale_price'];
    private const DISPLAY_TYPES = ['swatch', 'pill', 'dropdown', 'image'];
    private const DECIMALS = ['weight', 'length', 'width', 'height'];
    private const INTS = ['is_virtual', 'download_limit', 'download_expiry_days', 'billing_interval', 'trial_days', 'requires_shipping_override', 'has_digital_override', 'is_active'];

    private const LABELS = [
        'title' => '名稱', 'slug' => '網址代稱', 'type' => '類型', 'status' => '狀態', 'short_description' => '簡短描述', 'description' => '介紹',
        'sku' => '貨號', 'price' => '價格', 'sale_price' => '特價', 'image_url' => '主圖', 'gallery_urls' => '相簿', 'is_virtual' => '虛擬',
        'download_limit' => '下載次數', 'download_expiry_days' => '下載期限', 'access_type' => '存取方式', 'weight' => '重量', 'length' => '長',
        'width' => '寬', 'height' => '高', 'billing_period' => '週期', 'billing_interval' => '間隔', 'trial_days' => '試用', 'attributes' => '選項',
        'requires_shipping_override' => '運送', 'has_digital_override' => '數位內容', 'is_active' => '啟用狀態', 'axes' => '規格選項',
        'category_ids' => '分類', 'sort_order' => '排序', 'cat_name' => '名稱', 'cat_description' => '說明', 'cat_image' => '圖片', 'cat_sort' => '排序', 'cat_parent' => '上層分類',
        'cat_seo_title' => '搜尋標題', 'cat_seo_description' => '搜尋說明',
    ];

    /** 一個欄位整理後的雜湊（前 20 碼）。 */
    public static function hash(string $field, mixed $value): string
    {
        return substr(sha1($field . "\0" . self::canon($field, $value)), 0, 20);
    }

    /**
     * 要比對的欄位 → 雜湊（ALWAYS 不算）。
     *
     * @return array<string, string>
     */
    public static function hashes(array $data): array
    {
        $out = [];
        foreach ($data as $field => $value) {
            if (is_string($field) && !in_array($field, self::ALWAYS, true)) {
                $out[$field] = self::hash($field, $value);
            }
        }

        return $out;
    }

    /**
     * 新站改過、這次要保留的欄位。沒有紀錄（這一版之前匯入的）或讀不到新站那一列時都照舊站寫，回空陣列。
     * 紀錄裡沒有的欄位、新站那一列沒有的欄位也照舊站寫。
     *
     * @return list<string>
     */
    public static function kept(array $data, ?array $record, ?array $current): array
    {
        if ($record === null || $current === null) {
            return [];
        }
        $kept = [];
        foreach (self::hashes($data) as $field => $unused) {
            $known = array_filter([$record['fields'][$field] ?? null, $record['pending'][$field] ?? null], 'is_string');
            if ($known === [] || !array_key_exists($field, $current) || self::seen($field, $current[$field], $known, $data)) {
                continue;
            }
            if ($field === 'is_active' && (int)$current[$field] === 1) {
                continue;
            }
            $kept[] = $field;
        }
        if (array_intersect($kept, self::PAIRED) !== []) {
            $kept = array_values(array_filter(array_keys(self::hashes($data)), static fn (string $f): bool => in_array($f, $kept, true) || in_array($f, self::PAIRED, true)));
        }

        return $kept;
    }

    /**
     * 寫入前的紀錄：原本的紀錄，加上這次要寫的（保留的欄位不算）。上一次記的 pending 裡，新站現在還是那個值的
     * （上一次核心其實寫進去了）先記進 fields，這一次的 pending 才換掉上一次的。
     */
    public static function pending(array $data, array $kept, ?array $record, ?array $current = null): array
    {
        $fields = self::fields($record);
        foreach (is_array($record['pending'] ?? null) ? $record['pending'] : [] as $field => $hash) {
            if (is_string($field) && is_string($hash) && is_array($current) && array_key_exists($field, $current) && self::seen($field, $current[$field], [$hash], $data)) {
                $fields[$field] = $hash;
            }
        }

        return ['v' => 1, 'fields' => $fields, 'pending' => array_diff_key(self::hashes($data), array_flip($kept))];
    }

    /**
     * 寫入後的紀錄：寫了的欄位記這次寫的，保留的欄位留原本那次匯入的。規格另記所屬的 YS 商品（資料沒帶就留紀錄原本的）。
     */
    public static function after(array $data, array $kept, ?array $record): array
    {
        $out = ['v' => 1, 'fields' => array_replace(self::fields($record), array_diff_key(self::hashes($data), array_flip($kept)))];
        $product = isset($data['product_id']) ? (int)$data['product_id'] : (int)($record['product'] ?? 0);

        return $product > 0 ? $out + ['product' => $product] : $out;
    }

    /**
     * 對應表有、新站那一列卻不在的規格，是不是店家在新站刪掉的：紀錄（這一版起匯入時跟規格一起寫）記的商品就是現在的母商品。
     * 沒有紀錄（這一版之前匯入的）或母商品換了（整個商品刪掉後重建）都不算，照舊重建。
     */
    public static function deletedOnSite(?array $record, int $productId): bool
    {
        return $record !== null && $productId > 0 && (int)($record['product'] ?? 0) === $productId;
    }

    /**
     * 規格選項保留時，舊站這次有、新站現在沒有的選項（屬性名稱＋選項）：有就回 true（報告另列，請店家在新站自己加）。
     */
    public static function newOptions(mixed $written, mixed $current): bool
    {
        $have = [];
        foreach (self::axisRows($current) as [$name, , $entries]) {
            foreach ($entries as $entry) {
                $have[$name . "\0" . $entry[0]] = true;
            }
        }
        foreach (self::axisRows($written) as [$name, , $entries]) {
            foreach ($entries as $entry) {
                if (!isset($have[$name . "\0" . $entry[0]])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 對應表裡的紀錄；沒有或讀不懂回 null。 */
    public static function read(string $fingerprint, string $entity, string $sourceId): ?array
    {
        $row = (new MapRepository())->findLegacy($fingerprint, $entity, $sourceId);
        $extra = is_object($row) ? json_decode((string)($row->extra_json ?? ''), true) : null;

        return is_array($extra) && is_array($extra['fields'] ?? null) ? $extra : null;
    }

    public static function write(int $jobId, string $fingerprint, string $entity, string $sourceId, int $targetId, array $extra): void
    {
        $type = match ($entity) {
            self::PRODUCT => 'ys_product',
            self::CATEGORY => 'ys_category',
            default => 'ys_variant',
        };
        (new MapRepository())->upsert($jobId, $fingerprint, $entity, $sourceId, $targetId, $type, $extra);
    }

    /** 報告用的欄位名（不寫內容）；太長時只列前幾個，加「等 N 欄」。 */
    public static function labels(array $fields): string
    {
        $names = array_map(static fn (string $f): string => self::LABELS[$f] ?? $f, $fields);
        $text = implode('、', $names);
        for ($n = count($names) - 1; mb_strlen($text) > 60 && $n > 0; $n--) {
            $text = implode('、', array_slice($names, 0, $n)) . sprintf('等 %d 欄', count($names));
        }

        return $text;
    }

    /** @return array<string, string> */
    private static function fields(?array $record): array
    {
        return is_array($record['fields'] ?? null) ? array_filter($record['fields'], 'is_string') : [];
    }

    /**
     * 新站現在的值是不是紀錄裡的其中一個雜湊（就是匯入寫的那個值）。
     * 0.9.0 寫的紀錄另照當時的整理再比一次，升級後第一次覆蓋匯入才不會誤判：規格選項當時照鍵的順序算，所以照新站讀回的順序
     * 與這次匯出的順序各算一次（MySQL 8 的 JSON 欄位會重排鍵）；試用天數當時把空值算成空字串。
     *
     * @param list<string> $known
     */
    private static function seen(string $field, mixed $value, array $known, array $data): bool
    {
        $canons = [self::canon($field, $value)];
        if ($field === 'attributes') {
            $now = self::attributeMap($value);
            $order = array_intersect_key(array_flip(array_map('strval', array_keys(self::attributeMap($data[$field] ?? null)))), $now);
            $canons[] = (string)json_encode($now, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $canons[] = (string)json_encode(array_replace($order, $now), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif ($field === 'trial_days' && $canons[0] === '0') {
            $canons[] = '';
        }
        foreach (array_unique($canons) as $canon) {
            if (in_array(substr(sha1($field . "\0" . $canon), 0, 20), $known, true)) {
                return true;
            }
        }

        return false;
    }

    private static function canon(string $field, mixed $value): string
    {
        if (in_array($field, self::AMOUNTS, true)) {
            return self::amount($value);
        }
        if (in_array($field, self::DECIMALS, true)) {
            return number_format(is_numeric($value) ? (float)$value : 0.0, 2, '.', '');
        }
        if ($field === 'trial_days') {
            // 沒有試用：匯入寫 0，新站可能存成空值，兩個相同。
            return is_numeric($value) ? (string)(int)$value : '0';
        }
        if (in_array($field, self::INTS, true)) {
            return is_numeric($value) ? (string)(int)$value : '';
        }
        if ($field === 'attributes') {
            // 選項不分鍵的順序：MySQL 8 的 JSON 欄位存檔時會重排鍵（MariaDB 照原順序）。
            $clean = self::attributeMap($value);
            ksort($clean, SORT_STRING);

            return (string)json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($field === 'axes') {
            return (string)json_encode(self::axisRows($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($field === 'category_ids') {
            // 商品掛的分類：新站存成遞增、不重複的編號（JSON 字串），匯入送陣列；順序與重複不算改過。
            $list = is_string($value) ? json_decode($value, true) : $value;
            $ids = array_values(array_unique(array_filter(array_map('intval', is_array($list) ? array_values($list) : []), static fn (int $id): bool => $id > 0)));
            sort($ids, SORT_NUMERIC);

            return (string)json_encode($ids);
        }
        if ($field === 'cat_sort' || $field === 'sort_order') {
            return is_numeric($value) ? (string)max(0, (int)$value) : '0';
        }
        if ($field === 'cat_parent') {
            // 最上層新站存 NULL：0、空值、NULL 視為相同。
            return is_numeric($value) && (int)$value > 0 ? (string)(int)$value : '';
        }
        if ($field === 'gallery_urls') {
            $list = is_string($value) ? json_decode($value, true) : $value;
            $urls = array_map(static fn (mixed $u): string => is_scalar($u) ? self::text('image_url', (string)$u) : '', is_array($list) ? array_values($list) : []);

            return (string)json_encode(array_values(array_filter($urls, static fn (string $u): bool => $u !== '')), JSON_UNESCAPED_SLASHES);
        }

        return self::text($field, is_scalar($value) ? (string)$value : '');
    }

    /**
     * 規格選項整理成 [名稱, 顯示方式, [[選項, 顏色或圖片]…]] 的清單，照新站後台存規格屬性的整理（單純按一次儲存不算改過）：
     * 列照原來的順序（排序值後台存檔會重編）；名稱與選項去掉 HTML 與前後空白；後台的選項欄位用逗號串起來再拆開，
     * 所以選項裡的逗號拆成兩個、空的（含「0」）不算；名稱或選項是空的那一列後台不存；顯示方式不認得的當文字按鈕；
     * 色票帶顏色、圖片帶網址，文字按鈕與下拉選單不帶。列可以是匯入送出的（選項是陣列）或新站讀回的（選項是 JSON 字串）。
     *
     * @return list<array{0: string, 1: string, 2: list<list<string>>}>
     */
    private static function axisRows(mixed $value): array
    {
        $rows = is_string($value) ? json_decode($value, true) : $value;
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $row = is_object($row) ? get_object_vars($row) : $row;
            if (!is_array($row)) {
                continue;
            }
            $type = in_array($row['display_type'] ?? null, self::DISPLAY_TYPES, true) ? (string)$row['display_type'] : 'pill';
            $values = $row['attribute_values'] ?? [];
            $values = is_string($values) ? json_decode($values, true) : $values;
            $entries = [];
            foreach (is_array($values) ? $values : [] as $value) {
                $label = is_array($value) ? ($value['value'] ?? '') : $value;
                $extra = match ($type) {
                    'swatch' => is_array($value) && is_scalar($value['color'] ?? null) ? strtolower(trim((string)$value['color'])) : '',
                    'image' => is_array($value) && is_scalar($value['image_url'] ?? $value['image'] ?? null) ? self::text('image_url', (string)($value['image_url'] ?? $value['image'])) : '',
                    default => null,
                };
                foreach (array_filter(array_map('trim', explode(',', self::text('title', is_scalar($label) ? (string)$label : '')))) as $part) {
                    $entries[] = $extra === null ? [$part] : [$part, $extra];
                }
            }
            $name = self::text('title', is_scalar($row['attribute_name'] ?? null) ? (string)$row['attribute_name'] : '');
            if ($name !== '' && $entries !== []) {
                $out[] = [$name, $type, $entries];
            }
        }

        return $out;
    }

    /**
     * 規格的選項（名稱 → 值），照原來的順序；名稱與值照新站後台的整理。可以是陣列或 JSON 字串。
     *
     * @return array<string, string>
     */
    private static function attributeMap(mixed $value): array
    {
        $list = is_string($value) ? json_decode($value, true) : $value;
        $clean = [];
        foreach (is_array($list) ? $list : [] as $key => $option) {
            $clean[self::text('title', (string)$key)] = is_scalar($option) ? self::text('title', (string)$option) : '';
        }

        return $clean;
    }

    /** 文字欄位：照新站後台存檔用的整理（核心有就用核心的），換行統一、去掉前後空白。 */
    private static function text(string $field, string $value): string
    {
        $value = str_replace("\r\n", "\n", $value);
        $kses = '\YangSheep\Ecommerce\Services\ProductContent\YSProductDescriptionKses';
        $media = '\YangSheep\Ecommerce\Services\ProductContent\YSProductGalleryMedia';
        $value = match (true) {
            $field === 'description' && is_callable([$kses, 'sanitize']) => (string)$kses::sanitize($value),
            $field === 'short_description' && is_callable([$kses, 'sanitize_typed_short']) => (string)$kses::sanitize_typed_short($value),
            $field === 'image_url' && is_callable([$media, 'normalize_entry']) => (string)$media::normalize_entry($value),
            $field === 'image_url' && function_exists('esc_url_raw') => (string)esc_url_raw($value),
            $field === 'slug' && function_exists('sanitize_title') => (string)sanitize_title($value),
            in_array($field, ['title', 'sku', 'cat_name', 'cat_seo_title'], true) && function_exists('sanitize_text_field') => (string)sanitize_text_field($value),
            in_array($field, ['cat_description', 'cat_seo_description'], true) && function_exists('sanitize_textarea_field') => (string)sanitize_textarea_field($value),
            $field === 'cat_image' && function_exists('esc_url_raw') => (string)esc_url_raw($value),
            default => $value,
        };

        return trim($value);
    }

    /** 價格：新站後台存檔的整理（幣別沒有小數就四捨五入成整數，有小數就照位數捨去）；讀不到幣別設定用兩位。 */
    private static function amount(mixed $value): string
    {
        $helper = '\YangSheep\Ecommerce\Utils\YSPriceHelper';
        try {
            $places = is_callable([$helper, 'input_decimals']) ? max(0, (int)$helper::input_decimals()) : 2;
        } catch (\Throwable $e) {
            unset($e);
            $places = 2;
        }
        $number = is_numeric($value) ? abs((float)$value) : 0.0;
        $number = $places === 0 ? round($number) : floor($number * 10 ** $places + 1e-6) / 10 ** $places;

        return number_format($number, $places, '.', '');
    }
}
