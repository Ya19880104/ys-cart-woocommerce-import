<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

/**
 * 商品屬性與規格屬性的匯出寫法。
 *
 * 共用屬性（pa_ 開頭）：標題寫屬性名稱（wc_attribute_label），選項與規格的值都寫選項名稱；另帶 taxonomy、option_slugs
 * （規格帶 attribute_slugs）留底。同一個屬性裡名稱一樣、代稱不同的選項，第二個起寫成「名稱（代稱）」；同一個商品兩個屬性
 * 的名稱一樣時，第二個起寫成「名稱（2）」。改過的寫進商品列的 renamed_options。自訂屬性照舊。
 *
 * 「任何」（規格沒指定某一項，Woo 存空字串）：新站的規格要每一項都有值才選得到，所以照那一項的選項拆成一個選項一個規格。
 * 其他規格已經指定的組合不重複建：啟用的規格先拿（明確指定的先，「任何」照 Woo 的順序），停用的（private）只拿剩下的；
 * 輸出照 Woo 的順序。Woo 前台是照排序找第一個對得上的，「任何」排在明確規格前面時舊站賣的是「任何」那一個，這裡給明確的那一個。
 * 拆出來的每一個編號都是「原編號|選項組合的雜湊 16 碼」（舊站選項換順序、多一個明確規格也還是同一個編號），expanded_from 記原編號，SKU 放 source_sku（SKU 不能重複，匯入只給接手原編號的那一個）。
 * 拆成兩個以上、又是共用一個庫存的（規格自己或母商品管庫存）標 shared_stock。
 * 一個規格要拆超過 EXPAND_MAX 個、或那一項沒有選項，就不拆，照原樣寫並標 expand_skipped，expand_reason 寫 too_many 或 no_options。
 *
 * 屬性的鍵：Woo 規格存的是 sanitize_title(屬性名稱)（共用屬性是 pa_ 加代稱，中文代稱會編碼成 pa_%e9…），兩種屬性都照這個找。
 */
final class YSCwciAttributeExport
{
    public const EXPAND_MAX = 100;

    /**
     * 商品列的屬性。
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, array{name: string, taxonomy: string, values: array<string, string>, order: list<string>}>, 2: list<string>}
     *   [attributes, 規格用的對照（Woo 規格屬性的鍵 => 名稱、值 => 寫出去的名稱、選項順序）, renamed_options]
     */
    public static function product($product): array
    {
        $attributes = [];
        $axes = [];
        $renamed = [];
        $labels = [];
        foreach ($product->get_attributes() as $attribute) {
            $taxonomy = $attribute->is_taxonomy() ? (string)$attribute->get_name() : '';
            $name = (string)$attribute->get_name();
            $values = [];
            $slugs = [];
            if ($taxonomy !== '') {
                $label = function_exists('wc_attribute_label') ? (string)wc_attribute_label($taxonomy, $product) : '';
                $name = trim($label) !== '' ? $label : $taxonomy;
                $terms = function_exists('wc_get_product_terms') ? wc_get_product_terms($product->get_id(), $taxonomy, ['fields' => 'all']) : [];
                $seen = [];
                foreach (is_array($terms) ? $terms : [] as $term) {
                    $slug = (string)($term->slug ?? '');
                    $option = (string)($term->name ?? '');
                    if (isset($seen[$option])) {
                        $renamed[] = sprintf('%s：%s → %s（%s）', $name, $option, $option, rawurldecode($slug));
                        $option = sprintf('%s（%s）', $option, rawurldecode($slug));
                    }
                    $seen[$option] = true;
                    $values[$slug] = $option;
                    $slugs[] = $slug;
                }
            } else {
                foreach ((array)$attribute->get_options() as $option) {
                    $values[(string)$option] = (string)$option;
                }
            }
            $count = ($labels[$name] ?? 0) + 1;
            $labels[$name] = $count;
            if ($count > 1) {
                $renamed[] = sprintf('%s → %s（%d）', $name, $name, $count);
                $name = sprintf('%s（%d）', $name, $count);
            }
            $row = [
                'name' => $name,
                'visible' => $attribute->get_visible(),
                'variation' => $attribute->get_variation(),
                'options' => array_values($values),
            ];
            if ($taxonomy !== '') {
                $row += ['taxonomy' => $taxonomy, 'option_slugs' => $slugs];
            }
            $attributes[] = $row;
            if ($attribute->get_variation()) {
                $key = function_exists('sanitize_title') ? sanitize_title((string)$attribute->get_name()) : (string)$attribute->get_name();
                $axes[$key] = ['name' => $name, 'taxonomy' => $taxonomy, 'values' => $values, 'order' => array_map('strval', array_keys($values))];
            }
        }

        return [$attributes, $axes, $renamed];
    }

