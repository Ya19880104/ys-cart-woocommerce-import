<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

/**
 * 商品分類的匯出（product_categories.jsonl）與商品掛的分類。
 *
 * 每個分類一列：名稱、代稱（照 Woo 存的原樣；另附解碼後的字給人看）、上層、所有上層（近的在前）、說明、圖片網址、排序、
 * 有裝 Rank Math 時的搜尋標題與說明。上層先寫、子層後寫，匯入照順序建。Woo 自己建的「未分類」不搬（見 own()）：不寫這一列，
 * 上層是它的當成沒有上層，商品掛的分類也拿掉它。店家把它改名拿來用的、或把真的分類設成預設的，照常搬。
 */
final class YSCwciCategoryExport
{
    /** @return list<array<string, mixed>> */
    public static function rows(): array
    {
        if (!function_exists('get_terms')) {
            return [];
        }
        $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
        if (!is_array($terms)) {
            return [];
        }
        $default = self::defaultId();
        $byId = [];
        foreach ($terms as $term) {
            if (is_object($term) && (int)($term->term_id ?? 0) > 0) {
                $byId[(int)$term->term_id] = $term;
            }
        }
        $left = array_keys(array_filter($byId, static fn (object $term): bool => self::own($term, $default)));
        $seo = defined('RANK_MATH_VERSION') && function_exists('get_term_meta');
        $rows = [];
        foreach ($byId as $id => $term) {
            if (in_array($id, $left, true)) {
                continue;
            }
            $ancestors = [];
            for ($parent = (int)($term->parent ?? 0), $hops = 0; $parent > 0 && isset($byId[$parent]) && $hops < 100; $parent = (int)($byId[$parent]->parent ?? 0), $hops++) {
                if (!in_array($parent, $left, true)) {
                    $ancestors[] = (string)$parent;
                }
            }
            $slug = (string)($term->slug ?? '');
            $rows[] = [
                'source_id' => (string)$id,
                'name' => (string)($term->name ?? ''),
                'slug' => $slug,
                'slug_text' => rawurldecode($slug),
                'parent_source_id' => $ancestors[0] ?? '',
                'ancestors' => $ancestors,
                'description' => (string)($term->description ?? ''),
                'image_url' => self::image($id),
                'sort_order' => function_exists('get_term_meta') ? (int)get_term_meta($id, 'order', true) : 0,
                'seo_title' => $seo ? (string)get_term_meta($id, 'rank_math_title', true) : '',
                'seo_description' => $seo ? (string)get_term_meta($id, 'rank_math_description', true) : '',
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [count($a['ancestors']), $a['sort_order'], (int)$a['source_id']]
            <=> [count($b['ancestors']), $b['sort_order'], (int)$b['source_id']]);

        return $rows;
    }

    /**
     * 商品掛的分類（舊站編號，不含「未分類」）與 Rank Math 的主要分類（不在掛的分類裡、或沒設是空字串）。
     *
     * @return array{0: list<string>, 1: string}
     */
    public static function product($product): array
    {
        $ids = function_exists('wp_get_post_terms') ? wp_get_post_terms($product->get_id(), 'product_cat', ['fields' => 'ids']) : [];
        $default = self::defaultId();
        $out = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            $term = (int)$id > 0 && function_exists('get_term') ? get_term((int)$id, 'product_cat') : null;
            if ((int)$id > 0 && !(is_object($term) && self::own($term, $default))) {
                $out[] = (string)(int)$id;
            }
        }
        $primary = defined('RANK_MATH_VERSION') ? (string)$product->get_meta('rank_math_primary_product_cat', true) : '';

        return [$out, in_array($primary, $out, true) ? $primary : ''];
    }

    /**
     * Woo 自己建的「未分類」：名稱還是「未分類」或「Uncategorized」，而且是預設分類、或代稱還是 uncategorized（「未分類」）
     * （舊站把別的分類設成預設時，原本那一個還在）。Woo 不能刪預設分類，店家改了名字拿來用的照常搬。
     */
    private static function own(object $term, int $default): bool
    {
        if (function_exists('is_wp_error') && is_wp_error($term)) {
            return false;
        }
        $name = trim((string)($term->name ?? ''));
        $slug = rawurldecode((string)($term->slug ?? ''));

        return in_array($name, ['未分類', 'Uncategorized'], true)
            && ((int)($term->term_id ?? 0) === $default || in_array($slug, ['uncategorized', '未分類'], true));
    }

    /** 舊站的預設分類編號（option default_product_cat；沒有是 0）。 */
    private static function defaultId(): int
    {
        return function_exists('get_option') ? (int)get_option('default_product_cat', 0) : 0;
    }

    private static function image(int $termId): string
    {
        $attachment = function_exists('get_term_meta') ? (int)get_term_meta($termId, 'thumbnail_id', true) : 0;

        return $attachment > 0 && function_exists('wp_get_attachment_url') ? (string)wp_get_attachment_url($attachment) : '';
    }
}
