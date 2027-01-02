<?php
/**
 * Member roles: which accounts the customer export takes (by capability, not by role name; an option can name roles),
 * the report per role, the roles in the package, and what the import does with them (an existing, plain role is added
 * to accounts the import created; a missing one is not created and is listed).
 * Fake WordPress user objects, a fake package writer and job repository; no database.
 *   php -n tests/unit/customer-roles.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['user_meta'] = [];
    function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['user_meta'][$id][$key] ?? ''; }
    function user_can(object|int $user, string $cap): bool {
        $user = is_object($user) ? $user : ($GLOBALS['accounts'][$user] ?? null);
        return is_object($user) && in_array($cap, $user->allcaps ?? [], true);
    }
    /** Roles on the new site: name => capabilities. */
    $GLOBALS['site_roles'] = [];
    function get_role(string $role): ?object { return isset($GLOBALS['site_roles'][$role]) ? (object)['name' => $role, 'capabilities' => $GLOBALS['site_roles'][$role]] : null; }
    function get_user_by(string $field, mixed $value): object|false { return $GLOBALS['accounts'][(int)$value] ?? false; }
    /** Orders and subscriptions on the source site, by account id (only asked for accounts without a role). */
    $GLOBALS['orders_of'] = [9 => [501, 502]];
    $GLOBALS['subs_of'] = [11 => true];
    $GLOBALS['history_queries'] = [];
    function wc_get_orders(array $args): array {
        $GLOBALS['history_queries'][] = ['orders', $args];
        return array_slice($GLOBALS['orders_of'][(int)($args['customer_id'] ?? 0)] ?? [], 0, max(1, (int)($args['limit'] ?? 10)));
    }
    function wcs_user_has_subscription(int $userId = 0, string|int $productId = '', string|array $status = 'any'): bool {
        $GLOBALS['history_queries'][] = ['subscriptions', [$userId, $productId, $status]];
        return $GLOBALS['subs_of'][$userId] ?? false;
    }

    final class WP_User {
        public array $roles;
        public function __construct(public int $ID, array $roles, public array $allcaps = [], public string $user_email = '', public string $user_login = 'u',
            public string $display_name = 'U', public string $user_registered = '2020-01-01 00:00:00', public string $user_pass = '') {
            $this->roles = $roles;
            $this->user_email = $user_email !== '' ? $user_email : "u{$ID}@example.invalid";
        }
        public bool $refuseAdd = false;
        public function add_role(string $role): void { if (!$this->refuseAdd && !in_array($role, $this->roles, true)) { $this->roles[] = $role; } }
    }
    final class WP_User_Query {
        public static array $users = [];
        public static array $args = [];
        public function __construct(private array $query) { self::$args[] = $query; }
        public function get_results(): array {
            return array_slice(self::$users, ($this->query['paged'] - 1) * $this->query['number'], $this->query['number']);
        }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageWriter {
        public static array $lines = [];
        public function appendJsonLine(string $packageId, string $file, array $row): void { self::$lines[] = $row; }
    }
}

namespace YangSheep\YsCartWooImport\Database {
    final class JobRepository {
        public static array $cursor = [];
        public static array $progress = [];
        public function updateProgressAndCursor(int $jobId, array $progress, array $cursor): void { self::$progress = $progress; self::$cursor = $cursor; }
    }
    final class ErrorRepository {
        public static array $rows = [];
        public function record(int $jobId, string $entity, string $sourceId, string $message, array $context = []): void {
            self::$rows[] = ['entity' => $entity, 'source_id' => $sourceId, 'message' => $message, 'context' => $context];
        }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Database\ErrorRepository;
    use YangSheep\YsCartWooImport\Database\JobRepository;
    use YangSheep\YsCartWooImport\Packages\PackageWriter;
    use YangSheep\YsCartWooImport\Rest\YSCwciImportOptions;
    use YangSheep\YsCartWooImport\Woo\CustomerExporter;
    use YangSheep\YsCartWooImport\YsCart\YSCwciCustomerRoles as Roles;
    use YangSheep\YsCartWooImport\YsCart\YSCwciPasswordImport;

