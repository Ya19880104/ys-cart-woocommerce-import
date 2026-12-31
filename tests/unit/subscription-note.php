<?php
/**
 * The subscription's own customer note: the export carries the Woo subscription's customer note (never the first
 * order's), the import writes it through the core 3.0.7 note service while the subscription is in the import gate.
 * A core without it, or with the column not ready, writes nothing and the result says why. Imported again, the note
 * on the new site is read back and compared with what the import wrote (a hash in the map, never the text):
 * empty is filled; still the imported one and held follows the old site; anything else is kept. Written but stopped
 * before the map kept it: the next import keeps the record without writing again. Fakes only.
 *   php -n tests/unit/subscription-note.php
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Services\Subscription {
    /** Stand-in for the core note service: stores normalized text per subscription id. */
    final class YSSubscriptionNote {
        public const MAX_LENGTH = 500;
        public static array $notes = [];
        public static array $calls = [];
        public static bool $ready = true;
        public static bool $refuse = false;
        public static function reset(array $notes = []): void { self::$notes = $notes; self::$calls = []; self::$ready = true; self::$refuse = false; }
        public static function schema_ready(): bool { return self::$ready; }
        public static function set(int $subscription_id, string $note): bool {
            self::$calls[] = "set {$subscription_id}";
            $clean = str_replace("\r\n", "\n", trim(strip_tags($note)));
            if (self::$refuse || mb_strlen($clean) > self::MAX_LENGTH) { return false; }
            self::$notes[$subscription_id] = $clean;
            return true;
        }
        public static function of(object $subscription): string { return self::$notes[(int)$subscription->id] ?? ''; }
    }
}

namespace YangSheep\Ecommerce\Models {
    /** Core subscription rows read back by id (null: no row). */
    final class YSSubscription {
        public static array $missing = [];
        public static bool $throw = false;
        /** The read that finds no row, counted from failAt() (0: none). */
        private static int $failAt = 0;
        private static int $reads = 0;
        public static function failAt(int $read): void { self::$failAt = $read; self::$reads = 0; }
        public static function find(int $id): ?object {
            if (self::$throw) { throw new \RuntimeException('read failed'); }
            if (++self::$reads === self::$failAt) { return null; }
            return in_array($id, self::$missing, true) ? null : (object)['id' => $id, 'soft_deleted_at' => null];
        }
    }
}

namespace YangSheep\Ecommerce\Services\Old {
    /** A core service without the methods. */
    final class YSSubscriptionNote { public static function set(int $id, string $note): bool { return true; } }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    function sanitize_textarea_field(string $text): string { return trim(strip_tags($text)); }

    use YangSheep\Ecommerce\Models\YSSubscription as Sub;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionNote as Core;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionNote as Note;

    require dirname(__DIR__, 2) . '/src/Subscriptions/YSCwciSubscriptionNote.php';
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $hash = static fn (string $text): string => hash('sha256', $text);

    check(Note::carried(['customer_note' => '']) && Note::carried(['customer_note' => null]) && !Note::carried([]), 'C1 a package carries the note when the key is there (an earlier version has no key)');

    Core::reset();
    $r = Note::apply(701, '請放管理室', null, true);
    check($r === ['result' => 'imported', 'remember' => $hash('請放管理室')] && Core::$notes === [701 => '請放管理室'], 'N1 an empty note on the new site: written, the hash of what the core stored remembered');
    Core::reset();
    $r = Note::apply(701, "第一行\r\n<b>第二行</b>", null, true);
    check($r['result'] === 'imported' && $r['remember'] === $hash("第一行\n第二行"), 'N2 the hash is of the text read back after the core cleaned it');
    Core::reset();
    $r = Note::apply(701, '', null, true);
    check($r === ['result' => 'missing', 'remember' => null] && Core::$calls === [], 'N3 no note on the old site and none on the new site: nothing called');
    $r = Note::apply(701, null, null, true);
    check($r['result'] === 'missing' && Core::$calls === [], 'N4 a null note is the same as none');

