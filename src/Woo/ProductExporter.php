<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Packages\PackageWriter;
use YangSheep\YsCartWooImport\YsCart\YSCwciPlainName;
use YangSheep\YsCartWooImport\Woo\YSCwciSubscriptionProductTerms as Terms;

final class ProductExporter
{
    public function exportBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        if (!function_exists('wc_get_products')) {
            return ['done' => true, 'message' => 'WooCommerce is not available.'];
        }

        $page = max(1, (int)($cursor['page'] ?? 1));
        $alreadyProcessed = (int)($cursor['processed'] ?? 0);
        $maxTotal = max(0, (int)($options['max_total'] ?? 0));
        if ($maxTotal > 0 && $alreadyProcessed >= $maxTotal) {
            return ['done' => true, 'processed' => 0];
        }

        $limit = max(1, min(100, (int)($limits['max_rows'] ?? 50)));
        if ($maxTotal > 0) {
            $limit = min($limit, $maxTotal - $alreadyProcessed);
        }
        // 0.8.0：代號只收建立工作時伺服器產生的 32 hex，不再用流水號後備。
        $packageId = (string)($options['package_id'] ?? '');
        $statuses = $options['statuses'] ?? YSCwciProductRefs::STATUSES;
        // variable-subscription 與 subscription（WooCommerce Subscriptions）也匯出：YS 端匯成訂閱商品，變體＝方案。
        // 組合商品（bundle）當一般商品匯出，匯入一律寫成草稿（ProductMapper::DRAFT_ONLY_TYPES）。
        $types = $options['types'] ?? Terms::queryTypes();
        $writer = new PackageWriter();
        if ($page === 1 && $alreadyProcessed === 0) {
            $this->reportUnsupported($jobId, (array)$statuses, (array)$types);
            // 分類只在第一批寫一次（上層先、子層後），匯入在商品之前先建。
            foreach (YSCwciCategoryExport::rows() as $category) {
                $writer->appendJsonLine($packageId, 'product_categories.jsonl', $category);
            }
        }
        $products = wc_get_products([
            'limit' => $limit,
            'page' => $page,
            'paginate' => false,
            'orderby' => 'ID',
            'order' => 'ASC',
            'status' => $statuses,
            'type' => $types,
        ]);

        foreach ($products as $product) {
            $variations = [];
            if (Terms::expandsVariations($product)) {
                foreach ($product->get_children() as $variationId) {
                    $variation = wc_get_product($variationId);
                    if ($variation) {
                        $variations[] = $variation;
                    }
                }
            }

            // 母商品的訂閱週期：變體一致時才有（不一致就留給變體層）。
            $parentTerms = $product->is_type('variable-subscription')
                ? Terms::common(array_map([Terms::class, 'fromProduct'], $variations))
                : Terms::fromProduct($product);
            // meian：舊站美安外掛的商品標記 is_shopcom（沒有是 null），見 YSCwciMeianSource::product()。
            [$attributes, $axes, $renamed] = YSCwciAttributeExport::product($product);
            $record = $this->serializeProduct($product, $attributes, $renamed) + ['subscription' => $parentTerms, 'meian' => YSCwciMeianSource::product($product)];
            $variationRows = $this->serializeVariations($variations, $product, $axes);
            // 0.9.1：沒有規格在用的選項不帶（帶過去會在商品頁顯示成缺貨），名稱記在 unused_options 給匯入報告列出。
            [$record['attributes'], $record['unused_options']] = YSCwciAttributeExport::usedOnly($record['attributes'], $variationRows);
            $plan = null;
            if (Terms::addsPlan($product)) {
                // 單品訂閱：YS 的訂閱商品要有方案列，替它補一列（商品列的屬性換成方案軸）。
                [$record, $plan] = Terms::withPlan($record);
            }
            $writer->appendJsonLine($packageId, 'products.jsonl', $record);
            if ($plan !== null) {
                $writer->appendJsonLine($packageId, 'product_variants.jsonl', $plan);
            }

            foreach ($variationRows as $row) {
                $writer->appendJsonLine($packageId, 'product_variants.jsonl', $row);
            }
        }

        $processed = count($products);
        $done = $processed < $limit;
        $repo = new JobRepository();
        $repo->updateProgressAndCursor($jobId, [
            'processed_count' => $alreadyProcessed + $processed,
            'success_count' => ((int)($cursor['success'] ?? 0)) + $processed,
        ], [
            'page' => $page + 1,
            'processed' => $alreadyProcessed + $processed,
            'success' => ((int)($cursor['success'] ?? 0)) + $processed,
        ]);

