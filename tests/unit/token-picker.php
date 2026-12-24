<?php
/** Which saved Woo token a subscription renews with (third-party TapPay gateway rule). Fixtures only. */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');

    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenPicker as Picker;

    require dirname(__DIR__, 2) . '/src/Tokens/YSCwciTokenPicker.php';

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    $tokens = [
        ['id' => 5, 'token' => 'key-one:::tok-one', 'is_default' => false],
        ['id' => 7, 'token' => 'key-two:::tok-two', 'is_default' => true],
        ['id' => 3, 'token' => 'key-three:::tok-three', 'is_default' => false],
    ];
    $json = static fn(array $secret): string => json_encode(['status' => 0, 'card_secret' => $secret]);

    $pick = Picker::pick($tokens, $json(['card_key' => 'key-one', 'card_token' => 'tok-one']));
    check($pick === ['woo_token_id' => '5', 'token_source' => 'parent_order'], 'initial order card secret selects the matching token');
    $pick = Picker::pick($tokens, ['card_secret' => ['card_key' => 'key-three', 'card_token' => 'tok-three']]);
    check($pick['woo_token_id'] === '3' && $pick['token_source'] === 'parent_order', 'array meta value is read the same way');
    $pick = Picker::pick($tokens, (object)['card_secret' => (object)['card_key' => 'key-one', 'card_token' => 'tok-one']]);
    check($pick['woo_token_id'] === '5', 'object meta value is read the same way');
    $pick = Picker::pick($tokens, $json(['card_token' => 'tok-one']));
    check($pick['woo_token_id'] === '5' && $pick['token_source'] === 'parent_order', 'missing card key matches the token suffix');
    $pick = Picker::pick([['id' => 9, 'token' => 'k:::xtok-one', 'is_default' => false], ['id' => 10, 'token' => 'k:::tok-one', 'is_default' => false]], $json(['card_token' => 'tok-one']));
    check($pick['woo_token_id'] === '10', 'suffix match needs the whole token segment');
    $pick = Picker::pick($tokens, $json(['card_key' => 'key-one', 'card_token' => 'tok-other']));
    check($pick === ['woo_token_id' => '7', 'token_source' => 'default'], 'no match falls back to the default token');
    $pick = Picker::pick($tokens, $json(['card_key' => 'other', 'card_token' => 'tok-one']));
    check($pick['woo_token_id'] === '7', 'card key must match too');
    $pick = Picker::pick($tokens, 'not json');
    check($pick['woo_token_id'] === '7' && $pick['token_source'] === 'default', 'unreadable meta falls back to the default token');
    $pick = Picker::pick($tokens, null);
    check($pick['token_source'] === 'default', 'no meta falls back to the default token');
    $pick = Picker::pick($tokens, $json(['card_key' => 'key-one', 'card_token' => '']));
    check($pick['token_source'] === 'default', 'empty card token never matches');
    $noDefault = array_map(static fn(array $t): array => ['is_default' => false] + $t, $tokens);
    $pick = Picker::pick($noDefault, null);
    check($pick === ['woo_token_id' => '3', 'token_source' => 'first'], 'without default the lowest token id is used');
    check(Picker::pick([], $json(['card_key' => 'key-one', 'card_token' => 'tok-one'])) === ['woo_token_id' => '', 'token_source' => 'none'], 'no tokens means none');
    $pick = Picker::pick([['id' => 4, 'token' => ['bad'], 'is_default' => true], ['id' => 6, 'token' => 'a:::b', 'is_default' => false]], null);
    check($pick['woo_token_id'] === '6', 'malformed token rows are ignored');
    $pick = Picker::pick([['id' => 0, 'token' => 'a:::b', 'is_default' => true]], null);
    check($pick['token_source'] === 'none', 'token id zero is ignored');

    check(Picker::parentMetaKey('cwtpfw') === '_cwtpfw-return' && Picker::parentMetaKey('other') === null, 'only the supported gateway reads an initial-order meta key');
    $json1 = json_encode(Picker::pick($tokens, $json(['card_key' => 'key-one', 'card_token' => 'tok-one'])));
    check(!str_contains((string)$json1, 'tok-one') && !str_contains((string)$json1, 'key-one'), 'result never carries the secret');

    // ── trade reference in the stored payment response (order export only gets a yes/no) ──
    $response = static fn(array $extra): string => json_encode(['status' => 0, 'card_secret' => ['card_key' => 'key-one', 'card_token' => 'tok-one']] + $extra);
    check(Picker::hasTradeReference('cwtpfw', $response(['rec_trade_id' => 'D20261201abc'])) === true, 'response with a trade id counts');
    check(Picker::hasTradeReference('cwtpfw', ['rec_trade_id' => 'D1']) === true && Picker::hasTradeReference('cwtpfw', (object)['rec_trade_id' => 'D1']) === true, 'array and object meta values are read the same way');
    check(Picker::hasTradeReference('cwtpfw', $response(['rec_trade_id' => '  '])) === false, 'blank trade id does not count');
    check(Picker::hasTradeReference('cwtpfw', $response([])) === false && Picker::hasTradeReference('cwtpfw', $response(['rec_trade_id' => 12])) === false, 'missing or non-text trade id does not count');
    check(Picker::hasTradeReference('cwtpfw', '') === false && Picker::hasTradeReference('cwtpfw', null) === false && Picker::hasTradeReference('cwtpfw', 'not json') === false, 'empty or unreadable meta does not count');
    check(Picker::hasTradeReference('bacs', $response(['rec_trade_id' => 'D1'])) === false, 'other payment methods are not read');
    $method = new ReflectionMethod(Picker::class, 'hasTradeReference');
    check($method->getReturnType()?->getName() === 'bool' && $method->getParameters()[1]->getAttributes(SensitiveParameter::class) !== [], 'only a yes/no comes back and the raw value is a sensitive parameter');

    echo "Token picker: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