    Core::reset([701 => '請放管理室']);
    $r = Note::apply(701, '請放警衛室', $hash('請放管理室'), true);
    check($r === ['result' => 'updated', 'remember' => $hash('請放警衛室')] && Core::$notes[701] === '請放警衛室', 'N5 still the imported note, held, the old site changed it: follows the old site');
    Core::reset([701 => '請放管理室']);
    $r = Note::apply(701, '請放管理室', $hash('請放管理室'), true);
    check($r === ['result' => 'unchanged', 'remember' => $hash('請放管理室')], 'N6 the same note again: unchanged');
    Core::reset([701 => '店家改過']);
    $r = Note::apply(701, '請放警衛室', $hash('請放管理室'), true);
    check($r === ['result' => 'kept_existing', 'remember' => $hash('請放管理室')] && Core::$calls === [], 'N7 changed on the new site: kept, nothing written');
    Core::reset([701 => '請放管理室']);
    $r = Note::apply(701, '請放警衛室', $hash('請放管理室'), false);
    check($r === ['result' => 'kept_existing', 'remember' => $hash('請放管理室')] && Core::$calls === [], 'N8 released: a note there is never rewritten');
    Core::reset();
    $r = Note::apply(701, '請放警衛室', null, false);
    check($r['result'] === 'imported' && Core::$notes[701] === '請放警衛室', 'N9 released, the import never wrote one and the note is empty: filled');
    foreach (['released' => false, 'held' => true] as $where => $held) {
        Core::reset();
        $r = Note::apply(701, '請放管理室', $hash('請放管理室'), $held);
        check($r === ['result' => 'kept_existing', 'remember' => $hash('請放管理室')] && Core::$calls === [] && Core::$notes === [], "N9a {$where}: the imported note was cleared on the new site: never written back");
        $r = Note::apply(701, '請放警衛室', $hash('請放管理室'), $held);
        check($r['result'] === 'kept_existing' && Core::$calls === [] && Core::$notes === [], "N9b {$where}: cleared on the new site, the old site changed it later: still not written back");
        $r = Note::apply(701, '', $hash('請放管理室'), $held);
        check($r === ['result' => 'missing', 'remember' => $hash('請放管理室')] && Core::$calls === [], "N9c {$where}: empty on both sites: nothing written, the record is kept");
    }
    Core::reset([701 => '請放管理室']);
    $r = Note::apply(701, '', $hash('請放管理室'), true);
    check($r === ['result' => 'updated', 'remember' => null] && (Core::$notes[701] ?? '') === '', 'N10 the old site cleared it, the new site still has the imported one, held: cleared');
    Core::reset([701 => '店家寫的']);
    $r = Note::apply(701, '', null, true);
    check($r === ['result' => 'kept_existing', 'remember' => null] && Core::$calls === [], 'N11 the old site has none, the new site has its own: kept');
    Core::reset([701 => '請放管理室']);
    $r = Note::apply(701, '請放警衛室', null, true);
    check($r['result'] === 'kept_existing' && Core::$calls === [], 'N12 a note the import never wrote: kept');
    foreach (['held' => true, 'released' => false] as $where => $held) {
        Core::reset([701 => '請放管理室']);
        $r = Note::apply(701, '請放管理室', null, $held);
        check($r === ['result' => 'unchanged', 'remember' => $hash('請放管理室')] && Core::$calls === [], "N13 {$where}: written, but stopped before the map kept it: the next import keeps the record and writes nothing");
        Core::$notes = [];
        $r = Note::apply(701, '請放管理室', $r['remember'], $held);
        check($r['result'] === 'kept_existing' && Core::$notes === [] && Core::$calls === [], "N13a {$where}: cleared on the new site after that: never written back");
    }
    Core::reset([701 => "第一行\n第二行"]);
    $r = Note::apply(701, " 第一行\r\n<b>第二行</b> ", null, true);
    check($r === ['result' => 'unchanged', 'remember' => $hash("第一行\n第二行")] && Core::$calls === [], 'N13b compared after the same cleaning as the core');
    Core::reset(); Sub::failAt(2);
    $r = Note::apply(701, "第一行\r\n<b>第二行</b>", null, true);
    check($r === ['result' => 'imported', 'remember' => $hash("第一行\n第二行")], 'N14 written but the row cannot be read back: the record is of the cleaned text, never dropped');
    Core::reset([701 => '請放管理室']); Sub::failAt(2);
    $r = Note::apply(701, '請放警衛室', $hash('請放管理室'), true);
    check($r === ['result' => 'updated', 'remember' => $hash('請放警衛室')], 'N14a followed the old site but cannot be read back: the new text is recorded');
    Core::reset([701 => '請放管理室']); Sub::failAt(2);
    $r = Note::apply(701, '', $hash('請放管理室'), true);
    check($r === ['result' => 'updated', 'remember' => null], 'N14b the old site cleared it and it cannot be read back: no record');
    Sub::failAt(0);

    Core::reset();
    $r = Note::apply(701, str_repeat('長', 501), null, true);
    check($r === ['result' => 'too_long', 'remember' => null] && Core::$notes === [], 'L1 longer than 500 characters: the core refuses it, never cut short, too_long');
    Core::reset();
    $r = Note::apply(701, str_repeat('長', 500), null, true);
    check($r['result'] === 'imported', 'L2 exactly 500 characters: written');
    Core::reset(); Core::$refuse = true;
    $r = Note::apply(701, '請放管理室', null, true);
    check($r === ['result' => 'write_failed', 'remember' => null], 'L3 refused for another reason: write_failed');

    $r = Note::apply(701, '請放管理室', null, true, '\\YangSheep\\Ecommerce\\Services\\Subscription\\NoSuchNote');
    check($r === ['result' => 'note_core_missing', 'remember' => null], 'K1 a core without the note service: nothing written');
    $r = Note::apply(701, '請放管理室', $hash('x'), true, '\\YangSheep\\Ecommerce\\Services\\Old\\YSSubscriptionNote');
    check($r === ['result' => 'note_core_missing', 'remember' => $hash('x')], 'K2 a service without the methods is the same; the record is kept');
    Core::reset(); Core::$ready = false;
    $r = Note::apply(701, '請放管理室', null, true);
    check($r === ['result' => 'note_not_ready', 'remember' => null] && Core::$calls === [], 'K3 the column not ready: nothing written');
    Core::reset(); Sub::$missing = [701];
    $r = Note::apply(701, '請放管理室', null, true);
    check($r === ['result' => 'note_read_failed', 'remember' => null] && Core::$calls === [], 'K4 the subscription row cannot be read: nothing written');
    Sub::$missing = []; Sub::$throw = true;
    $r = Note::apply(701, '請放管理室', null, true);
    check($r['result'] === 'note_read_failed', 'K5 an exception while reading never stops the import');
    Sub::$throw = false;

    echo "Subscription note: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