        return ['done' => $done || ($maxTotal > 0 && $alreadyProcessed + $processed >= $maxTotal), 'processed' => $processed];
    }

    /**
     * 不匯出的類型（分組商品、外部商品、其他外掛的類型等）：每個商品在報告記一列 product_skipped:unsupported_type，
     * 帶類型標記（沒有標記寫 none）與名稱（去掉 HTML）。狀態照這次匯出的狀態；只在第一批記一次，不算進處理筆數。
     *
     * @param list<string> $statuses
     * @param list<string> $types
     */
    private function reportUnsupported(int $jobId, array $statuses, array $types): void
    {
        if (!function_exists('get_posts')) {
            return;
        }
        $ids = get_posts([
            'post_type' => 'product',
            'post_status' => $statuses,
            'fields' => 'ids',
            'posts_per_page' => -1,
            'no_found_rows' => true,
            'orderby' => 'ID',
            'order' => 'ASC',
            'suppress_filters' => true,
            'tax_query' => [['taxonomy' => 'product_type', 'field' => 'slug', 'terms' => $types, 'operator' => 'NOT IN']],
        ]);
        $errors = new ErrorRepository();
        foreach (is_array($ids) ? $ids : [] as $id) {
            $id = (int)$id;
            $term = YSCwciProductRefs::typeTerm($id);
            $name = function_exists('get_post_field') ? (string)get_post_field('post_title', $id, 'raw') : '';
            $errors->record($jobId, 'product', (string)$id, 'product_skipped:unsupported_type',
                ['type' => $term === '' ? 'none' : $term, 'name' => YSCwciPlainName::clean($name)]);
        }
    }

    /** $attributes、$renamed 見 YSCwciAttributeExport::product()。 */
    private function serializeProduct($product, array $attributes, array $renamed): array
    {
        [$categoryIds, $primary] = YSCwciCategoryExport::product($product);
        // 名稱與屬性去掉 HTML（不解實體，匯入端解一次）；說明與簡短說明不動。
        $kept = [];
        return YSCwciPlainName::catalogRecord([
            'source_id' => (string)$product->get_id(),
            'type' => YSCwciProductRefs::sourceType($product),
            'status' => $product->get_status(),
            'name' => $product->get_name(),
            'slug' => $product->get_slug(),
            'sku' => $product->get_sku(),
            'description' => $product->get_description(),
            'short_description' => $product->get_short_description(),
            'regular_price' => $product->get_regular_price(),
            'sale_price' => $product->get_sale_price(),
            'price' => $product->get_price(),
            'stock_quantity' => $product->get_stock_quantity(),
            'manage_stock' => $product->get_manage_stock(),
            'weight' => $product->get_weight(),
            'length' => $product->get_length(),
            'width' => $product->get_width(),
            'height' => $product->get_height(),
            'image_url' => $this->imageUrl((int)$product->get_image_id()),
            'gallery_urls' => array_values(array_filter(array_map([$this, 'imageUrl'], $product->get_gallery_image_ids()))),
            'is_virtual' => method_exists($product, 'is_virtual') ? (bool)$product->is_virtual() : false,
            'is_downloadable' => method_exists($product, 'is_downloadable') ? (bool)$product->is_downloadable() : false,
            'download_limit' => method_exists($product, 'get_download_limit') ? (int)$product->get_download_limit() : -1,
            'download_expiry_days' => method_exists($product, 'get_download_expiry') ? (int)$product->get_download_expiry() : -1,
            'access_type' => method_exists($product, 'is_downloadable') && $product->is_downloadable() ? 'download' : '',
            'downloads' => $this->serializeDownloads($product),
            'attributes' => $attributes,
            'renamed_options' => $renamed,
            'category_names' => $this->categoryNames($product->get_id()),
            'category_ids' => $categoryIds,
            'primary_category_id' => $primary,
            // 標籤這一版不搬，只帶名稱給匯入報告列出（標籤數、名稱、有標籤的商品數）。
            'tag_names' => $this->tagNames($product->get_id()),
            'shipping_class' => Terms::shippingClass($product),
            // 0.9.1：目錄可見度（visible、catalog 只在商店、search 只在搜尋結果、hidden）、排序（menu_order）、舊網址代稱。
            'catalog_visibility' => method_exists($product, 'get_catalog_visibility') ? (string)$product->get_catalog_visibility() : 'visible',
            'menu_order' => method_exists($product, 'get_menu_order') ? (int)$product->get_menu_order() : 0,
            'old_slugs' => $this->oldSlugs((int)$product->get_id(), (string)$product->get_slug()),
            'unused_options' => [],
        ], $kept, false);
    }

    /**
     * WordPress 在商品換網址代稱後留下的舊代稱（_wp_old_slug，可能好幾筆）：每個只列一次，不含現在的代稱與空的，最多 20 個。
     *
     * @return list<string>
     */
    private function oldSlugs(int $id, string $current): array
    {
        if (!function_exists('get_post_meta')) {
            return [];
        }
        $slugs = get_post_meta($id, '_wp_old_slug', false);
        $out = [];
        foreach (is_array($slugs) ? $slugs : [] as $slug) {
            $slug = is_scalar($slug) ? trim((string)$slug) : '';
            if ($slug !== '' && $slug !== $current && !in_array($slug, $out, true)) {
                $out[] = $slug;
            }
        }

        return array_slice($out, 0, 20);
    }

    /**
     * 一個商品的規格列：「任何」照選項拆開（YSCwciAttributeExport::variations()），規格屬性的鍵寫屬性名稱、值寫選項名稱。
     *
     * @return list<array<string, mixed>>
     */
    private function serializeVariations(array $variations, $parent, array $axes): array
    {
        $byId = [];
        $input = [];
        foreach ($variations as $variation) {
            $id = (string)$variation->get_id();
            $byId[$id] = $variation;
            $manage = method_exists($variation, 'get_manage_stock') ? $variation->get_manage_stock() : false;
            // 啟用中＝publish（取消「啟用」的是 private），同 ProductMapper::variantActive()：啟用的先拿選項組合。
            $status = (string)$variation->get_status();
            $input[] = ['id' => $id, 'attributes' => (array)$variation->get_attributes(), 'shared' => $manage === true || $manage === 'parent',
                'active' => $status === '' || $status === 'publish'];
        }
        $rows = [];
        foreach (YSCwciAttributeExport::variations($input, $axes) as $split) {
            $rows[] = $this->serializeVariation($byId[$split['id']], $parent, $split);
        }

        return $rows;
    }

    private function serializeVariation($variation, $parent, array $split): array
    {
        $kept = [];
        return YSCwciPlainName::catalogRecord([
            'source_id' => $split['source_id'],
            'source_parent_id' => (string)$parent->get_id(),
            // 規格取消「啟用」在 WooCommerce 是 private（前台看不到、不能買），匯入建成停用（ProductMapper::variantActive()）。
            'status' => (string)$variation->get_status(),
            // 拆出來的規格 SKU 留空、原本的放 source_sku：SKU 不能重複，匯入只給接手原規格編號的那一個。
            'sku' => $split['expanded_from'] !== '' ? '' : $variation->get_sku(),
            'source_sku' => $split['expanded_from'] !== '' ? $variation->get_sku() : '',
            'attributes' => $split['attributes'],
            'attribute_slugs' => $split['attribute_slugs'],
            'expanded_from' => $split['expanded_from'],
            'shared_stock' => $split['shared_stock'],
            'expand_skipped' => $split['expand_skipped'],
            'expand_reason' => $split['expand_reason'],
            'regular_price' => $variation->get_regular_price(),
            'sale_price' => $variation->get_sale_price(),
            'price' => $variation->get_price(),
            'stock_quantity' => $variation->get_stock_quantity(),
            'weight' => $variation->get_weight(),
            'length' => $variation->get_length(),
            'width' => $variation->get_width(),
            'height' => $variation->get_height(),
            'image_url' => $this->imageUrl((int)$variation->get_image_id()),
            'is_virtual' => method_exists($variation, 'is_virtual') ? (bool)$variation->is_virtual() : false,
            'is_downloadable' => method_exists($variation, 'is_downloadable') ? (bool)$variation->is_downloadable() : false,
            'download_limit' => method_exists($variation, 'get_download_limit') ? (int)$variation->get_download_limit() : -1,
            'download_expiry_days' => method_exists($variation, 'get_download_expiry') ? (int)$variation->get_download_expiry() : -1,
            'access_type' => method_exists($variation, 'is_downloadable') && $variation->is_downloadable() ? 'download' : '',
            'downloads' => $this->serializeDownloads($variation),
            'subscription' => Terms::fromProduct($variation),
            'shipping_class' => Terms::shippingClass($variation),
            'parent_shipping_class' => Terms::shippingClass($parent),
        ], $kept, false);
    }

    private function serializeDownloads($product): array
    {
        if (!method_exists($product, 'get_downloads')) {
            return [];
        }

        $downloads = $product->get_downloads();
        $records = [];
        foreach ($downloads as $key => $download) {
            $downloadId = is_object($download) && method_exists($download, 'get_id')
                ? (string)$download->get_id()
                : (string)$key;
            $file = is_object($download) && method_exists($download, 'get_file')
                ? (string)$download->get_file()
                : '';
            $name = is_object($download) && method_exists($download, 'get_name')
                ? (string)$download->get_name()
                : '';

            $path = (string)(parse_url($file, PHP_URL_PATH) ?: $file);
            $records[] = [
                'source_download_id' => $downloadId !== '' ? $downloadId : (string)$key,
                'name' => $name,
                'file' => $file,
                'file_name' => $name !== '' ? $name : basename($path),
            ];
        }

        return $records;
    }

    private function imageUrl(int $attachmentId): string
    {
        if ($attachmentId <= 0) {
            return '';
        }

        return (string)wp_get_attachment_url($attachmentId);
    }

    private function categoryNames(int $productId): array
    {
        $terms = wp_get_post_terms($productId, 'product_cat', ['fields' => 'names']);
        return is_wp_error($terms) ? [] : (array)$terms;
    }

    /** 商品標籤的名稱（去掉 HTML、不重複）；讀不到回空陣列。 */
    private function tagNames(int $productId): array
    {
        $terms = wp_get_post_terms($productId, 'product_tag', ['fields' => 'names']);
        if (is_wp_error($terms) || !is_array($terms)) {
            return [];
        }
        $names = array_map(static fn (mixed $name): string => is_scalar($name) ? trim(strip_tags((string)$name)) : '', $terms);

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }
}
