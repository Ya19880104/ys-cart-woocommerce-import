<?php
/**
 * Preferred delivery time (Black Cat home delivery) of imported orders and subscriptions.
 *
 * The package carries the three source fields as they are: the two checkout-field names the customer picks from
 * ("13時前", "14~18時", "不指定") and the Black Cat plugin code (01, 02, 04). The code: a customer who picked before 13 or
 * 14 to 18 gets that; otherwise the Black Cat code; otherwise none (the Black Cat plugin is not called). The text is
 * read with half- or full-width tilde and digits, with or without spaces.
 *
 * Writing goes through the Black Cat plugin (YSTcatDeliveryTime): not installed or too old, or its table not upgraded,
 * nothing is written and the result says why. Imported again, a value changed on the new site is kept: what the import
 * wrote last time is remembered, and the code read back from the plugin is compared with it. Fakes only.
 *   php -n tests/unit/delivery-time.php
 */
declare(strict_types=1);

namespace YangSheep\YSCartTcat\Shipping {
    /** Stand-in for the Black Cat plugin class (static methods). */
    final class YSTcatDeliveryTime {
        public static bool $ready = true;
        public static array $codes = ['order' => [], 'subscription' => []];
        public static array $calls = [];
        public static bool $writeOk = true;
        public static bool $throw = false;
        public static function is_ready(): bool { self::$calls[] = 'is_ready'; return self::$ready; }
        public static function remember_order(int $order_id, string $code): bool { return self::write('order', $order_id, $code); }
        public static function remember_subscription(int $subscription_id, string $code): bool { return self::write('subscription', $subscription_id, $code); }
        public static function order_code(int $order_id): ?string { self::$calls[] = 'order_code ' . $order_id; return self::$codes['order'][$order_id] ?? null; }
        public static function subscription_code(int $subscription_id): ?string { self::$calls[] = 'subscription_code ' . $subscription_id; return self::$codes['subscription'][$subscription_id] ?? null; }
        private static function write(string $kind, int $id, string $code): bool {
            self::$calls[] = "remember_{$kind} {$id} {$code}";
            if (self::$throw) { throw new \RuntimeException('boom'); }
            if (!self::$writeOk) { return false; }
            self::$codes[$kind][$id] = $code;
            return true;
        }
    }
    /**
     * A newer plugin with the reads of a row's own value: order_code() falls back to the subscription's value ($inherited),
     * own_order_code() does not.
     */
    final class YSTcatDeliveryTimeOwn {
        public static array $own = [];
        public static array $inherited = [];
        public static array $calls = [];
        public static function reset(array $own = [], array $inherited = []): void { self::$own = $own; self::$inherited = $inherited; self::$calls = []; }
        public static function is_ready(): bool { return true; }
        public static function remember_order(int $order_id, string $code): bool { self::$calls[] = "write {$order_id} {$code}"; self::$own[$order_id] = $code; return true; }
        public static function remember_subscription(int $subscription_id, string $code): bool { return false; }
        public static function order_code(int $order_id): ?string { self::$calls[] = 'order_code'; return self::$own[$order_id] ?? self::$inherited[$order_id] ?? null; }
        public static function subscription_code(int $subscription_id): ?string { return null; }
        public static function own_order_code(int $order_id): ?string { self::$calls[] = 'own_order_code'; return self::$own[$order_id] ?? null; }
        public static function own_subscription_code(int $subscription_id): ?string { return null; }
    }
    /** A plugin too old to have the read-back method. */
    final class YSTcatDeliveryTimeOld {
        public static function is_ready(): bool { return true; }
        public static function remember_order(int $order_id, string $code): bool { return true; }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');

    use YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTime as Tcat;
    use YangSheep\YsCartWooImport\YsCart\YSCwciDeliveryTime as Time;

    require dirname(__DIR__, 2) . '/src/YsCart/YSCwciDeliveryTime.php';
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function tcat_reset(array $orders = [], array $subscriptions = []): void {
        Tcat::$ready = true; Tcat::$codes = ['order' => $orders, 'subscription' => $subscriptions]; Tcat::$calls = []; Tcat::$writeOk = true; Tcat::$throw = false;
    }
    $customer = '可收貨時間';
    $customerHome = '可收貨時間限宅配運送';
    $tcat = '_wpbr_tcat_delivery_time';