    /**
     * 規格列的屬性，「任何」拆開。$variations 照 Woo 的順序（get_children()），每個是
     * ['id' => 規格編號, 'attributes' => get_attributes(), 'shared' => 是否共用庫存, 'active' => 舊站是否啟用（沒給當啟用）]。
     *
     * @param list<array{id: string, attributes: array<string, mixed>, shared: bool, active?: bool}> $variations
     * @return list<array{id: string, source_id: string, attributes: array<string, string>, attribute_slugs: array<string, string>, expanded_from: string, shared_stock: bool, expand_skipped: bool, expand_reason: string}>
     */
    public static function variations(array $variations, array $axes): array
    {
        $claimed = [];
        $picked = [];
        $skipped = [];
        // 啟用的先拿組合，停用的只拿剩下的；同一邊明確指定的先占，「任何」再照 Woo 的順序拿。
        foreach ([true, false] as $active) {
            $mine = array_filter($variations, static fn (array $v): bool => ($v['active'] ?? true) === $active);
            foreach ($mine as $variation) {
                $values = self::values($variation['attributes'], $axes);
                if (!in_array('', $values, true)) {
                    $claimed[implode("\0", $values)] = true;
                }
            }
            foreach ($mine as $n => $variation) {
                $values = self::values($variation['attributes'], $axes);
                $any = array_keys(array_filter($values, static fn (string $v): bool => $v === ''));
                if ($any === []) {
                    continue;
                }
                [$combos, $reason] = self::combos($any, $axes);
                if ($reason !== '') {
                    $skipped[$n] = $reason;
                    continue;
                }
                $picked[$n] = [];
                foreach ($combos as $combo) {
                    $full = array_replace($values, $combo);
                    $key = implode("\0", $full);
                    if (isset($claimed[$key])) {
                        continue;
                    }
                    $claimed[$key] = true;
                    $picked[$n][] = [$full, $combo];
                }
            }
        }
        $rows = [];
        foreach ($variations as $n => $variation) {
            $id = (string)$variation['id'];
            if (!isset($picked[$n])) {
                $rows[] = self::row($variation, self::values($variation['attributes'], $axes), $axes, $id, '', false, $skipped[$n] ?? '');
                continue;
            }
            foreach ($picked[$n] as [$full, $combo]) {
                // 拆出來的每一個：規格編號加「|」與這一個選項組合的雜湊（固定 16 碼：舊站選項換順序、多一個明確規格，重新匯出還是同一個編號；
                // 中文屬性名編碼很長也不會超過對應表的長度）。
                $suffix = implode("\0", array_map(static fn ($k, $v): string => $k . '=' . $v, array_keys($combo), $combo));
                $rows[] = self::row($variation, $full, $axes, $id . '|' . substr(sha1($suffix), 0, 16), $id, $variation['shared'] && count($picked[$n]) > 1, '');
            }
        }

        return $rows;
    }

