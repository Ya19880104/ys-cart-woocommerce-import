<?php
/**
 * Names without HTML: `<br>` in Woo product names (real examples from an old site) becomes one space, other tags go,
 * entities are decoded once, text that only looks like a tag stays. Descriptions keep their HTML.
 * Plus the wiring: every importer and exporter puts names through the same function.
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    $root = dirname(__DIR__, 2);
    require $root . '/src/YsCart/YSCwciPlainName.php';

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $N = \YangSheep\YsCartWooImport\YsCart\YSCwciPlainName::class;

    // ── clean(): real names ──
    $cases = [
        'N1 one <br>' => ['綜合８杯布丁<br>本組含運費', '綜合８杯布丁 本組含運費'],
        'N2 two <br> of every spelling, full-width digits kept' => ['經典原味布丁<br/>２入<BR />送禮盒<br  >', '經典原味布丁 ２入 送禮盒'],
        'N3 &amp; is decoded once' => ['布丁&amp;果醬<br>組合', '布丁&果醬 組合'],
        'N4 spaces around <br> collapse to one' => ['布丁  <br>   12杯', '布丁 12杯'],
        'N5 other tags go' => ['<span style="color:red">限量</span>款<strong>新品</strong>', '限量款新品'],
        'N6 text that only looks like a tag stays' => ['上衣<S號>', '上衣<S號>'],
        'N7 a less-than sign stays' => ['3<5 公斤', '3<5 公斤'],
        'N8 an encoded tag is decoded once, then removed like a written one' => ['&lt;br&gt;說明', '說明'],
        'E2a a <br> with attributes is a line break too' => ['上層<br class="x">下層', '上層 下層'],
        'E2b a self-closing <br> with attributes, and an unquoted one' => ['上層<br data-a="1"/>中層<BR clear=all>下層', '上層 中層 下層'],
        'E2c a word that starts with br stays' => ['<brand>字', '<brand>字'],
        'E2d text after br that is not an attribute stays' => ['上衣<br 號>', '上衣<br 號>'],
        'E6a tags written as entities go after decoding' => ['&lt;b&gt;粗&lt;/b&gt;體', '粗體'],
        'E6b an image written as entities goes after decoding' => ['&lt;img src=x onerror=alert(1)&gt;名', '名'],
        'E6c entities are still decoded only once' => ['&amp;lt;b&amp;gt;字', '&lt;b&gt;字'],
        'E6d an encoded lone <S> (a size) stays' => ['棉T&lt;S&gt;白色', '棉T<S>白色'],
        'N9 &nbsp; collapses with the spaces' => ['A&nbsp;&nbsp; B', 'A B'],
        'N10 a plain name is unchanged' => ['無糖布丁 500g', '無糖布丁 500g'],
        'N11 a word that starts like a tag name stays' => ['<spanish> 字', '<spanish> 字'],
        'N17 a lone <S> (a size) stays' => ['棉T<S>白色', '棉T<S>白色'],
        'N18 <s> with its closing tag is markup' => ['<s>原價</s>特價', '原價特價'],
        'N19 a closing tag alone goes' => ['限量</b>款', '限量款'],
        'N20 tags that form a new tag once stripped go too' => ['<<b>b>粗</b>體', '粗體'],
        'N21 </br> counts as a line break' => ['上層</br>下層', '上層 下層'],
        'N22 text after the tag name is not an attribute' => ['上衣<S 號>', '上衣<S 號>'],
        'N23 empty elements go with their attributes' => ['A<img src="x.png" alt="">B<hr/>C<wbr>D', 'ABCD'],
        'N24 an opening tag with an attribute goes even without its closing tag' => ['<font color="red">紅標', '紅標'],
        'N27 a full-width space is the shop\'s own text and stays' => ["禮盒\u{3000}\u{3000}含運<br>組", "禮盒\u{3000}\u{3000}含運 組"],
        'N28 tabs and new lines collapse like spaces' => ["上層\t<br>\n下層", '上層 下層'],
        'N26 tag pairs match in any case' =>['<b>粗體</B>字', '粗體字'],
    ];
    foreach ($cases as $label => [$raw, $want]) {
        $back = null;
        $got = $N::clean($raw, $back);
        check($got === $want && $back === false, $label . ' (got ' . $got . ')');
    }
    $back = null;
    check($N::clean('<br><br />', $back) === '<br><br />' && $back === true, 'N12 nothing left: the original text comes back and it says so');
    check($N::clean('  <b> </b> ', $back) === '<b> </b>' && $back === true, 'N13 only tags and spaces: the original, trimmed');
    check($N::clean('', $back) === '' && $back === false, 'N14 an empty name stays empty and is not a fallback');
    check($N::clean("\xff<br>名", $back) === "\xff<br>名" && $back === false, 'N15 text that is not UTF-8 is left alone');
    // The export cleans without decoding entities; importing that equals importing the raw name (entities decoded exactly once).
    check($N::clean('布丁&amp;果醬<br>組合', $back, false) === '布丁&amp;果醬 組合' && $back === false, 'N25 the export keeps entities');
    $samples = ['綜合８杯布丁<br>本組含運費', '布丁&amp;果醬<br>組合', '經典原味布丁<br/>２入<BR />送禮盒', '&lt;br&gt;說明', 'A &amp;amp; B<br>C',
        '<<b>b>粗</b>體', '棉T<S>白色', '<s>原價</s>特價', 'A&nbsp; <br> B'];
    foreach ($samples as $i => $raw) {
        $direct = $N::clean($raw);
        check($N::clean($N::clean($raw, $back, false)) === $direct, "N16.{$i} export then import gives the same name as importing the raw text");
    }

    // ── catalogRecord(): product and variation rows ──
    $product = ['source_id' => '45', 'name' => '綜合８杯布丁<br>本組含運費', 'description' => '<p>第一行<br>第二行</p>', 'short_description' => '<b>短</b><br>說明',
        'attributes' => [['name' => '口味<br>選擇', 'variation' => true, 'options' => ['原味<br>無糖', '莓果&amp;布丁']], ['name' => '產地', 'options' => ['台灣']]]];
    $kept = [];
    $clean = $N::catalogRecord($product, $kept);
    check($clean['name'] === '綜合８杯布丁 本組含運費' && $clean['attributes'][0]['name'] === '口味 選擇'
        && $clean['attributes'][0]['options'] === ['原味 無糖', '莓果&布丁'] && $clean['attributes'][1] === $product['attributes'][1] && $kept === [],
        'C1 the product name, attribute names and options are cleaned');
    check($clean['description'] === $product['description'] && $clean['short_description'] === $product['short_description'],
        'C2 the description and the short description keep their HTML');
    $variation = ['source_id' => '46', 'source_parent_id' => '45', 'attributes' => ['口味<br>選擇' => '原味<br>無糖', 'pa_size' => 'l']];
    $v = $N::catalogRecord($variation, $kept);
    check($v['attributes'] === ['口味 選擇' => '原味 無糖', 'pa_size' => 'l'], 'C3 a variation keys and values use the same rule, so they still match the product attribute');
    $kept = [];
    $N::catalogRecord(['name' => '<br>', 'attributes' => [['name' => 'x', 'options' => ['<br/>']]]], $kept);
    check($kept === ['name', 'attributes.0.options.0'], 'C4 fields that came back as the original are listed');
    $kept = [];
    $v = $N::catalogRecord(['attributes' => ['pa_size' => 'l', '<b></b>' => '<br>']], $kept);
    check($kept === ['attributes.1.name', 'attributes.1.value'] && $v['attributes'] === ['pa_size' => 'l', '<b></b>' => '<br>'],
        'C5 a variation lists its fields by position, never by the name text');
    $kept = [];
    $e = $N::catalogRecord(['name' => '布丁&amp;果醬<br>組合', 'attributes' => ['口味&amp;<br>' => '原味&amp;']], $kept, false);
    check($e['name'] === '布丁&amp;果醬 組合' && $e['attributes'] === ['口味&amp;' => '原味&amp;'], 'C6 the export form keeps entities in names and attributes');
    $e = $N::lineRecord(['items' => [['name' => 'A&amp;<br>B', 'meta' => [['key' => 'k', 'value' => 'x&amp;<br>y']]]]], $kept, false);
    check($e['items'][0]['name'] === 'A&amp; B' && $e['items'][0]['meta'][0]['value'] === 'x&amp; y', 'C7 the export form keeps entities in item names and custom fields');

    // ── lineRecord(): order and subscription items ──
    $order = ['source_id' => '70', 'items' => [['name' => '綜合８杯布丁<br>本組含運費', 'meta' => [
        ['key' => '口味', 'value' => '原味<br>x2'], ['key' => '_opt', 'value' => '莓果&amp;布丁'], ['key' => '_json', 'value' => '{"a":"<br>"}'], ['key' => '_n', 'value' => 5]]]]];
    $kept = [];
    $o = $N::lineRecord($order, $kept);
    check($o['items'][0]['name'] === '綜合８杯布丁 本組含運費' && $o['items'][0]['meta'][0] === ['key' => '口味', 'value' => '原味 x2']
        && $o['items'][0]['meta'][1]['value'] === '莓果&布丁', 'L1 item names are cleaned to one line; a <br> in a custom field value is one space, as in names');
    check($o['items'][0]['meta'][2]['value'] === '{"a":"<br>"}' && $o['items'][0]['meta'][3]['value'] === 5 && $kept === [], 'L2 JSON and non-text values are left alone');
    $kept = [];
    $one = $N::lineRecord(['items' => [['name' => "綜合布丁\n<p>本組</p>含運費", 'meta' => [['key' => 'k', 'value' => "綜合布丁\n<p>本組</p>含運費"]]]]], $kept);
    check($one['items'][0]['name'] === '綜合布丁 本組含運費' && $one['items'][0]['meta'][0]['value'] === "綜合布丁\n本組\n含運費",
        'L1b an item name with its own new line or a paragraph stays one line; a custom field value with the same text keeps the lines');
    check($N::lineRecord(['items' => 'x']) === ['items' => 'x'] && $N::lineRecord([]) === [], 'L3 a row without items is unchanged');
    // E1: custom field values keep their lines: paragraphs, list items, table rows and the value's own new lines stay apart; a <br> is one space
    // as in names (the values that carry one are names of bundled items, matched against item names); other tags go, the text stays.
    $metaOf = static function (string $value, bool $decode = true) use ($N): string {
        $kept = [];
        return (string)$N::lineRecord(['items' => [['name' => 'x', 'meta' => [['key' => 'k', 'value' => $value]]]]], $kept, $decode)['items'][0]['meta'][0]['value'];
    };
    $metaCases = [
        'E1a list items become lines' => ['<ul><li>原味 x2</li><li>莓果 x1</li></ul>', "原味 x2\n莓果 x1"],
        'E1b paragraphs become lines' => ['<p>第一行</p><p>第二行</p>', "第一行\n第二行"],
        'E1c a multi-line value keeps its lines; spaces in a line and empty lines collapse' => ["第一行\r\n  第二  行  \n\n\n第三行", "第一行\n第二 行\n第三行"],
        'E1d a <br>, with attributes too, is one space as in names' => ['第一行<br class="x">第二行<BR/>第三行', '第一行 第二行 第三行'],
        'E1n a <br> next to the value\'s own new line leaves one line break' => ["甲<br>乙\n丙<br>\n丁", "甲 乙\n丙\n丁"],
        'E1e blocks and table rows become lines; cells stay apart' => ['<div>A</div><div>B</div><table><tr><td>C</td><td>D</td></tr><tr><th>E</th></tr></table>', "A\nB\nC D\nE"],
        'E1f other tags go and their text stays' => ['<b>粗</b>與<span style="x">細</span>', '粗與細'],
        'E1g headings and quotes end a line' => ['<h3>標題</h3>內文<blockquote>引言</blockquote>結尾', "標題\n內文\n引言\n結尾"],
        'E1h tags written as entities: after decoding the <br> is a space and the paragraph a line' => ['甲&lt;br&gt;乙&lt;p&gt;丙&lt;/p&gt;', "甲 乙\n丙"],
        'E1l a lone <p> with no closing tag and no attribute is text, as in names' => ['規格<p>說明', '規格<p>說明'],
        'E1m a lone carriage return is a new line too' => ["甲\r乙", "甲\n乙"],
        'E1i a full-width space in a line stays' => ["禮盒\u{3000}含運<br>組", "禮盒\u{3000}含運 組"],
    ];
    foreach ($metaCases as $label => [$raw, $want]) {
        $got = $metaOf($raw);
        check($got === $want, $label . ' (got ' . str_replace("\n", '\n', $got) . ')');
    }
    foreach (['<ul><li>原味 x2</li><li>莓果&amp;布丁</li></ul>', "甲&amp;乙<br>\n丙", '<p>&lt;b&gt;粗&lt;/b&gt;</p><p>二</p>'] as $i => $raw) {
        check($metaOf($metaOf($raw, false)) === $metaOf($raw), "E1j.{$i} a custom field exported then imported equals importing the raw text");
    }
    // E1o: the same text as an item name and as a custom field value (a bundled item's title) comes out letter for letter the same.
    foreach (['綜合８杯布丁<br>本組含運費', '自選６入禮盒<BR class="x"/>含運組', '布丁&amp;果醬&lt;br /&gt;組合', ' 原味<br><br>x2 ', '<b>莓果</b><br>&nbsp;布丁'] as $i => $raw) {
        $kept = [];
        $row = $N::lineRecord(['items' => [['name' => $raw, 'meta' => [['key' => '_bundled_item_title', 'value' => $raw]]]]], $kept);
        $exported = $N::lineRecord($N::lineRecord(['items' => [['name' => $raw, 'meta' => [['key' => '_bundled_item_title', 'value' => $raw]]]]], $kept, false), $kept);
        check($row['items'][0]['meta'][0]['value'] === $row['items'][0]['name'] && $exported['items'][0]['meta'][0]['value'] === $exported['items'][0]['name']
            && $exported['items'][0]['name'] === $row['items'][0]['name'], "E1o.{$i} the same text as an item name and as a custom field value is equal, imported raw or exported first");
    }
    $kept = [];
    $only = $N::lineRecord(['items' => [['name' => 'x', 'meta' => [['key' => 'k', 'value' => ' <p></p><br> ']]]]], $kept);
    check($only['items'][0]['meta'][0]['value'] === '<p></p><br>' && $kept === ['items.0.meta.0'], 'E1k a custom field with only tags keeps its text and is listed');

    // ── wiring: importers clean the whole row before using it; exporters clean what they write ──
    $src = static fn (string $file): string => (string)file_get_contents($root . '/src/' . $file);
    check(str_contains($src('YsCart/ProductImporter.php'), 'YSCwciPlainName::catalogRecord('), 'W1 the product importer cleans each row');
    check(str_contains($src('YsCart/OrderImporter.php'), 'YSCwciPlainName::lineRecord('), 'W2 the order importer cleans each row');
    check(str_contains($src('Subscriptions/YSCwciSubscriptionImporter.php'), 'YSCwciPlainName::lineRecord('), 'W3 the subscription importer cleans each row');
    $productExport = $src('Woo/ProductExporter.php');
    check(substr_count($productExport, 'return YSCwciPlainName::catalogRecord([') === 2 && substr_count($productExport, '], $kept, false);') === 2,
        'W4 the product export cleans product and variation rows, without decoding entities');
    $lineExport = '$items = YSCwciPlainName::lineRecord([\'items\' => $items], $kept, false)[\'items\'];';
    check(str_contains($src('Woo/OrderExporter.php'), $lineExport), 'W5 the order export cleans item names, without decoding entities');
    check(str_contains($src('Woo/YSCwciSubscriptionExporter.php'), $lineExport), 'W6 the subscription export cleans item names, without decoding entities');
    check(str_contains($src('Woo/YSCwciCouponExporter.php'), '\'description\' => YSCwciPlainName::clean((string)$coupon->get_description(), $kept, false),'),
        'W7 the coupon export cleans the description, without decoding entities');
    check(!str_contains($src('YsCart/ProductMapper.php'), 'YSCwciPlainName'), 'W8 the mapper gets rows already cleaned (descriptions are never put through it)');

    echo "Plain name: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