    $root = dirname(__DIR__, 2);
    foreach (['Database/YSCwciFieldReport.php', 'Tokens/YSCwciTokenPicker.php', 'Woo/YSCwciSourceFields.php', 'Woo/CustomerExporter.php', 'Rest/YSCwciImportOptions.php',
        'YsCart/YSCwciPasswordImport.php', 'YsCart/YSCwciCustomerRoles.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!class_exists(Roles::class) || !method_exists(CustomerExporter::class, 'skipReason')) {
        echo "Customer roles: 0 PASS / 1 FAIL\n";
        exit(1);
    }

    // ── E the export ──
    $people = [
        new WP_User(1, ['administrator'], ['manage_options', 'manage_woocommerce', 'read']),
        new WP_User(2, ['shop_manager'], ['manage_woocommerce', 'read']),
        new WP_User(3, ['customer'], ['read']),
        new WP_User(4, ['subscriber'], ['read']),
        new WP_User(5, ['vip'], ['read']),
        new WP_User(6, ['twovip'], ['read']),
        new WP_User(7, ['mwt_kol', 'customer'], ['read']),
        new WP_User(8, ['editor_custom'], ['manage_options', 'read']),
        new WP_User(9, [], []),
        new WP_User(10, [], []),
        new WP_User(11, [], []),
        new WP_User(12, ['VIP Member'], ['read']),
        new WP_User(13, ['會員'], ['read']),
    ];
    // Batches of 5 by default (E3b uses 7 so the last batch also has accounts left out): the success count has to be the number written.
    $run = static function (array $options, int $max = 5) use ($people): array {
        WP_User_Query::$users = $people; WP_User_Query::$args = [];
        PackageWriter::$lines = []; ErrorRepository::$rows = []; JobRepository::$cursor = [];
        $cursor = [];
        $exporter = new CustomerExporter();
        for ($i = 0; $i < 10; $i++) {
            $out = $exporter->exportBatch(5, $options + ['package_id' => str_repeat('a', 32)], $cursor, ['max_rows' => $max]);
            $cursor = JobRepository::$cursor;
            if ($out['done']) { break; }
        }
        return [array_map(static fn (array $row): string => $row['source_id'], PackageWriter::$lines), $cursor, ErrorRepository::$rows];
    };
    [$ids, $cursor, $rows] = $run([]);
    check($ids === ['3', '4', '5', '6', '7', '9', '11', '12', '13'], 'E1 by default every account is exported except those who can manage the site or the shop (also a custom role with manage_options) and those without a role, orders or subscriptions');
    check(!isset(WP_User_Query::$args[0]['role__in']) && !isset(WP_User_Query::$args[0]['role']), 'E2 the query no longer limits to customer and subscriber');
    check(($cursor['success'] ?? null) === 9 && JobRepository::$progress['success_count'] === 9 && ($cursor['processed'] ?? null) === 13,
        'E3 success is the number exported (the manifest count), processed is every account read');
    $byRole = [];
    foreach ($rows as $row) { if (($row['context']['field'] ?? '') === 'customer_export_role') { $byRole[$row['context']['role']] = $row; } }
    check(($byRole['administrator']['context']['counts'] ?? null) === ['can_manage_site' => 1] && ($byRole['shop_manager']['context']['counts'] ?? null) === ['can_manage_shop' => 1]
        && ($byRole['vip']['context']['counts'] ?? null) === ['exported' => 1] && ($byRole['customer']['context']['counts'] ?? null) === ['exported' => 2]
        && ($byRole['']['context']['counts'] ?? null) === ['exported' => 2, 'no_role_no_history' => 1], 'E4 the report counts per role, across batches; an account with two roles counts under each');
    check(str_contains($byRole['administrator']['message'] ?? '', '會員角色 administrator：匯出 0 位；略過 1 位（能管理網站 1 位）')
        && str_contains($byRole['vip']['message'] ?? '', '會員角色 vip：匯出 1 位；略過 0 位'),
        'E5 one sentence per role: exported, skipped and why');
    check(($rows[0]['entity'] ?? '') === 'field_summary' && str_contains($rows[0]['message'] ?? '', '依權限判斷') && str_contains($rows[0]['message'] ?? '', '其他角色都匯出')
        && str_contains($rows[0]['message'] ?? '', '沒有角色的帳號只匯出有訂單或訂閱的'),
        'E6 a lead sentence says how accounts are chosen');
    // L4：沒有角色的帳號：有訂單或訂閱的照一般顧客匯出（帶原密碼），兩樣都沒有的預設不匯出；報告兩個數字各一行。
    $noRole = array_values(array_filter($rows, static fn (array $row): bool => in_array($row['context']['field'] ?? '', ['customer_export_role', 'customer_export_no_role'], true)
        && ($row['context']['role'] ?? '') === ''));
    check(count($noRole) === 2 && ($noRole[0]['message'] ?? '') === '沒有角色、有訂單或訂閱的帳號：匯出 2 位，到新站照一般顧客建立、帶原密碼。舊站會員編號：9、11。'
        && ($noRole[1]['message'] ?? '') === '沒有角色、也沒有訂單或訂閱的帳號：1 位，不匯出（WordPress 把帳號改成「沒有角色」常是用來停用帳號）。舊站會員編號：10。'
        && ($noRole[1]['context']['counts'] ?? null) === ['no_role_no_history' => 1], 'E12 accounts without a role: two lines, one count each, with the old member ids (no names)');
    check(($byRole['VIP Member']['context']['counts'] ?? null) === ['exported' => 1] && str_contains($byRole['VIP Member']['message'] ?? '', '會員角色 VIP Member：匯出 1 位')
        && ($byRole['?']['context']['counts'] ?? null) === ['exported' => 1] && str_contains($byRole['?']['message'] ?? '', '角色代號認不得的帳號：匯出 1 位；略過 0 位')
        && !str_contains(json_encode($rows, JSON_UNESCAPED_UNICODE), '會員角色 會員'),
        'E18 a role code with capitals or a space inside is read; an account whose roles cannot be read is not taken for one without a role, it is exported and counted on its own line (the code is not printed)');
    $lines = array_column(PackageWriter::$lines, 'roles', 'source_id');
    check(($lines['12'] ?? null) === ['VIP Member'] && ($lines['13'] ?? null) === [], 'E19 the package carries the role with capitals and a space; an unreadable one is left out');
    check(($cursor['no_role_ids']['exported']['ids'] ?? null) === [9, 11] && ($cursor['no_role_ids']['no_role_no_history']['ids'] ?? null) === [10],
        'E20 the ids are carried across batches in the cursor');
    $note = new ReflectionMethod(CustomerExporter::class, 'noteNoRole');
    $tail = new ReflectionMethod(CustomerExporter::class, 'idTail');
    $read = new ReflectionMethod(CustomerExporter::class, 'noRoleIds');
    $set = ['ids' => range(1, CustomerExporter::NO_ROLE_ID_MAX), 'more' => 0];
    $args = [&$set, 9001];
    $note->invokeArgs(null, $args);
    $note->invokeArgs(null, [&$set, 0]);
    $again = $read->invoke(null, ['no_role_ids' => ['exported' => ['ids' => range(1, CustomerExporter::NO_ROLE_ID_MAX + 2), 'more' => 3], 'no_role_no_history' => 'x']]);
    check(CustomerExporter::NO_ROLE_ID_MAX === 200 && count($set['ids']) === 200 && $set['more'] === 1 && str_ends_with($tail->invoke(null, $set), '、200，另有 1 位沒列。')
        && $tail->invoke(null, ['ids' => [], 'more' => 0]) === '' && count($again['exported']['ids']) === 200 && $again['exported']['more'] === 5
        && $again['no_role_no_history'] === ['ids' => [], 'more' => 0], 'E21 up to 200 ids per line, the rest counted ("另有 N 位沒列"); a bad cursor reads as none');
    // 620 位沒有角色（6 位數的編號）：一行列 200 個，句尾寫得出「另有 420 位沒列」，整句在報告一句的上限 2000 字內（不會被切）。
    $many = ['ids' => [], 'more' => 0];
    foreach (range(100000, 100619) as $id) { $manyArgs = [&$many, $id]; $note->invokeArgs(null, $manyArgs); }
    $manyTail = (string)$tail->invoke(null, $many);
    check(count($many['ids']) === 200 && $many['more'] === 420 && str_ends_with($manyTail, '、100199，另有 420 位沒列。')
        && mb_strlen('沒有角色、也沒有訂單或訂閱的帳號：620 位，不匯出（WordPress 把帳號改成「沒有角色」常是用來停用帳號）。' . $manyTail) < 2000,
        'E21b 620 accounts without a role: 200 ids in the line and the count of the rest at its end, well inside the 2000-character line');
    // E21c：九位數的會員編號，200 個放不進一句（約 2,000 字）：分成幾列，每列都是整句（人數、說明、沒列的人數），每個編號都看得到。
    $reportNoRole = new ReflectionMethod(CustomerExporter::class, 'reportNoRole');
    ErrorRepository::$rows = [];
    $nine = range(100000001, 100000200);
    $reportNoRole->invoke(null, new ErrorRepository(), 5, ['exported' => 205], [], ['exported' => ['ids' => $nine, 'more' => 5], 'no_role_no_history' => ['ids' => [], 'more' => 0]]);
    $exportedRows = array_values(array_filter(ErrorRepository::$rows, static fn (array $r): bool => str_starts_with($r['message'], '沒有角色、有訂單或訂閱的帳號：')));
    $nineSeen = [];
    $nineWhole = count($exportedRows) >= 2;
    foreach ($exportedRows as $k => $r) {
        preg_match_all('/(?<!\d)1\d{8}(?!\d)/', $r['message'], $m);
        $nineSeen = array_merge($nineSeen, array_map('intval', $m[0]));
        $nineWhole = $nineWhole && mb_strlen($r['message']) <= 2000 && str_starts_with($r['message'], '沒有角色、有訂單或訂閱的帳號：匯出 205 位，到新站照一般顧客建立、帶原密碼。舊站會員編號：')
            && str_ends_with($r['message'], '，另有 5 位沒列。' . sprintf('（共 %d 列，這是第 %d 列）', count($exportedRows), $k + 1));
    }
    check($nineWhole && $nineSeen === $nine, 'E21c 200 nine-digit member ids are split over rows of at most 2000 characters, each a whole sentence; every id shows once');
    $noHistory = array_values(array_filter(ErrorRepository::$rows, static fn (array $r): bool => str_starts_with($r['message'], '沒有角色、也沒有訂單或訂閱的帳號：')));
    check(count($noHistory) === 1 && $noHistory[0]['message'] === '沒有角色、也沒有訂單或訂閱的帳號：0 位，不匯出（WordPress 把帳號改成「沒有角色」常是用來停用帳號）。',
        'E21c a line with no ids is one row as before');
    $raw = new ReflectionMethod(CustomerExporter::class, 'rawRoles');
    check($raw->invoke(null, new WP_User(99, ['', ' ', 'x', 7])) === ['x'] && $raw->invoke(null, new WP_User(98, [' ', ''])) === [],
        'E22 an empty or blank role entry is not a role');
    $counts = new ReflectionMethod(CustomerExporter::class, 'roleCounts');
    check($counts->invoke(null, ['roles' => ['?' => ['exported' => 1], 'VIP Member' => ['exported' => 2], '<b>' => ['exported' => 3], '' => ['no_role_no_history' => 4]]])
        === ['?' => ['exported' => 1], 'VIP Member' => ['exported' => 2], '' => ['no_role_no_history' => 4]], 'E23 the counts carried in the cursor keep the unreadable line and codes with a space');
    $asked = array_map(static fn (array $q): string => $q[0] . ':' . ($q[0] === 'orders' ? $q[1]['customer_id'] : $q[1][0]), $GLOBALS['history_queries']);
    check($asked === ['orders:9', 'orders:10', 'subscriptions:10', 'orders:11', 'subscriptions:11'], 'E13 only accounts without a role are looked up: orders first, then subscriptions');
    $orderArgs = $GLOBALS['history_queries'][0][1] ?? [];
    check(($orderArgs['limit'] ?? null) === 1 && ($orderArgs['return'] ?? null) === 'ids' && ($orderArgs['type'] ?? null) === 'shop_order' && ($GLOBALS['history_queries'][2][1][2] ?? null) === 'any',
        'E14 one order id is enough; any subscription status counts');
    check(($cursor['roles']['']['no_role_no_history'] ?? null) === 1, 'E15 the count is carried across batches in the cursor');
    check(!str_contains(json_encode($rows, JSON_UNESCAPED_UNICODE), '@example.invalid') && array_column($rows, 'source_id') === array_fill(0, count($rows), ''),
        'E7 the report names roles and counts only');
    $line = PackageWriter::$lines[4] ?? [];
    check(($line['source_id'] ?? '') === '7' && ($line['roles'] ?? null) === ['mwt_kol', 'customer'], 'E8 the package carries the roles of each account');

    $GLOBALS['history_queries'] = [];
    [$ids, $cursor, $rows] = $run(['roles' => ['vip', 'mwt_kol', 'administrator']]);
    check($ids === ['5', '7'], 'E9 roles named in the option: only accounts with one of them, and never one that can manage the site');
    check($GLOBALS['history_queries'] === [] && ($cursor['roles']['']['role_not_selected'] ?? null) === 3,
        'E16 with roles named, accounts without a role are simply not selected (no order lookup)');
    $noRoleLines = array_values(array_filter($rows, static fn (array $row): bool => ($row['context']['role'] ?? null) === ''));
    check(count($noRoleLines) === 1 && str_contains($noRoleLines[0]['message'] ?? '', '會員角色 （沒有角色）：匯出 0 位；略過 3 位（不在這次選的角色裡 3 位）'),
        'E17 and the report gives them the usual per-role line');
    // The job row names the accounts left out by their old member id: one set per reason, carried across batches.
    [, $left] = $run([]);
    check(($left['left_out'] ?? null) === ['can_manage_site' => ['ids' => [1, 8], 'more' => 0], 'can_manage_shop' => ['ids' => [2], 'more' => 0], 'no_role_no_history' => ['ids' => [10], 'more' => 0]],
        'E25 the ids of the accounts left out are kept in the cursor, by reason, across batches');
    [, $left] = $run(['roles' => ['vip']]);
    check(($left['left_out']['role_not_selected']['ids'] ?? null) === [3, 4, 6, 7, 9, 10, 11, 12, 13] && !isset($left['left_out']['no_role_no_history']) && !str_contains((string)json_encode($left), '@'),
        'E26 so are those outside the chosen roles; no name or email');
    if (method_exists(CustomerExporter::class, 'leftOut')) {
        $readLeft = new ReflectionMethod(CustomerExporter::class, 'leftOut');
        $noteLeft = new ReflectionMethod(CustomerExporter::class, 'noteLeftOut');
        $sets = [];
        foreach (range(1, 42) as $id) { $leftArgs = [&$sets, 'role_not_selected', $id]; $noteLeft->invokeArgs(null, $leftArgs); }
        $leftArgs = [&$sets, 'role_not_selected', 0]; $noteLeft->invokeArgs(null, $leftArgs);
        check(count($sets['role_not_selected']['ids'] ?? []) === 30 && ($sets['role_not_selected']['more'] ?? null) === 12, 'E27 thirty ids per reason, the others are counted');
        check($readLeft->invoke(null, ['left_out' => ['role_not_selected' => ['ids' => ['5', -1, 'x', 7], 'more' => '2'], 'made_up' => ['ids' => [1]], 'can_manage_site' => 'x']])
            === ['role_not_selected' => ['ids' => [5, 7], 'more' => 2]] && $readLeft->invoke(null, []) === [], 'E28 a cursor of an older version or a bad one reads as none');
    } else { check(false, 'E27 E28 the exporter keeps the ids of the accounts left out'); }
    [, $cursorBy4] = $run([], 7);
    check(($cursorBy4['success'] ?? null) === 9 && JobRepository::$progress['success_count'] === 9 && ($cursorBy4['processed'] ?? null) === 13,
        'E3b success is the number exported also when the last batch leaves an account out');
    $byRole = [];
    foreach ($rows as $row) { if (($row['context']['field'] ?? '') === 'customer_export_role') { $byRole[$row['context']['role']] = $row['context']['counts']; } }
    check(($byRole['twovip'] ?? null) === ['role_not_selected' => 1] && ($byRole['administrator'] ?? null) === ['can_manage_site' => 1], 'E10 the others are counted as not selected');
    check(str_contains($rows[0]['message'] ?? '', '這次只匯出有這些角色的帳號：vip、mwt_kol、administrator'), 'E11 the lead sentence lists the roles asked for');
    [$ids] = $run(['roles' => ['VIP Member']]);
    check($ids === ['12'], 'E24 a role code with capitals and a space can be asked for');

    // ── O the export option ──
    $o = YSCwciImportOptions::sanitizeExport('customers', ['roles' => "vip, twovip\nVIP\n<b>x</b>\nmwt_kol,vip"]);
    check(($o['roles'] ?? null) === ['vip', 'twovip', 'VIP', 'mwt_kol'], 'O1 roles: role codes (capitals kept, WordPress compares them as written), de-duplicated, from text or a list');
    check((YSCwciImportOptions::sanitizeExport('customers', ['roles' => ' VIP Member , a  b,' . str_repeat('x', 51) . ', -x-'])['roles'] ?? null) === ['VIP Member', 'a  b', '-x-'],
        'O3 a space inside a code is kept (ends trimmed); over 50 characters is dropped');
    check(!isset(YSCwciImportOptions::sanitizeExport('orders', ['roles' => ['vip']])['roles']) && !isset(YSCwciImportOptions::sanitizeExport('customers', ['roles' => ['<b>', '會員', ' ']])['roles']),
        'O2 only the customer export keeps it; nothing valid means no option');

    // ── R the import ──
    $GLOBALS['site_roles'] = ['customer' => ['read' => true], 'subscriber' => ['read' => true], 'vip' => ['read' => true, 'level_0' => true],
        'twovip' => ['read' => true, 'edit_posts' => true], 'locked' => ['read' => true, 'edit_posts' => false]];
    $made = static function (int $id, array $roles = ['customer']) {
        $GLOBALS['accounts'][$id] = new WP_User($id, $roles, ['read']);
        $GLOBALS['user_meta'][$id][YSCwciPasswordImport::MARKER] = ['source' => 'fp', 'state' => 'imported'];
        return $GLOBALS['accounts'][$id];
    };
    $u = $made(31);
    $got = Roles::bring(31, ['roles' => ['vip', 'customer']], 'fp');
    check($got === ['code' => 'imported', 'not_brought' => []] && $u->roles === ['customer', 'vip'], 'R1 a plain role the new site has is added to an account the import created');
    check(Roles::bring(31, ['roles' => ['vip']], 'fp')['code'] === 'already_imported', 'R2 run again: already there');
    $u = $made(32);
    $got = Roles::bring(32, ['roles' => ['mwt_kol', 'twovip', 'locked']], 'fp');
    check($got === ['code' => 'role_not_brought', 'not_brought' => ['mwt_kol' => 'not_on_new_site', 'twovip' => 'more_capabilities']] && $u->roles === ['customer', 'locked'],
        'R3 a role the new site lacks is not created; one with more than a customer can do is not added; a capability switched off does not count');
    check(!isset($GLOBALS['site_roles']['mwt_kol']), 'R4 no role is created');
    $GLOBALS['accounts'][33] = new WP_User(33, ['customer'], ['read']);
    check(Roles::bring(33, ['roles' => ['vip']], 'fp')['code'] === 'kept_existing' && $GLOBALS['accounts'][33]->roles === ['customer'], 'R5 an account the import did not create is not touched');
    $u = $made(34); $u->allcaps = ['manage_options'];
    check(Roles::bring(34, ['roles' => ['vip']], 'fp')['code'] === 'kept_existing', 'R6 nor an administrator');
    $made(35);
    check(Roles::bring(35, ['roles' => ['vip']], 'other')['code'] === 'kept_existing', 'R7 nor one created by another source');
    check(Roles::bring(35, [], 'fp')['code'] === 'missing' && Roles::bring(35, ['roles' => ['customer', 'subscriber']], 'fp')['code'] === 'base_only',
        'R8 an older package without roles, and only the customer roles');
    check(Roles::fromRecord(['roles' => ['vip', 'VIP', '<x>', 7, 'vip', 'VIP Member', ' lead', 'trail ', '會員']]) === ['vip', 'VIP', 'VIP Member'], 'R9 only role codes are read from the package (capitals and a space inside are codes)');
    check(Roles::ROLE_PATTERN === CustomerExporter::ROLE_PATTERN && Roles::ROLE_PATTERN === YSCwciImportOptions::ROLE_PATTERN, 'R11 the export, the option and the import read role codes the same way');
    $u = $made(36); $u->refuseAdd = true;
    check(Roles::bring(36, ['roles' => ['vip']], 'fp')['code'] === 'write_failed', 'R10 a role that did not stick is a write failure');
    $src = (string)file_get_contents($root . '/src/YsCart/CustomerImporter.php');
    check(str_contains($src, "YSCwciCustomerRoles::bring(\$userId, \$record, \$fingerprint)") && str_contains($src, "listId('role_' . \$why, \$role . ' #' . \$sourceId)"),
        'R11 the customer import adds the roles and lists the ones it could not add');
    $fields = (string)file_get_contents($root . '/src/YsCart/YSCwciMigrationFields.php');
    check(str_contains($fields, "'role_not_on_new_site' => '新站沒有這個角色、照一般顧客建立的會員") && str_contains($fields, '匯入不會自動建角色'),
        'R12 the report says the role is not created and how to add it');

    echo "Customer roles: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
