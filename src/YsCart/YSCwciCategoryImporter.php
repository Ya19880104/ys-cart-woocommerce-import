<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\MapRepository;
use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;

/**
 * 商品分類的匯入（套件的 product_categories.jsonl，在商品之前做；套件裡上層先、子層後）。
 *
 * - 對應：先看匯入自己的對應表（entity category），沒有再用網址代稱找新站的分類，都沒有才建。
 * - 新站本來就有、代稱相同的分類：只記對應、商品掛上去，名稱、說明等一律不動（是店家的分類）。
 * - 匯入建的分類：再匯入時新站改過的欄位不覆蓋（YSCwciFieldGuard::CATEGORY），報告列出。
 * - 之前匯入過、店家在新站刪掉（停用）的分類不建回來，報告列出；掛在它下面的商品也不掛。
 * - 網址代稱照舊站存的寫法（sanitize_title 的小寫 %xx 編碼）：不是這種寫法、太長、或被新站刪掉的分類占用，就不建，報告列出
 *   （核心建分類遇到重複代稱會自己加 -1，舊網址就轉不到）。建好讀回代稱，被改了也列出。
 * - 上層沒有匯入（被拒、刪掉）：掛在最近一個有匯入的上層，都沒有就放最上層，報告列出。
 * - 說明照新站分類後台的存法存成純文字；搜尋標題含 Rank Math 變數（%sitename% 這類）或超過 70 字的不匯，報告列出。
 * - 分類不算進工作的處理筆數與成功筆數（工作摘要的數字是商品與規格）；寫不進去的列進報告。
 */
final class YSCwciCategoryImporter
{
    private const MODEL = '\YangSheep\Ecommerce\Models\YSCategory';

    public const ENTITY = 'category';
    public const FILE = 'product_categories.jsonl';
    /** 套件的 manifest files 裡分類檔的鍵（JobRunner::finalizeExport()）。 */
    public const MANIFEST_KEY = 'product_categories';

    public const NOT_IN_PACKAGE = 'categories_not_in_package';
    public const DELETED = 'category_deleted_on_site';
    public const SLUG_REFUSED = 'category_slug_refused';
    public const SLUG_CHANGED = 'category_slug_changed';
    public const PARENT_MISSING = 'category_parent_missing';
    public const SEO_SKIPPED = 'category_seo_skipped';
    public const FAILED = 'category_import_failed';
    public const KEPT = 'category_fields_kept';

    private const SLUG_MAX = 255;
    private const NAME_MAX = 255;
    private const IMAGE_MAX = 500;
    private const SEO_TITLE_MAX = 70;

    /** 欄位紀錄的名稱 => 新站分類表的欄位。 */
    private const COLUMNS = [
        'cat_name' => 'name', 'cat_description' => 'description', 'cat_image' => 'image_url', 'cat_sort' => 'sort_order',
        'cat_parent' => 'parent_id', 'cat_seo_title' => 'seo_title', 'cat_seo_description' => 'seo_description',
    ];

    public function __construct(private ?YSCwciFieldReport $fields)
    {
    }

    public static function available(): bool
    {
        return class_exists(self::MODEL);
    }

    /** 一列分類。寫不進去不丟例外（列進報告）；核心回「不確定有沒有寫進去」照樣往上丟，整個工作停下來核對。 */
    public function import(int $jobId, string $fingerprint, array $row, bool $sideload, string $mode): void
    {
        $sourceId = is_scalar($row['source_id'] ?? null) ? (string)$row['source_id'] : '';
        if ($sourceId === '' || !self::available()) {
            return;
        }
        $name = self::name($row);
        $label = self::label($row);
        $model = self::MODEL;
        $maps = new MapRepository();
        $map = $maps->findLegacy($fingerprint, self::ENTITY, $sourceId);
        if ($map !== null) {
            $current = $model::find((int)$map->target_id);
            if ($current === null || (int)($current->is_active ?? 0) !== 1) {
                $this->fields?->listId(self::DELETED, $label);
                return;
            }
            $origin = json_decode((string)($map->extra_json ?? ''), true);
            if ($mode !== 'skip' && is_array($origin) && ($origin['origin'] ?? '') === 'created') {
                $this->update($jobId, $fingerprint, $row, $sourceId, $label, (int)$map->target_id, get_object_vars($current), $sideload);
            }
            return;
        }

        $slug = is_string($row['slug'] ?? null) ? $row['slug'] : '';
        if ($name === '' || !self::slugUsable($slug)) {
            $this->fields?->listId(self::SLUG_REFUSED, $label);
            return;
        }
        $existing = $this->bySlug($slug);
        if ($existing !== null) {
            if ((int)($existing->is_active ?? 0) !== 1) {
                $this->fields?->listId(self::SLUG_REFUSED, $label);
                return;
            }
            $maps->upsert($jobId, $fingerprint, self::ENTITY, $sourceId, (int)$existing->id, 'ys_category', ['origin' => 'linked']);
            return;
        }

        $data = $this->data($jobId, $fingerprint, $row, $label, $sideload);
        $id = $model::create(self::columns($data) + ['slug' => $slug, 'is_active' => 1]);
        if (!is_int($id) || $id < 1) {
            $this->fields?->listId(self::FAILED, $label);
            return;
        }
        $created = $model::find($id);
        if ($created !== null && (string)($created->slug ?? '') !== $slug) {
            $this->fields?->listId(self::SLUG_CHANGED, $label);
        }
        $maps->upsert($jobId, $fingerprint, self::ENTITY, $sourceId, $id, 'ys_category', ['origin' => 'created']);
        $this->record($jobId, $fingerprint, $sourceId, $id, YSCwciFieldGuard::after($data, [], null));
    }