    // ── the text the customer picked ──
    check(Time::fromText('13時前') === '01' && Time::fromText('14~18時') === '02' && Time::fromText('不指定') === '04', 'D1 the three source texts');
    check(Time::fromText('14～18時') === '02' && Time::fromText('14〜18時') === '02' && Time::fromText(' 14 ~ 18 時 ') === '02'
        && Time::fromText('１４～１８時') === '02' && Time::fromText("13\u{3000}時前") === '01' && Time::fromText('１３時前') === '01',
        'D2 half- or full-width tilde and digits, with or without spaces (half- and full-width)');
    check(Time::fromText('14-18時') === null && Time::fromText('下午') === null && Time::fromText('') === null && Time::fromText(13) === null && Time::fromText(null) === null,
        'D3 anything else is not read as a time');

    // ── the code ──
    check(Time::code([$customer => '13時前', $tcat => '02']) === '01', 'D4 the customer picked before 13: that, not the Black Cat code');
    check(Time::code([$customer => '14~18時', $tcat => '01']) === '02', 'D5 the customer picked 14 to 18: that');
    check(Time::code([$customer => '不指定', $tcat => '02']) === '02' && Time::code([$customer => '', $tcat => '01']) === '01',
        'D6 no time picked by the customer ("不指定" or empty): the Black Cat code');
    check(Time::code([$customerHome => '14~18時', $tcat => '01']) === '02', 'D7 the other checkout-field name counts as the customer pick');
    check(Time::code([$customer => '不指定', $customerHome => '13時前']) === '01', 'D8 either customer field with a time is used');
    check(Time::code([$tcat => '04']) === '04' && Time::code([$tcat => ' 02 ']) === '02', 'D9 only the Black Cat code: that one (01, 02 or 04)');
    check(Time::code([$tcat => '03']) === null && Time::code([$tcat => 1]) === null && Time::code([$customer => '不指定']) === null
        && Time::code([]) === null && Time::code(null) === null && Time::code('13時前') === null,
        'D10 nothing usable: no code');

    // ── writing through the Black Cat plugin ──
    tcat_reset();
    $r = Time::apply('order', 501, null, null, false);
    check($r === ['result' => 'missing', 'remember' => null] && Tcat::$calls === [], 'A1 no time on the old site: the plugin is not called');
    $r = Time::apply('order', 501, '01', '02', false, class: '\\YangSheep\\YSCartTcat\\Shipping\\NoSuchClass');
    check($r === ['result' => 'tcat_missing', 'remember' => '02'], 'A2 the Black Cat plugin is not installed: nothing written, the record kept');
    $r = Time::apply('order', 501, '01', null, false, class: '\\YangSheep\\YSCartTcat\\Shipping\\YSTcatDeliveryTimeOld');
    check($r === ['result' => 'tcat_outdated', 'remember' => null], 'A3 a plugin without the methods: too old, nothing written');
    tcat_reset(); Tcat::$ready = false;
    $r = Time::apply('order', 501, '01', null, false);
    check($r === ['result' => 'tcat_not_ready', 'remember' => null] && Tcat::$calls === ['is_ready'], 'A4 the plugin table not upgraded: nothing read or written');

