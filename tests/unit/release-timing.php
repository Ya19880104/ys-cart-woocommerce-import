<?php
/**
 * The list before `subscription-release` reads the core's renewal timing the way the core's own scheduler does: a core with the
 * renewal settlement schedule (3.0.6 on) answers through it (its defaults, the 0 to 30 cap, the charge anchored to the due date when
 * neither setting was saved); the line says when the renewal created on the next hourly run is charged. Stand-in core classes only.
 *   php -n tests/unit/release-timing.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $kind): string { return '2026-12-15 14:00:00'; }
}

namespace YangSheep\Ecommerce\Services\Subscription {
    /** The core's timing readers (3.0.6 on). */
    final class YSSubscriptionSettlementSchedule {
        public static mixed $lead = '3';
        public static mixed $delay = '3';
        public static bool $anchored = true;
        public static bool $throw = false;
        public static function renewal_days_before_setting(?object $ec = null): mixed {
            if (self::$throw) { throw new \RuntimeException('SQLSTATE timing-secret'); }
            return self::$lead;
        }
        public static function charge_days_after_setting(?object $ec = null): mixed { return self::$delay; }
        public static function charge_anchored_to_due(?object $ec = null): bool { return self::$anchored; }
    }
}

namespace YangSheep\Ecommerce {
    /** An older reading that must not be used when the schedule is there. */
    final class YSEcommerce {
        public static function get_instance(): self { return new self(); }
        public function get_setting(string $key, mixed $default = null): mixed { return '7'; }
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionSettlementSchedule as Schedule;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate as Gate;

    $root = dirname(__DIR__, 2);
    foreach (['Subscriptions/YSCwciFirstPeriod.php', 'Subscriptions/YSCwciImportGate.php', 'Cli/YSCwciTokenCommand.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $line = static function (?array $timing): string {
        $method = new \ReflectionMethod(\YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand::class, 'soonLine');
        return (string)$method->invoke(null, [702 => ['amount_cents' => 85050, 'currency' => 'TWD']], 2, $timing);
    };
    $set = static function (mixed $lead, mixed $delay, bool $anchored): void { Schedule::$lead = $lead; Schedule::$delay = $delay; Schedule::$anchored = $anchored; Schedule::$throw = false; };

    $set('3', '3', true);
    $t = Gate::renewalTiming();
    check($t === ['lead' => 3, 'delay' => 3, 'anchored' => true], 'RT1 neither setting saved: the core answers 3 and 3 with the charge anchored to the due date (not the older reading)');
    check(str_contains($line($t), 'Due within 3 day(s) after release') && str_contains($line($t), 'charges it on its next payment date): 1 of 2 subscription(s), total 850.50 TWD.'),
        'RT1 the line says the renewal is charged on its next payment date');
    check(!str_contains($line($t), 'manual'), 'RT1 no manual renewal among them: nothing said about manual renewals');
    $manual = (string)(new \ReflectionMethod(\YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand::class, 'soonLine'))->invoke(null,
        [702 => ['amount_cents' => 85050, 'currency' => 'TWD', 'manual' => false], 703 => ['amount_cents' => 100, 'currency' => 'TWD', 'manual' => true]], 3, $t);
    check(str_contains($manual, '2 of 3 subscription(s), total 851.50 TWD. 1 of them are manual renewals: an order to pay is created, no card is charged.'),
        'RT1b the manual renewals among them are counted apart: an order to pay, no card charged');
    $set('0', '0', false);
    $t = Gate::renewalTiming();
    check($t === ['lead' => 0, 'delay' => 0, 'anchored' => false] && str_contains($line($t), 'Due within 0 day(s)') && str_contains($line($t), 'charges it at once'),
        'RT2 orders created on the due date and charged when created');
    $set('2', '5', false);
    check(str_contains($line(Gate::renewalTiming()), 'charges it 5 day(s) later'), 'RT3 saved settings: charged some days after the order is created');
    $set('3', '1', true);
    check(str_contains($line(Gate::renewalTiming()), 'charges it 2 day(s) before its next payment date, or at once when that time has passed'), 'RT4 anchored, less delay than lead');
    $set('1', '3', true);
    check(str_contains($line(Gate::renewalTiming()), 'charges it 2 day(s) after its next payment date'), 'RT5 anchored, more delay than lead');
    $set('45', 99, false);
    check(Gate::renewalTiming() === ['lead' => 30, 'delay' => 30, 'anchored' => false], 'RT6 values above the core\'s cap of 30 days read as 30, as the scheduler clamps them');
    $set('x', '0', false);
    check(Gate::renewalTiming() === null, 'RT7 a value that is not a whole number cannot be read');
    $set('3', '-1', false);
    check(Gate::renewalTiming() === null, 'RT7 a negative value cannot be read');
    $set('3', '3', true); Schedule::$throw = true;
    check(Gate::renewalTiming() === null && str_contains($line(null), 'cannot be read'), 'RT8 a reader that throws: nothing is guessed, the line asks to check the settings');

    echo "Release timing: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