    /**
     * 0.9.1：規格屬性只留還有規格在用的選項（照寫出去的規格列比對，停用的規格也算在用；共用屬性的 option_slugs 一起拿掉）。
     * 有規格列的那一項是空的（「任何」沒拆開）、或這個商品沒有任何規格時，那一項的選項全部照留。說明屬性不動。
     *
     * @param list<array<string, mixed>> $attributes 商品列的屬性
     * @param list<array<string, mixed>> $rows       這個商品寫出去的規格列
     * @return array{0: list<array<string, mixed>>, 1: list<array{name: string, options: list<string>}>} [留下的屬性, 拿掉的選項]
     */
    public static function usedOnly(array $attributes, array $rows): array
    {
        if ($rows === []) {
            return [$attributes, []];
        }
        $unused = [];
        foreach ($attributes as $n => $attribute) {
            if (!is_array($attribute) || !($attribute['variation'] ?? false)) {
                continue;
            }
            $name = (string)($attribute['name'] ?? '');
            $used = [];
            foreach ($rows as $row) {
                $value = $row['attributes'][$name] ?? '';
                if (!is_scalar($value) || (string)$value === '') {
                    continue 2;
                }
                $used[(string)$value] = true;
            }
            $options = array_values(array_map('strval', (array)($attribute['options'] ?? [])));
            $keep = array_keys(array_filter($options, static fn (string $option): bool => isset($used[$option])));
            $dropped = array_values(array_diff_key($options, array_flip($keep)));
            if ($dropped === []) {
                continue;
            }
            $attributes[$n]['options'] = array_values(array_intersect_key($options, array_flip($keep)));
            if (is_array($attribute['option_slugs'] ?? null)) {
                $attributes[$n]['option_slugs'] = array_values(array_intersect_key(array_values($attribute['option_slugs']), array_flip($keep)));
            }
            $unused[] = ['name' => $name, 'options' => $dropped];
        }

        return [$attributes, $unused];
    }

    /**
     * 「任何」那幾項的選項組合（照屬性與選項的順序）；拆不了回 [[], 原因]：組合超過 EXPAND_MAX 個是 too_many，有一項沒有選項是 no_options。
     *
     * @param list<string> $any
     * @return array{0: list<array<string, string>>, 1: string}
     */
    private static function combos(array $any, array $axes): array
    {
        $combos = [[]];
        foreach ($any as $key) {
            $options = $axes[$key]['order'] ?? [];
            if ($options === []) {
                return [[], 'no_options'];
            }
            $next = [];
            foreach ($combos as $combo) {
                foreach ($options as $option) {
                    $next[] = $combo + [$key => (string)$option];
                    if (count($next) > self::EXPAND_MAX) {
                        return [[], 'too_many'];
                    }
                }
            }
            $combos = $next;
        }

        return [$combos, ''];
    }

    /**
     * 這個規格每一項的值（Woo 存的：共用屬性是代稱，自訂屬性是選項字）；沒有的項目當「任何」。
     *
     * @return array<string, string>
     */
    private static function values(array $attributes, array $axes): array
    {
        $values = [];
        foreach ($axes as $key => $unused) {
            $value = $attributes[$key] ?? '';
            $values[(string)$key] = is_scalar($value) ? (string)$value : '';
        }

        return $values;
    }

    private static function row(array $variation, array $values, array $axes, string $sourceId, string $from, bool $shared, string $skipped): array
    {
        $attributes = [];
        $slugs = [];
        foreach ($values as $key => $value) {
            $axis = $axes[$key];
            $attributes[$axis['name']] = $value === '' ? '' : ($axis['values'][$value] ?? ($axis['taxonomy'] !== '' ? rawurldecode($value) : $value));
            if ($axis['taxonomy'] !== '') {
                $slugs[$axis['taxonomy']] = $value;
            }
        }
        foreach ($variation['attributes'] as $key => $value) {
            if (!isset($axes[$key])) {
                $attributes[(string)$key] = is_scalar($value) ? (string)$value : '';
            }
        }

        return ['id' => (string)$variation['id'], 'source_id' => $sourceId, 'attributes' => $attributes, 'attribute_slugs' => $slugs,
            'expanded_from' => $from, 'shared_stock' => $shared, 'expand_skipped' => $skipped !== '', 'expand_reason' => $skipped];
    }
}
