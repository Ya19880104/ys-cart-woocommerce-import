<?php
/** Opened token rows → gateway mapper → payment_token map. Fake wpdb, fake filters, no real crypto. */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $kind): string { return '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return $GLOBALS['filters'][$hook] ?? $value; }

    final class TokenImportDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public array $maps = [];
        public array $errors = [];
        public array $writes = [];
        private int $mapId = 100;
        public function prepare(string $sql, mixed ...$args): string {
            foreach ($args as $arg) { $sql = preg_replace_callback('/%[sd]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1); }
            return $sql;
        }
        public function get_row(string $sql): ?object {
            if (preg_match("/source_fingerprint = '([^']*)' AND entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) !== 1) { throw new \RuntimeException('unexpected read'); }
            return $this->maps[$m[1] . '|' . $m[2] . '|' . $m[3]] ?? null;
        }
        /** Map entities whose insert fails (returns false, nothing stored). */
        public array $failMapInsertFor = [];
        public function insert(string $table, array $data): int|false {
            $this->writes[] = ['insert' => $table, 'data' => $data];
            if ($table === 'wp_ys_wc_migration_maps' && in_array($data['entity'] ?? '', $this->failMapInsertFor, true)) { return false; }
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[$data['source_fingerprint'] . '|' . $data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => ++$this->mapId]); return 1; }
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; return 1; }
            throw new \RuntimeException('unexpected insert');
        }
        public function update(string $table, array $data, array $where): int { $this->writes[] = ['update' => $table, 'data' => $data]; return 1; }
        public function seed(string $entity, string $sourceId, int $target, array $extra = []): void {
            $this->maps['fp|' . $entity . '|' . $sourceId] = (object)['id' => ++$this->mapId, 'entity' => $entity, 'source_id' => $sourceId,
                'target_id' => $target, 'target_type' => 'x', 'extra_json' => json_encode($extra)];
        }
        public function entityMaps(string $entity): array { return array_values(array_filter($this->maps, static fn(object $m): bool => $m->entity === $entity)); }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenImporter as Importer;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Tokens/YSCwciTokenImporter.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    const PKG = 'abababababababababababababababab';
    function opened(string $gateway = 'cwtpfw'): array {
        return ['header' => ['package_id' => PKG, 'gateway_id' => $gateway, 'row_count' => 2], 'rows' => [
            ['row_seq' => 1, 'woo_user_id' => '31', 'woo_token_id' => '77', 'gateway_id' => $gateway, 'is_default' => true, 'last4' => '4242', 'expiry_yyyymm' => '202901', 'brand' => 'visa', 'token' => 'CANARYKEY1:::CANARYTOKEN1'],
            ['row_seq' => 2, 'woo_user_id' => '32', 'woo_token_id' => '78', 'gateway_id' => $gateway, 'is_default' => false, 'last4' => '1881', 'expiry_yyyymm' => '202812', 'brand' => 'mastercard', 'token' => 'CANARYKEY2:::CANARYTOKEN2'],
        ]];
    }
    function freshDb(): TokenImportDb {
        $db = $GLOBALS['wpdb'] = new TokenImportDb();
        $db->seed('customer', '31', 12, ['user_id' => 34]);
        $db->seed('customer', '32', 13, ['user_id' => 35]);
        $GLOBALS['filters'] = []; $GLOBALS['mapperCalls'] = [];
        return $db;
    }
    function mapper(callable $result): void {
        $GLOBALS['filters'][Importer::MAPPER_FILTER] = ['cwtpfw' => static function (array $row, array $context) use ($result): array {
            $GLOBALS['mapperCalls'][] = ['row' => $row, 'context' => $context];
            return $result($row, $context);
        }];
    }
    function lastMessage(TokenImportDb $db): string { return (string)($db->errors[count($db->errors) - 1]['message'] ?? ''); }
    function noSecrets(TokenImportDb $db): bool {
        $blob = json_encode([$db->maps, $db->errors]);
        return !str_contains((string)$blob, 'CANARY');
    }
    $import = static fn(bool $dry = false, string $gateway = 'cwtpfw'): array => (new Importer())->import(41, 'fp', opened($gateway), $dry);

    // ── encryption key must exist before anything is touched ──
    $db = freshDb(); mapper(static fn(): array => ['status' => 'created', 'card_id' => 501]);
    $result = $import();
    check(($result['status'] ?? '') === 'refused' && ($result['reason'] ?? '') === 'encryption_key_missing', 'missing encryption key refuses the whole package');
    check($GLOBALS['mapperCalls'] === [] && $db->writes === [], 'refused package calls no mapper and writes nothing');
    define('YS_ECOMMERCE_ENCRYPTION_KEY', 'test-only-encryption-key-0123456789');

    // ── no mapper ──────────────────────────────────────────
    $db = freshDb();
    $result = $import();
    check(array_column($db->errors, 'message') === ['blocked:mapper_missing', 'blocked:mapper_missing', 'blocked_by_reason:mapper_missing=2'], 'without a mapper every row is blocked');
    check($db->entityMaps('payment_token') === [] && $db->entityMaps('token_package') === [], 'without a mapper nothing is mapped or consumed');
    $db = freshDb(); $GLOBALS['filters'][Importer::MAPPER_FILTER] = ['other' => static fn(): array => ['status' => 'created', 'card_id' => 1]];
    $import();
    check(($db->errors[0]['message'] ?? '') === 'blocked:mapper_missing', 'mapper is chosen by the package gateway id');
    $db = freshDb(); $GLOBALS['filters'][Importer::MAPPER_FILTER] = 'not an array';
    $import();
    check(($db->errors[0]['message'] ?? '') === 'blocked:mapper_missing', 'malformed filter result means no mapper');

    // ── happy path ─────────────────────────────────────────
    $db = freshDb(); $ids = ['77' => 501, '78' => 502];
    mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => $ids[$row['woo_token_id']]]);
    $result = $import();
    $call = $GLOBALS['mapperCalls'][0] ?? [];
    check(($call['row']['token'] ?? '') === 'CANARYKEY1:::CANARYTOKEN1' && ($call['row']['last4'] ?? '') === '4242' && ($call['row']['expiry_yyyymm'] ?? '') === '202901', 'mapper receives the token in memory');
    check(($call['context']['customer_id'] ?? 0) === 12 && ($call['context']['user_id'] ?? 0) === 34 && ($call['context']['package_id'] ?? '') === PKG
        && ($call['context']['dry_run'] ?? null) === false && ($call['context']['import_ref_hash'] ?? '') === hash('sha256', PKG . '77'), 'mapper context has customer, package and import reference hash');
    $map = $db->maps['fp|payment_token|77'] ?? null;
    check($map !== null && (int)$map->target_id === 501 && $map->target_type === 'ys_credit_card', 'card id is mapped to the Woo token id');
    $extra = json_decode((string)($map->extra_json ?? ''), true) ?: [];
    check(($extra['last4'] ?? '') === '4242' && ($extra['gateway_id'] ?? '') === 'cwtpfw' && ($extra['import_ref_hash'] ?? '') === hash('sha256', PKG . '77'), 'map keeps last four, gateway and import reference');
    check(array_column($db->errors, 'message') === ['created', 'created'] && ($result['counts']['created'] ?? 0) === 2, 'every row is reported as created');
    check(isset($db->maps['fp|token_package|' . PKG]), 'fully imported package is marked consumed');
    check(noSecrets($db), 'maps and report carry no token');
    $ctx = json_decode((string)($db->errors[0]['context_json'] ?? ''), true) ?: [];
    check(($ctx['row_seq'] ?? 0) === 1 && ($ctx['last4'] ?? '') === '4242' && ($ctx['card_id'] ?? 0) === 501, 'report context is row number, last four and card id');

    $GLOBALS['mapperCalls'] = [];
    $result = $import();
    check(($result['status'] ?? '') === 'refused' && ($result['reason'] ?? '') === 'package_already_imported' && $GLOBALS['mapperCalls'] === [], 'a consumed package cannot be imported again');

    // ── reuse of an existing core card ─────────────────────
    $db = freshDb(); mapper(static fn(): array => ['status' => 'existing', 'card_id' => 600]);
    $import();
    check(array_column($db->errors, 'message') === ['reused', 'reused'] && (int)($db->maps['fp|payment_token|78']->target_id ?? 0) === 600, 'existing core card is reused and mapped');

    // ── dry run ────────────────────────────────────────────
    $db = freshDb(); mapper(static fn(array $row, array $ctx): array => $ctx['dry_run'] ? ['status' => 'would_create'] : ['status' => 'created', 'card_id' => 9]);
    $result = $import(true);
    check(($GLOBALS['mapperCalls'][0]['context']['dry_run'] ?? null) === true, 'dry run tells the mapper not to write');
    check(array_column($db->errors, 'message') === ['would_create', 'would_create'] && $db->entityMaps('payment_token') === [] && $db->entityMaps('token_package') === [], 'dry run maps nothing and does not consume the package');
    $db = freshDb(); mapper(static fn(): array => ['status' => 'existing', 'card_id' => 600]);
    $import(true);
    check(array_column($db->errors, 'message') === ['would_reuse', 'would_reuse'] && $db->entityMaps('payment_token') === [], 'dry run reports reuse without mapping');
    $db = freshDb(); mapper(static fn(): array => ['status' => 'created', 'card_id' => 9]);
    $import(true);
    check(($db->errors[0]['message'] ?? '') === 'blocked:mapper_result_invalid' && $db->entityMaps('payment_token') === [], 'a mapper that writes during dry run is reported and not mapped');

    // ── partial package can be resumed ─────────────────────
    $db = freshDb(); unset($db->maps['fp|customer|32']);
    mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => (int)$row['woo_token_id'] + 400]);
    $import();
    check(array_column($db->errors, 'message') === ['created', 'blocked:customer_missing', 'blocked_by_reason:customer_missing=1'] && count($GLOBALS['mapperCalls']) === 1, 'row without imported customer is blocked before the mapper');
    check(!isset($db->maps['fp|token_package|' . PKG]), 'package with blocked rows is not consumed');
    $db->seed('customer', '32', 13, ['user_id' => 35]); $db->errors = []; $GLOBALS['mapperCalls'] = [];
    $import();
    check(array_column($db->errors, 'message') === ['existing', 'created'] && count($GLOBALS['mapperCalls']) === 1, 'resumed package skips mapped rows');
    check(isset($db->maps['fp|token_package|' . PKG]), 'package is consumed once every row is mapped');

    // ── mapper failures ────────────────────────────────────
    $db = freshDb(); mapper(static function (array $row): array { throw new \RuntimeException('boom ' . $row['token']); });
    $import();
    check(array_column($db->errors, 'message') === ['blocked:mapper_error', 'blocked:mapper_error', 'blocked_by_reason:mapper_error=2'] && noSecrets($db), 'mapper exception is reported without its message');
    $db = freshDb(); mapper(static fn(): array => ['status' => 'rejected', 'reason' => 'token_format_invalid']);
    $import();
    check(($db->errors[0]['message'] ?? '') === 'blocked:token_format_invalid', 'mapper reason code is reported');
    $db = freshDb(); mapper(static fn(array $row): array => ['status' => 'rejected', 'reason' => 'Bad ' . $row['token']]);
    $import();
    check(($db->errors[0]['message'] ?? '') === 'blocked:mapper_rejected' && noSecrets($db), 'free text reason is replaced by a fixed code');
    $db = freshDb(); mapper(static fn(): array => ['status' => 'created']);
    $import();
    check(($db->errors[0]['message'] ?? '') === 'blocked:mapper_result_invalid' && $db->entityMaps('payment_token') === [], 'created without card id is invalid');
    $db = freshDb(); mapper(static fn(): array => ['status' => 'would_create']);
    $import();
    check(($db->errors[0]['message'] ?? '') === 'blocked:mapper_result_invalid', 'dry-run status during a real run is invalid');
    $db = freshDb(); $GLOBALS['filters'][Importer::MAPPER_FILTER] = ['cwtpfw' => static fn(): string => 'yes'];
    $import();
    check(($db->errors[0]['message'] ?? '') === 'blocked:mapper_result_invalid', 'non-array mapper result is invalid');

    // ── mapper notes: default_kept means the new card was saved but the customer's own default card on this site was kept ──
    $db = freshDb(); $ids = ['77' => 501, '78' => 502];
    mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => $ids[$row['woo_token_id']]] + ($row['woo_token_id'] === '77' ? ['note' => 'default_kept'] : []));
    $result = $import();
    check(array_column($db->errors, 'message') === ['created:default_kept', 'created', 'notes:default_kept=1'],
        'N1 a note is added to the row result and counted in a notes line at the end of the report');
    $ctx = json_decode((string)($db->errors[0]['context_json'] ?? ''), true) ?: [];
    check(($ctx['note'] ?? '') === 'default_kept' && ($ctx['card_id'] ?? 0) === 501 && ($result['counts']['created'] ?? 0) === 2 && ($result['notes'] ?? null) === ['default_kept' => 1]
        && ($result['status'] ?? '') === 'completed', 'N2 the row context keeps the note; the card still counts as created and the note is counted apart');
    check((int)($db->maps['fp|payment_token|77']->target_id ?? 0) === 501 && isset($db->maps['fp|token_package|' . PKG]), 'N3 a noted card is mapped and the package is consumed as usual');
    $db = freshDb(); mapper(static fn(): array => ['status' => 'would_create', 'note' => 'default_kept']);
    $result = $import(true);
    check(array_column($db->errors, 'message') === ['would_create:default_kept', 'would_create:default_kept', 'notes:default_kept=2'] && ($result['notes'] ?? null) === ['default_kept' => 2],
        'N4 dry run reports and counts the note too');
    $db = freshDb(); $ids = ['77' => 501, '78' => 502];
    mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => $ids[$row['woo_token_id']], 'note' => $row['woo_token_id'] === '77' ? 'Kept ' . $row['token'] : ['x']]);
    $import();
    check(array_column($db->errors, 'message') === ['created:mapper_note_invalid', 'created:mapper_note_invalid', 'notes:mapper_note_invalid=2'] && noSecrets($db),
        'N5 a free-text or non-string note is replaced by a fixed code');
    $db = freshDb(); mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => $ids[$row['woo_token_id']], 'note' => '']);
    $result = $import();
    check(array_column($db->errors, 'message') === ['created', 'created'] && ($result['notes'] ?? null) === [], 'N6 an empty note adds nothing');

    // ── blocked rows are counted by reason code; card_key_missing = customers to ask to save their card again ──
    $db = freshDb(); mapper(static fn(array $row): array => ['status' => 'rejected', 'reason' => $row['woo_token_id'] === '77' ? 'user_missing' : 'card_key_missing']);
    $result = $import();
    check(array_column($db->errors, 'message') === ['blocked:user_missing', 'blocked:card_key_missing', 'blocked_by_reason:card_key_missing=1,user_missing=1'],
        'B1 the report ends with one line counting blocked rows by reason code, codes in order');
    $summary = $db->errors[2] ?? [];
    $sctx = json_decode((string)($summary['context_json'] ?? ''), true) ?: [];
    check(($summary['entity'] ?? '') === 'payment_token' && ($summary['source_id'] ?? 'x') === '' && ($sctx['blocked_by_reason'] ?? null) === ['card_key_missing' => 1, 'user_missing' => 1],
        'B2 the count line belongs to the card import and carries the counts as data too');
    check(($result['reasons'] ?? null) === ['card_key_missing' => 1, 'user_missing' => 1] && ($result['counts']['blocked'] ?? 0) === 2 && ($result['status'] ?? '') === 'partial',
        'B3 the result gives the counts by reason for the command output');
    $db = freshDb(); mapper(static fn(): array => ['status' => 'rejected', 'reason' => 'card_key_missing']);
    $result = $import();
    check(($result['reasons'] ?? null) === ['card_key_missing' => 2] && (lastMessage($db)) === 'blocked_by_reason:card_key_missing=2', 'B4 two keyless cards count as two');
    $db = freshDb(); unset($db->maps['fp|customer|32']); mapper(static fn(): array => ['status' => 'rejected', 'reason' => 'Bad text']);
    $result = $import();
    check(($result['reasons'] ?? null) === ['customer_missing' => 1, 'mapper_rejected' => 1], 'B5 checks before the mapper and replaced reasons are counted under their own codes');
    $db = freshDb(); mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => (int)$row['woo_token_id']]);
    $result = $import();
    check(($result['reasons'] ?? null) === [] && !str_starts_with(lastMessage($db), 'blocked_by_reason:'), 'B6 nothing blocked, no count line');

    $db = freshDb(); mapper(static fn(): array => ['status' => 'created', 'card_id' => 1]);
    $result = (new Importer())->import(41, '', opened(), false);
    check(($result['reason'] ?? '') === 'source_fingerprint_missing' && $db->writes === [], 'source fingerprint is required');
    $bad = opened(); $bad['header']['package_id'] = 'nope';
    $result = (new Importer())->import(41, 'fp', $bad, false);
    check(($result['reason'] ?? '') === 'package_invalid' && $db->writes === [], 'opened package must carry a package id');

    // ── the source site the package itself names goes to the mapper ──
    // The payment plugin compares it with the source site it verified; the fingerprint given on the command line does not count.
    $site = hash('sha256', 'https://source.example');
    /** A fresh database whose customers were imported under the source site hash. */
    $siteDb = static function () use ($site): TokenImportDb {
        $db = freshDb();
        foreach (['31', '32'] as $id) { $db->maps[$site . '|customer|' . $id] = $db->maps['fp|customer|' . $id]; }
        return $db;
    };
    $withSource = opened(); $withSource['header']['source_fingerprint'] = $site;
    $db = $siteDb(); mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => (int)$row['woo_token_id']]);
    (new Importer())->import(41, $site, $withSource, false);
    check(count($GLOBALS['mapperCalls']) === 2 && array_filter($GLOBALS['mapperCalls'], static fn(array $c): bool => ($c['context']['package_source_fingerprint'] ?? null) !== $site) === [],
        'PS1 every row tells the mapper the source site named in the package header (package_source_fingerprint)');
    $db = $siteDb(); mapper(static fn(array $row, array $ctx): array => array_key_exists('package_source_fingerprint', $ctx)
        ? ['status' => 'created', 'card_id' => (int)$row['woo_token_id']] : ['status' => 'rejected', 'reason' => 'card_package_source_missing']);
    $result = (new Importer())->import(41, $site, opened(), false);
    check(count($GLOBALS['mapperCalls']) === 2 && array_filter($GLOBALS['mapperCalls'], static fn(array $c): bool => array_key_exists('package_source_fingerprint', $c['context'])) === [],
        'PS2 a header without a source site adds no package_source_fingerprint, even when the command gave one');
    check(($result['reasons'] ?? null) === ['card_package_source_missing' => 2] && lastMessage($db) === 'blocked_by_reason:card_package_source_missing=2'
        && !isset($db->maps[$site . '|token_package|' . PKG]), 'PS3 the mapper refusing such a package is counted by its reason code and the package stays open');
    $odd = opened(); $odd['header']['source_fingerprint'] = strtoupper($site);
    $db = freshDb(); mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => (int)$row['woo_token_id']]);
    (new Importer())->import(41, 'fp', $odd, false);
    check($GLOBALS['mapperCalls'] !== [] && array_filter($GLOBALS['mapperCalls'], static fn(array $c): bool => array_key_exists('package_source_fingerprint', $c['context'])) === [],
        'PS4 a header value that is not 64 lower-case hex characters is not passed on');

    // ── map writes that fail: a card the core made but the map could not record is blocked; the package is not marked imported ──
    $db = freshDb(); $db->failMapInsertFor = ['payment_token'];
    $ids = ['77' => 501, '78' => 502];
    mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => $ids[$row['woo_token_id']]]);
    $result = $import();
    $messages = array_column($db->errors, 'message');
    $ctx = json_decode((string)($db->errors[0]['context_json'] ?? ''), true) ?: [];
    check(array_slice($messages, 0, 2) === ['blocked:map_write_failed', 'blocked:map_write_failed'] && ($ctx['card_id'] ?? 0) === 501
        && ($result['status'] ?? '') === 'partial' && $db->entityMaps('token_package') === [], 'MW1 a card map that cannot be written blocks the row with its card id; the package is not consumed');
    $db = freshDb(); $db->failMapInsertFor = ['token_package'];
    $ids = ['77' => 501, '78' => 502];
    mapper(static fn(array $row): array => ['status' => 'created', 'card_id' => $ids[$row['woo_token_id']]]);
    $result = $import();
    check(($result['status'] ?? '') === 'partial' && ($result['reason'] ?? '') === 'package_map_write_failed' && lastMessage($db) === 'package_map_write_failed'
        && count($db->entityMaps('payment_token')) === 2, 'MW2 every card mapped but the package record failed: partial with package_map_write_failed');

    echo "Token importer: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