    tcat_reset();
    $r = Time::apply('order', 501, '01', null, false);
    check($r === ['result' => 'imported', 'remember' => '01'] && Tcat::$codes['order'] === [501 => '01'] && in_array('remember_order 501 01', Tcat::$calls, true),
        'A5 nothing on the new site: written, and remembered as what the import wrote');
    tcat_reset([501 => '01']);
    $r = Time::apply('order', 501, '01', '01', true);
    check($r === ['result' => 'unchanged', 'remember' => '01'] && !in_array('remember_order 501 01', Tcat::$calls, true), 'A6 already the same, written by the import: not written again');
    tcat_reset([501 => '01']);
    $r = Time::apply('order', 501, '01', null, true);
    check($r === ['result' => 'unchanged', 'remember' => '01'] && in_array('remember_order 501 01', Tcat::$calls, true),
        'A6b the same value read back but not written by the import (it may come from the subscription): written once so the order has its own');
    tcat_reset([501 => '01']); Tcat::$writeOk = false;
    $r = Time::apply('order', 501, '01', null, true);
    check($r === ['result' => 'write_failed', 'remember' => null], 'A6c that write refused: write_failed, nothing remembered');
    tcat_reset([501 => '01']);
    $r = Time::apply('order', 501, '02', '01', false);
    check($r === ['result' => 'updated', 'remember' => '02'] && Tcat::$codes['order'][501] === '02', 'A7 the import wrote it, the new site left it, the old site changed: follows the old site');
    tcat_reset([501 => '01']);
    $r = Time::apply('order', 501, '02', '01', true);
    check($r === ['result' => 'kept_existing', 'remember' => '01'] && Tcat::$codes['order'][501] === '01', 'A8 the same in fill-only mode: kept');
    tcat_reset([501 => '04']);
    $r = Time::apply('order', 501, '02', '01', false);
    check($r === ['result' => 'kept_existing', 'remember' => '01'] && Tcat::$codes['order'][501] === '04', 'A9 changed on the new site (not what the import wrote): kept');
    tcat_reset([501 => '04']);
    $r = Time::apply('order', 501, '02', null, false);
    check($r === ['result' => 'kept_existing', 'remember' => null] && Tcat::$codes['order'][501] === '04', 'A10 a value the import never wrote: kept');
    tcat_reset(); Tcat::$writeOk = false;
    $r = Time::apply('order', 501, '01', null, false);
    check($r === ['result' => 'write_failed', 'remember' => null], 'A11 the plugin did not store it: write_failed, nothing remembered');
    tcat_reset(); Tcat::$throw = true;
    $r = Time::apply('order', 501, '01', null, false);
    check($r === ['result' => 'write_failed', 'remember' => null], 'A12 an exception from the plugin never stops the import');
    tcat_reset([], [77 => '02']);
    $r = Time::apply('subscription', 77, '01', '02', false);
    check($r === ['result' => 'updated', 'remember' => '01'] && in_array('subscription_code 77', Tcat::$calls, true) && in_array('remember_subscription 77 01', Tcat::$calls, true)
        && Tcat::$codes['order'] === [], 'A13 subscriptions use the subscription methods and ids');
    tcat_reset();
    $r = Time::apply('order', 0, '01', null, false);
    check($r['result'] === 'write_failed' && Tcat::$calls === [], 'A14 no new-site id: nothing called');
    tcat_reset([501 => '04']);
    $r = Time::apply('order', 501, '02', null, false, true);
    check($r === ['result' => 'imported', 'remember' => '02'] && Tcat::$codes['order'][501] === '02' && !in_array('order_code 501', Tcat::$calls, true),
        'A15 created by this import: its own value is written without reading back (a value read back could only come from elsewhere)');
    tcat_reset([501 => '04']);
    $r = Time::apply('order', 501, '02', null, true, true);
    check($r['result'] === 'imported' && Tcat::$codes['order'][501] === '02', 'A16 created by this import, fill-only or not');
    tcat_reset(); Tcat::$ready = false;
    $r = Time::apply('subscription', 77, '02', null, false, true);
    check($r === ['result' => 'tcat_not_ready', 'remember' => null] && Tcat::$codes['subscription'] === [], 'A17 created by this import, the plugin table not upgraded: nothing written');

    // ── a newer plugin that can read a row's own value ──
    $own = '\\YangSheep\\YSCartTcat\\Shipping\\YSTcatDeliveryTimeOwn';
    \YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTimeOwn::reset([], [501 => '02']);
    $r = Time::apply('order', 501, '01', null, false, class: $own);
    check($r === ['result' => 'imported', 'remember' => '01'] && \YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTimeOwn::$calls === ['own_order_code', 'write 501 01'],
        'E1 a value only inherited from the subscription: the own read finds none, the order gets its own (order_code not used)');
    \YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTimeOwn::reset([501 => '01']);
    $r = Time::apply('order', 501, '01', null, false, class: $own);
    check($r === ['result' => 'unchanged', 'remember' => '01'] && !in_array('write 501 01', \YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTimeOwn::$calls, true),
        'E2 its own value is already the same: nothing written');
    \YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTimeOwn::reset([501 => '04']);
    $r = Time::apply('order', 501, '01', null, false, class: $own);
    check($r === ['result' => 'kept_existing', 'remember' => null], 'E3 its own value set on the new site, never by the import: kept');
    \YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTimeOwn::reset([501 => '01']);
    $r = Time::apply('order', 501, '02', '01', false, class: $own);
    check($r === ['result' => 'updated', 'remember' => '02'] && \YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTimeOwn::$own[501] === '02', 'E4 its own value is what the import wrote, the old site changed: follows');

    echo "Delivery time: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
