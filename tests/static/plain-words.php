<?php
/**
 * Words a store reads:
 * - no sentence on the page, in the report or in the guides says "not sure", "unclear" or "cannot confirm": it says what the
 *   site did not answer and where to look (the three words are in $vague);
 * - every sentence the job runner hands to the page is Chinese, without a code;
 * - no text is cut with a list of Chinese marks: trim(), ltrim() and rtrim() cut single bytes, which breaks a character that
 *   happens to end in one of those bytes.
 *   php -n tests/static/plain-words.php
 */
declare(strict_types=1);

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$pass = 0; $fail = 0;
function check(bool $ok, string $label): void {
    $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
}
/** @return list<string> PHP files under a folder, relative to the plugin */
function phpFiles(string $root, string $dir): array {
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS)) as $file) {
        if (strtolower($file->getExtension()) === 'php') { $out[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1); }
    }
    sort($out);
    return $out;
}
/** @return list<array{0: int, 1: string, 2: int}> tokens without comments and white space: [type (0 for a mark), text, line] */
function tokens(string $code): array {
    $out = []; $line = 1;
    foreach (token_get_all($code) as $t) {
        if (is_array($t)) { $line = $t[2]; }
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) { continue; }
        $out[] = is_array($t) ? [$t[0], $t[1], $t[2]] : [0, $t, $line];
    }
    return $out;
}
/** @return list<string> "line: list" of every trim() whose list of characters has a byte above 127 or is not written out */
function byteTrims(string $code): array {
    $all = tokens($code); $bad = [];
    foreach ($all as $i => [$type, $text, $line]) {
        if (!in_array($type, [T_STRING, T_NAME_FULLY_QUALIFIED], true) || !in_array(strtolower(ltrim($text, '\\')), ['trim', 'ltrim', 'rtrim', 'chop'], true)
            || ($all[$i + 1][1] ?? '') !== '(' || in_array($all[$i - 1][0] ?? 0, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) { continue; }
        $depth = 0; $list = ''; $second = false; $variable = false;
        for ($at = $i + 1; isset($all[$at]); $at++) {
            [$kind, $part] = $all[$at];
            if ($depth === 1 && $part === ',') { $second = true; continue; }
            if (in_array($part, ['(', '[', '{'], true)) { $depth++; } elseif (in_array($part, [')', ']', '}'], true)) { $depth--; if ($depth === 0) { break; } }
            if ($second) { $list .= $part; $variable = $variable || $kind === T_VARIABLE; }
        }
        if (preg_match('/[\x80-\xFF]/', $list) === 1 || $variable) { $bad[] = $line . ': ' . $list; }
    }
    return $bad;
}

$vague = ['不確定', '不明', '無法確認'];
$files = array_merge(phpFiles($root, 'src'), phpFiles($root, 'templates'), array_map('basename', glob($root . '/*.php') ?: []));
$found = []; $cut = [];
foreach ($files as $rel) {
    $code = (string)file_get_contents($root . '/' . $rel);
    foreach (tokens($code) as [$type, $text, $line]) {
        foreach ($vague as $word) { if (str_contains($text, $word)) { $found[] = "{$rel}:{$line} {$word}"; } }
    }
    foreach (byteTrims($code) as $one) { $cut[] = $rel . ':' . $one; }
}
$texts = array_merge(['assets/js/admin.js', 'README.md', 'CHANGELOG.md'], array_map(static fn (string $f): string => 'docs/' . basename($f), glob($root . '/docs/*.md') ?: []));
foreach ($texts as $rel) {
    foreach (explode("\n", (string)file_get_contents($root . '/' . $rel)) as $at => $text) {
        foreach ($vague as $word) { if (str_contains($text, $word)) { $found[] = $rel . ':' . ($at + 1) . ' ' . $word; } }
    }
}
check(count($files) > 80 && count($texts) >= 5, 'the scan reads the plugin: ' . count($files) . ' PHP files, ' . count($texts) . ' other files');
check($found === [], 'nothing a store reads leaves it guessing (' . implode('、', $vague) . '): ' . implode(' | ', $found));
check($cut === [], 'no text is cut with a byte list of Chinese marks or with a list not written out: ' . implode(' | ', $cut));
check(count(byteTrims('<?php $a = rtrim($why, "。"); $b = \trim(f($x, 1), $list); $c = $o->trim($x, "。"); $d = ltrim($p, "/\\\\"); $e = trim(f("。"), "、");')) === 3,
    'the scan finds such a list in any trim(), not in a method of the same name nor in the text that is cut');

// What the job runner hands back is shown on the page (and by wp ys-wc-import job-run).
$runner = implode(' ', array_column(tokens((string)file_get_contents($root . '/src/Jobs/JobRunner.php')), 1));
preg_match_all("/'message' => '([^']*)'/", $runner, $literal);
preg_match_all("/const (SHOWN_[A-Z_]+) = '([^']*)'/", $runner, $shown);
$english = array_values(array_filter(array_merge($literal[1], $shown[2]), static fn (string $text): bool => preg_match('/\p{Han}/u', $text) !== 1
    || preg_match('/[A-Za-z]{2,}/', str_replace(['CSV', 'YS CART'], '', $text)) === 1));
check(count($literal[1]) >= 5 && count($shown[2]) >= 4 && $english === [], 'every sentence the job runner hands to the page is Chinese, without a code: ' . implode(' | ', $english));

echo "Plain words: {$pass} PASS / {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