    /** 報告清單裡的一個分類：名稱與舊站編號。 */
    public static function label(array $row): string
    {
        return sprintf('「%s」（舊站 %s）', self::name($row), is_scalar($row['source_id'] ?? null) ? (string)$row['source_id'] : '');
    }

    /** 一個舊站分類在新站的編號：有匯入、新站還在（啟用）才回，否則 0。 */
    public static function mappedId(string $fingerprint, string $sourceId): int
    {
        if (!self::available() || $sourceId === '') {
            return 0;
        }
        $model = self::MODEL;
        $map = (new MapRepository())->findLegacy($fingerprint, self::ENTITY, $sourceId);
        $category = $map === null ? null : $model::find((int)$map->target_id);

        return $category !== null && (int)($category->is_active ?? 0) === 1 ? (int)$category->id : 0;
    }

    /**
     * 套件裡的分類（舊站編號）換成新站的分類編號：有匯入、新站還在（啟用）的才算；再加上它們在新站的所有上層
     * （新站分類頁只列直接掛的商品，舊站上層分類頁看得到子分類的商品）。遞增、不重複。
     *
     * @param list<mixed> $sourceIds
     * @return list<int>
     */
    public static function productCategoryIds(string $fingerprint, array $sourceIds): array
    {
        if (!self::available()) {
            return [];
        }
        $model = self::MODEL;
        $maps = new MapRepository();
        $ids = [];
        $seen = [];
        foreach ($sourceIds as $sourceId) {
            $map = is_scalar($sourceId) && (string)$sourceId !== '' ? $maps->findLegacy($fingerprint, self::ENTITY, (string)$sourceId) : null;
            $category = $map === null ? null : $model::find((int)$map->target_id);
            // 店家在新站刪掉（停用）的分類不掛，它的上層照掛（刪分類只拿掉那一層，商品原本也在上層）。
            for ($hops = 0; $category !== null && !isset($seen[(int)$category->id]) && $hops < 100; $hops++) {
                $seen[(int)$category->id] = true;
                if ((int)($category->is_active ?? 0) === 1) {
                    $ids[(int)$category->id] = (int)$category->id;
                }
                $parent = (int)($category->parent_id ?? 0);
                $category = $parent > 0 ? $model::find($parent) : null;
            }
        }
        sort($ids, SORT_NUMERIC);

        return array_values($ids);
    }

    /** 匯入建的分類再匯入：新站改過的欄位不覆蓋（寫之前記這次要寫的，寫好記寫了的）。 */
    private function update(int $jobId, string $fingerprint, array $row, string $sourceId, string $label, int $id, array $current, bool $sideload): void
    {
        $data = $this->data($jobId, $fingerprint, $row, $label, $sideload);
        $now = [];
        foreach (self::COLUMNS as $field => $column) {
            $now[$field] = $current[$column] ?? null;
        }
        $guard = YSCwciFieldGuard::read($fingerprint, YSCwciFieldGuard::CATEGORY, $sourceId);
        $kept = YSCwciFieldGuard::kept($data, $guard, $now);
        if ($kept !== []) {
            $this->fields?->listId(self::KEPT, $label . '：' . YSCwciFieldGuard::labels($kept));
        }
        $this->record($jobId, $fingerprint, $sourceId, $id, YSCwciFieldGuard::pending($data, $kept, $guard, $now));
        $send = self::columns(array_diff_key($data, array_flip($kept)));
        $model = self::MODEL;
        if ($send !== [] && $model::update($id, $send) !== true) {
            $this->fields?->listId(self::FAILED, $label);
            return;
        }
        $this->record($jobId, $fingerprint, $sourceId, $id, YSCwciFieldGuard::after($data, $kept, $guard));
    }

