<?php
/**
 * Fixture for tests/integration/backup-restore-charset.php (and the evidence tool that makes a backup with an older
 * release): one table whose columns use two character sets, so WordPress's own wpdb treats it as ascii, with rows
 * holding Chinese, emoji, quotes, line breaks, a backslash, a percent sign and NULL; plus one option with the same kind
 * of text in an ordinary utf8mb4 table. Everything is test data made here.
 */
declare(strict_types=1);

const YS_CWCI_IT_TABLE = 'ys_cwci_it_mixed';
const YS_CWCI_IT_OPTION = 'ys_cwci_it_option';

/** @return list<array{code: string, body: ?string, note: ?string}> */
function ys_cwci_it_rows(): array
{
    return [
        ['code' => 'zh', 'body' => '收到，謝謝', 'note' => null],
        ['code' => 'emoji', 'body' => '表情 😀🎉', 'note' => "單引號 ' 與雙引號 \""],
        ['code' => 'lines', 'body' => "第一行\n第二行\r\n第三行", 'note' => '反斜線 \\ 與百分比 %s %'],
        ['code' => 'null', 'body' => null, 'note' => null],
    ];
}

/** Drops and recreates the table with the fixed rows (same ids every time) and writes the option. */
function ys_cwci_it_seed(\wpdb $wpdb): int
{
    $table = $wpdb->prefix . YS_CWCI_IT_TABLE;
    $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
    $wpdb->query("CREATE TABLE `{$table}` (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
        body LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
        note VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
        PRIMARY KEY (id)
    ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $inserted = 0;
    foreach (ys_cwci_it_rows() as $row) {
        $inserted += (int)$wpdb->insert($table, $row);
    }
    update_option(YS_CWCI_IT_OPTION, "選項 😀 'quote'\n第二行 \\ %", false);

    return $inserted;
}

/** Changes everything the backup holds, so a restore that does nothing cannot pass. */
function ys_cwci_it_change(\wpdb $wpdb): void
{
    $table = $wpdb->prefix . YS_CWCI_IT_TABLE;
    $wpdb->query("UPDATE `{$table}` SET body = 'changed' WHERE code = 'zh'");
    $wpdb->query("DELETE FROM `{$table}` WHERE code = 'null'");
    $wpdb->insert($table, ['code' => 'extra', 'body' => 'extra', 'note' => null]);
    update_option(YS_CWCI_IT_OPTION, 'changed', false);
}

/** Byte-exact picture of the fixture rows and the option (hex, NULL kept apart from empty). */
function ys_cwci_it_snapshot(\wpdb $wpdb): array
{
    $table = $wpdb->prefix . YS_CWCI_IT_TABLE;
    $rows = $wpdb->get_results(
        "SELECT id, HEX(code) AS c, HEX(body) AS b, body IS NULL AS bn, HEX(note) AS n, note IS NULL AS nn FROM `{$table}` ORDER BY id",
        ARRAY_A
    );
    $option = $wpdb->get_var($wpdb->prepare(
        "SELECT HEX(option_value) FROM {$wpdb->options} WHERE option_name = %s",
        YS_CWCI_IT_OPTION
    ));

    return ['rows' => is_array($rows) ? $rows : [], 'option' => $option];
}
