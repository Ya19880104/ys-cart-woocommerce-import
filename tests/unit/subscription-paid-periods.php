<?php
/**
 * The core (YS CART 3.0.7 or later) asks how many periods an imported subscription was paid on the old site
 * (ys_ec_subscription_prior_paid_periods) for its minimum paid periods before a customer may cancel. The plugin answers
 * from the import map: one map row with a recorded number. Anything else leaves the answer as it was (the core then
 * treats the subscription as having no earlier periods). Fake map repository; no WordPress.
 *   php -n tests/unit/subscription-paid-periods.php
 */
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database {
    final class MapRepository {
        public static array $rows = [];
        public static bool $throws = false;
        public static array $asked = [];
        public function findAllByTarget(string $entity, string $targetType, int $targetId, int $limit = 20): array {
            self::$asked[] = [$entity, $targetType, $targetId];
            if (self::$throws) { throw new \RuntimeException('read failed'); }
            return self::$rows[$targetId] ?? [];
        }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    use YangSheep\YsCartWooImport\Database\MapRepository as Maps;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate as Gate;

    $root = dirname(__DIR__, 2);
    require $root . '/src/YsCart/YSCwciDeliveryTime.php';
    require $root . '/src/Subscriptions/YSCwciSubscriptionNote.php';
    require $root . '/src/Subscriptions/YSCwciSubscriptionImporter.php';
    require $root . '/src/Subscriptions/YSCwciFirstPeriod.php';
require $root . '/src/Subscriptions/YSCwciImportGate.php';
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void { $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; }
    $has = method_exists(Gate::class, 'priorPaidPeriods') && method_exists(Gate::class, 'paidPeriods');
    check($has, 'PA0 the import gate adapter answers the paid periods');
    if (!$has) { echo "Subscription paid periods: {$pass} PASS / {$fail} FAIL\n"; exit(1); }
    $row = static fn (array $extra): object => (object)['id' => 1, 'extra_json' => json_encode($extra)];

    check(Gate::PRIOR_PERIODS_FILTER === 'ys_ec_subscription_prior_paid_periods', 'PA1 the filter is the one the core asks');
    Maps::$rows = [701 => [$row(['paid_periods' => 3, 'import_gate' => 'held'])]];
    check(Gate::priorPaidPeriods(null, 701, (object)['id' => 701]) === 3 && Maps::$asked === [['subscription', 'ys_subscription', 701]],
        'PA2 one map row with a recorded number: that number (looked up by the new subscription number)');
    Maps::$rows = [701 => [$row(['paid_periods' => 0])]];
    check(Gate::priorPaidPeriods(null, 701, null) === 0, 'PA3 zero is an answer too');
    check(Gate::priorPaidPeriods(5, 701, null) === 5 && Gate::priorPaidPeriods('2', 701, null) === '2', 'PA4 an answer another plugin gave is kept');
    Maps::$rows = [];
    check(Gate::priorPaidPeriods(null, 702, null) === null, 'PA5 a subscription the plugin did not import: no answer');
    Maps::$rows = [701 => [$row(['import_gate' => 'held'])]];
    check(Gate::priorPaidPeriods(null, 701, null) === null, 'PA6 imported from an earlier package without the number: no answer');
    Maps::$rows = [701 => [$row(['paid_periods' => 3]), $row(['paid_periods' => 4])]];
    check(Gate::priorPaidPeriods(null, 701, null) === null, 'PA7 two map rows for one subscription: no answer (cannot tell which)');
    foreach ([-1, '3', 1000000, 2.5] as $bad) {
        Maps::$rows = [701 => [$row(['paid_periods' => $bad])]];
        check(Gate::priorPaidPeriods(null, 701, null) === null, 'PA8 a recorded value that is not a whole number from 0 to 999999: no answer (' . json_encode($bad) . ')');
    }
    Maps::$throws = true;
    check(Gate::priorPaidPeriods(null, 701, null) === null, 'PA9 the map cannot be read: no answer, no error');
    Maps::$throws = false;
    Maps::$asked = [];
    check(Gate::priorPaidPeriods(null, 0, null) === null && Maps::$asked === [], 'PA10 no subscription number: no answer, the map is not read');
    check(Gate::paidPeriods(['paid_periods' => 7]) === 7 && Gate::paidPeriods(['paid_periods' => 0]) === 0 && Gate::paidPeriods([]) === null
        && Gate::paidPeriods(['paid_periods' => '7']) === null && Gate::paidPeriods(['paid_periods' => 999999]) === 999999 && Gate::paidPeriods(['paid_periods' => 1000000]) === null,
        'PA11 the number in a package row: a whole number from 0 to 999999, otherwise none');
    $plugin = (string)file_get_contents($root . '/src/Plugin.php');
    check(str_contains($plugin, "add_filter(YSCwciImportGate::PRIOR_PERIODS_FILTER, [YSCwciImportGate::class, 'priorPaidPeriods'], 10, 3);"),
        'PA12 the plugin answers the filter (an older core never asks, so nothing changes there)');

    echo "Subscription paid periods: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