    /**
     * 要寫的欄位（用紀錄的名稱）。上層換成新站的分類編號；圖片落地到新站媒體庫；搜尋標題、說明不能用的不帶。
     *
     * @return array<string, mixed>
     */
    private function data(int $jobId, string $fingerprint, array $row, string $label, bool $sideload): array
    {
        $image = is_string($row['image_url'] ?? null) ? trim($row['image_url']) : '';
        if ($image !== '' && $sideload) {
            $image = (new MediaSideloader())->resolveUrl($jobId, $fingerprint, $image);
        }
        $image = function_exists('esc_url_raw') ? (string)esc_url_raw($image) : $image;
        $data = [
            'cat_name' => self::name($row),
            'cat_description' => self::plain(is_string($row['description'] ?? null) ? $row['description'] : ''),
            'cat_image' => strlen($image) <= self::IMAGE_MAX ? $image : '',
            'cat_sort' => max(0, is_numeric($row['sort_order'] ?? null) ? (int)$row['sort_order'] : 0),
            'cat_parent' => $this->parent($fingerprint, $row, $label),
        ];
        $title = is_string($row['seo_title'] ?? null) ? sanitize_text_field(html_entity_decode($row['seo_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        $description = self::plain(is_string($row['seo_description'] ?? null) ? $row['seo_description'] : '');
        $skip = false;
        if ($title !== '' && !self::hasVariable($title) && mb_strlen($title) <= self::SEO_TITLE_MAX) {
            $data['cat_seo_title'] = $title;
        } elseif ($title !== '') {
            $skip = true;
        }
        if ($description !== '' && !self::hasVariable($description)) {
            $data['cat_seo_description'] = $description;
        } elseif ($description !== '') {
            $skip = true;
        }
        if ($skip) {
            $this->fields?->listId(self::SEO_SKIPPED, $label);
        }

        return $data;
    }

    /** 上層：照套件的上層清單（近的在前）找第一個有匯入、新站還在的；舊站有上層卻沒找到第一個，報告列出。 */
    private function parent(string $fingerprint, array $row, string $label): ?int
    {
        $ancestors = is_array($row['ancestors'] ?? null) ? array_values($row['ancestors']) : [];
        $parent = is_scalar($row['parent_source_id'] ?? null) ? (string)$row['parent_source_id'] : '';
        if ($parent !== '' && ($ancestors[0] ?? null) !== $parent) {
            array_unshift($ancestors, $parent);
        }
        foreach ($ancestors as $k => $sourceId) {
            $id = is_scalar($sourceId) ? self::mappedId($fingerprint, (string)$sourceId) : 0;
            if ($id > 0) {
                if ($k > 0) {
                    $this->fields?->listId(self::PARENT_MISSING, $label);
                }
                return $id;
            }
        }
        if ($ancestors !== []) {
            $this->fields?->listId(self::PARENT_MISSING, $label);
        }

        return null;
    }

    /** 新站代稱相同的分類（含停用的）；讀取出錯丟例外。 */
    private function bySlug(string $slug): ?object
    {
        global $wpdb;
        $model = self::MODEL;
        $table = $model::table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, is_active FROM {$table} WHERE slug = %s LIMIT 1", $slug)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由核心組成。
        if ((string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('current_row_read_failed');
        }

        return is_object($row) ? $row : null;
    }

    private function record(int $jobId, string $fingerprint, string $sourceId, int $id, array $extra): void
    {
        try {
            YSCwciFieldGuard::write($jobId, $fingerprint, YSCwciFieldGuard::CATEGORY, $sourceId, $id, $extra);
        } catch (\Throwable $e) {
            unset($e);
            $this->fields?->add(YSCwciFieldGuard::CATEGORY, 'record_failed');
        }
    }

    /** @return array<string, mixed> 新站分類表的欄位 */
    private static function columns(array $data): array
    {
        $out = [];
        foreach ($data as $field => $value) {
            if (isset(self::COLUMNS[$field])) {
                $out[self::COLUMNS[$field]] = in_array($field, ['cat_seo_title', 'cat_seo_description'], true) && $value === '' ? null : $value;
            }
        }

        return $out;
    }

    /** 名稱：舊站存的是轉過 HTML 實體的字，解一次再照新站後台整理。 */
    private static function name(array $row): string
    {
        $name = is_string($row['name'] ?? null) ? html_entity_decode($row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        $name = function_exists('sanitize_text_field') ? (string)sanitize_text_field($name) : trim(strip_tags($name));

        return mb_substr($name, 0, self::NAME_MAX);
    }

    /** 說明：新站分類後台存純文字（sanitize_textarea_field）；舊站的 HTML 先去掉、實體解一次。 */
    private static function plain(string $text): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return function_exists('sanitize_textarea_field') ? trim((string)sanitize_textarea_field($text)) : trim(strip_tags($text));
    }

    private static function slugUsable(string $slug): bool
    {
        return $slug !== '' && strlen($slug) <= self::SLUG_MAX && function_exists('sanitize_title') && sanitize_title($slug) === $slug;
    }

    private static function hasVariable(string $text): bool
    {
        return preg_match('/%[a-z_]+(\([^)]*\))?%/i', $text) === 1;
    }
}
