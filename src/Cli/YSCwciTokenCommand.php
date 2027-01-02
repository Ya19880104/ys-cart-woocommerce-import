<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Cli;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Jobs\JobRunner;
use YangSheep\YsCartWooImport\Jobs\YSCwciMailGuard;
use YangSheep\YsCartWooImport\Rest\YSCwciImportOptions;
use YangSheep\YsCartWooImport\Security\YSCwciSitePaths;
use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate;
use YangSheep\YsCartWooImport\Subscriptions\YSCwciRebuildJob;
use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionMapper;
use YangSheep\YsCartWooImport\Tokens\YSCwciTokenEnvelope;
use YangSheep\YsCartWooImport\Tokens\YSCwciTokenEnvelopeException;
use YangSheep\YsCartWooImport\Tokens\YSCwciTokenImporter;
use YangSheep\YsCartWooImport\Tokens\YSCwciTokenKeyring;
use YangSheep\YsCartWooImport\Woo\YSCwciTokenExporter;
use YangSheep\YsCartWooImport\YsCart\YSCwciNameRepair;

/**
 * 搬移已存卡片（付款 token）的 WP-CLI 指令：`wp ys-wc-import <子指令>`。
 * 另有 `job-run <工作編號>`：跑匯入／匯出工作的下一批（跟後台「執行下一批」相同，一次一批、每次是新程序）；
 * `subscription-release <訂閱編號>...`：把匯入的訂閱從核心匯入閘門放行（只走閘門的 release()，保留匯入時的下次扣款日）。
 *   新站續約運費和 Woo 原運費不同的訂閱預設不放行並列出差額，加 --accept-shipping-diff 確認後才放（確認記在匯入對應表）。
 *
 * 流程：
 * 1. 目標站 token-key-create：產生收件金鑰檔（口令保護），印出公鑰與收件指紋；收件指紋走另一個管道交給來源站。
 * 2. 來源站 token-export：先核對公鑰與收件指紋（不符就停，什麼都不讀），再只收被匯出訂閱選中的 token，
 *    用目標站公鑰加密成封包檔，印出寄件者指紋。給 --token-ids 時改成只收那幾張卡（不讀訂閱）；
 *    其中有一張不合（不存在、別的付款方式、不是信用卡、沒存 token）就停下，什麼檔都不寫。
 * 3. 寄件者指紋走另一個管道交給目標站（電話、另一個訊息軟體），不要跟封包檔放在一起傳。
 * 4. 目標站 token-import：核對指紋、輸入口令、解開後在記憶體裡交給金流外掛的對映器寫進卡片表。
 *
 * 安全規則：
 * - 口令用不回顯的輸入，或 --password-stdin 從標準輸入讀第一行；不收指令參數的值與環境變數
 *   （參數會留在 shell 歷史與行程列表，環境變數也看得到）。
 * - 金鑰檔與封包檔只寫到網站根目錄外（WordPress 裝在子目錄時，上層也算網站；見 YSCwciSitePaths）、不覆蓋既有檔、權限 0600。
 * - 輸出只有數量、指紋、雜湊與原因碼；token 不印、不記錄、不寫進工作報告。
 */
final class YSCwciTokenCommand
{
    private const HINTS = [
        'out_missing' => 'Give --out=<file>.',
        'out_dir_missing' => 'The folder for --out does not exist.',
        'out_inside_site' => 'Write the file outside the website folder: anything under the website root, or reached through a link from it, can be read from the web.',
        'out_exists' => 'The file already exists. Choose a new name.',
        'out_write_failed' => 'The file could not be written.',
        'passphrase_mismatch' => 'The two passphrases differ.',
        'passphrase_too_short' => 'Use at least 12 characters.',
        'passphrase_wrong' => 'The passphrase does not open this key file.',
        'recipient_key_invalid' => 'Paste the recipient public key printed by token-key-create.',
        'recipient_fingerprint_invalid' => 'Give --recipient-fingerprint: the 64-character recipient fingerprint printed by token-key-create.',
        'recipient_fingerprint_mismatch' => 'The public key does not match the recipient fingerprint. Get both again from the target site; nothing was exported.',
        'gateway_invalid' => 'Use the WooCommerce payment method id, for example cwtpfw.',
        'row_unencodable' => 'A saved card could not be written into the package (its data is not valid UTF-8). Nothing was exported.',
        'sodium_unavailable' => 'This PHP has no sodium functions.',
        'encryption_key_missing' => 'Define YS_ECOMMERCE_ENCRYPTION_KEY in wp-config.php first.',
        'sender_fingerprint_invalid' => 'Give the 64-character sender fingerprint printed by token-export.',
        'sender_mismatch' => 'The package was not sealed by the sender you named.',
        'recipient_mismatch' => 'The package was sealed for another key file.',
        'package_unreadable' => 'The package file cannot be read.',
        'key_file_unreadable' => 'The key file cannot be read.',
        'key_file_invalid' => 'The key file is not valid.',
        'source_fingerprint_missing' => 'Give --source-fingerprint (the source site hash from the migration package).',
        'source_fingerprint_mismatch' => 'The package belongs to another source site.',
        'package_already_imported' => 'This package was imported before.',
        'token_import_failed' => 'The import stopped. See the job report.',
        'token_ids_empty' => 'Give one or more saved card ids, for example --token-ids=453 or --token-ids=453,454. Nothing was exported.',
        'token_ids_blank_item' => 'There is an empty item in --token-ids (two commas in a row, or a comma at the start or the end). Write the ids like --token-ids=453,454. Nothing was exported.',
        'token_ids_not_positive_integer' => 'Every id must be a whole number from 1 up, with no sign, decimal point or leading zero. Nothing was exported.',
        'token_id_missing' => 'Check the ids against the saved payment methods of this site (table woocommerce_payment_tokens) and run again. Nothing was exported.',
        'token_id_gateway_mismatch' => 'Leave that id out, or export it on its own with --gateway=<its payment method>. Nothing was exported.',
        'token_id_not_card' => 'Only saved credit cards can be moved. Leave that id out. Nothing was exported.',
        'token_id_empty' => 'There is no card token to move. Leave that id out; the customer saves the card again on the new site. Nothing was exported.',
        'password_stdin_value' => 'Use --password-stdin without a value and send the passphrase on standard input. A passphrase typed on the command line stays in the shell history: delete that history line, and use another passphrase for a new key file.',
        'password_stdin_tty' => 'Standard input is the terminal, so the passphrase would show on screen. Pipe it in (see the README), or leave out --password-stdin to be asked without echo.',
        'password_stdin_missing' => 'Nothing came in on standard input. Send one line with the passphrase, or leave out --password-stdin to be asked.',
    ];

    /** @var resource|null 標準輸入（測試換成記憶體串流）；null＝程序的 STDIN。 */
    private $stdin;

    /** @var \Closure(): bool 標準輸入是不是終端機（測試換掉）。 */
    private \Closure $isTty;

    /**
     * WP-CLI 建立指令時不帶參數；兩個參數只給測試用。
     *
     * @param resource|null      $stdin
     * @param \Closure(): bool|null $isTty
     */
    public function __construct(mixed $stdin = null, ?\Closure $isTty = null)
    {
        $this->stdin = is_resource($stdin) ? $stdin : null;
        $this->isTty = $isTty ?? function (): bool {
            $handle = $this->input();

            return is_resource($handle) && function_exists('stream_isatty') && @stream_isatty($handle);
        };
    }

    public static function register(): void
    {
        if (defined('WP_CLI') && WP_CLI && class_exists('\WP_CLI')) {
            \WP_CLI::add_command('ys-wc-import', self::class);
        }
    }

    /**
     * Create the receiving key file on the target site.
     *
     * ## OPTIONS
     *
     * --out=<file>
     * : Where to write the key file. Must be outside the website folder (not only the WordPress folder) and must not exist yet.
     *
     * [--password-stdin]
     * : Read the passphrase from the first line of standard input instead of asking (asked once, not twice).
     * The passphrase is never taken from an option value or an environment variable.
     *
     * @subcommand token-key-create
     */
    public function token_key_create(array $args, array $assoc): void
    {
        $fromStdin = $this->wantsStdin($assoc);
        $out = $this->newFilePath((string)($assoc['out'] ?? ''));
        if (!YSCwciTokenEnvelope::available()) {
            $this->fail('sodium_unavailable');
        }
        if ($fromStdin) {
            $passphrase = $this->stdinSecret();
        } else {
            $passphrase = $this->secret('Passphrase for the key file (12 characters or more)');
            $again = $this->secret('Repeat the passphrase');
            if (!hash_equals($passphrase, $again)) {
                $this->fail('passphrase_mismatch');
            }
            $again = '';
        }

        try {
            $key = YSCwciTokenKeyring::create($passphrase);
        } catch (YSCwciTokenEnvelopeException $e) {
            $this->fail($e->reason());
        }
        $passphrase = '';

        $this->writeNewFile($out, $key['file']);
        \WP_CLI::log('Key file: ' . $out);
        \WP_CLI::log('Recipient public key: ' . base64_encode($key['public_key']));
        \WP_CLI::log('Recipient fingerprint: ' . $key['fingerprint']);
        \WP_CLI::success('Key file created. Give the public key to the source site and send the recipient fingerprint through a different channel. Keep the passphrase apart from the file.');
    }

    /**
     * Seal the saved cards used by exported subscriptions (source site).
     *
     * ## OPTIONS
     *
     * --recipient-key=<base64>
     * : Recipient public key printed by token-key-create on the target site.
     *
     * --recipient-fingerprint=<hex>
     * : Recipient fingerprint printed by token-key-create, received through a different channel than the key.
     *
     * --out=<file>
     * : Where to write the package. Must be outside the website folder (not only the WordPress folder) and must not exist yet.
     *
     * [--gateway=<id>]
     * : WooCommerce payment method id.
     * ---
     * default: cwtpfw
     * ---
     *
     * [--token-ids=<ids>]
     * : Only these saved cards (WooCommerce payment token ids, comma-separated), whether or not a subscription uses them.
     * Subscriptions are not read. A card that does not exist, belongs to another payment method, is not a credit card or
     * has no stored token stops the export, and no file is written.
     *
     * @subcommand token-export
     */
    public function token_export(array $args, array $assoc): void
    {
        $recipient = base64_decode((string)($assoc['recipient-key'] ?? ''), true);
        if (!is_string($recipient) || strlen($recipient) !== 32) {
            $this->fail('recipient_key_invalid');
        }
        // 公鑰在傳遞途中被換掉時，封包會用別人的公鑰加密；在讀任何 token 之前先核對第二管道拿到的指紋。
        $expected = strtolower(trim((string)($assoc['recipient-fingerprint'] ?? '')));
        if (preg_match('/^[a-f0-9]{64}\z/', $expected) !== 1) {
            $this->fail('recipient_fingerprint_invalid');
        }
        if (!hash_equals($expected, YSCwciTokenEnvelope::fingerprint($recipient))) {
            $this->fail('recipient_fingerprint_mismatch');
        }
        $gateway =(string)($assoc['gateway'] ?? 'cwtpfw');
        if (preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $gateway) !== 1) {
            $this->fail('gateway_invalid');
        }
        $selected = array_key_exists('token-ids', $assoc) ? $this->tokenIds($assoc['token-ids']) : null;
        $out = $this->newFilePath((string)($assoc['out'] ?? ''));
        if (!YSCwciTokenEnvelope::available()) {
            $this->fail('sodium_unavailable');
        }

        $listing = [];
        if ($selected !== null) {
            // 指定的卡：每一張都要合格，有一張不合就停（還沒寫任何檔）。
            $collected = YSCwciTokenExporter::collectIds($gateway, $selected['ids']);
            if ($collected['problems'] !== []) {
                $this->fail($collected['problems'][0]['reason'], implode(' ', array_column($collected['problems'], 'detail')));
            }
            foreach ($collected['rows'] as $row) {
                $listing[] = sprintf('Card %s: customer %s, %s, last4 %s', (string)$row['woo_token_id'], (string)$row['woo_user_id'],
                    preg_match('/^[a-z0-9 _-]{1,32}\z/', (string)$row['brand']) === 1 ? (string)$row['brand'] : 'unknown brand',
                    (string)$row['last4'] !== '' ? (string)$row['last4'] : 'unknown');
            }
        } else {
            $collected = YSCwciTokenExporter::collect($gateway);
        }
        $packageId = bin2hex(random_bytes(16));
        $sourceFingerprint = hash('sha256', function_exists('home_url') ? (string)home_url() : '');
        try {
            $sealed = YSCwciTokenEnvelope::seal($collected['rows'], $recipient, $packageId, $gateway, gmdate(DATE_ATOM), $sourceFingerprint);
        } catch (YSCwciTokenEnvelopeException $e) {
            $this->fail($e->reason());
        }
        $rowCount = count($collected['rows']);
        $collected['rows'] = [];

        $this->writeNewFile($out, $sealed['content']);
        \WP_CLI::log('Package file: ' . $out);
        \WP_CLI::log('Package id: ' . $packageId);
        if ($selected === null) {
            \WP_CLI::log('Subscriptions: ' . $collected['subscriptions']);
            \WP_CLI::log('Subscriptions without a token: ' . $collected['without_token']);
        } else {
            \WP_CLI::log('Selected token ids: ' . implode(',', $selected['ids']));
            if ($selected['duplicates'] !== []) {
                \WP_CLI::log('Duplicate token ids counted once: ' . implode(',', $selected['duplicates']));
            }
        }
        \WP_CLI::log('Token rows: ' . $rowCount);
        foreach ($listing as $line) {
            \WP_CLI::log($line);
        }
        \WP_CLI::log('Source fingerprint: ' . $sourceFingerprint);
        \WP_CLI::log('Recipient fingerprint: ' . YSCwciTokenEnvelope::fingerprint($recipient));
        \WP_CLI::log('Sender fingerprint: ' . $sealed['sender_fingerprint']);
        \WP_CLI::log('File sha256: ' . (string)hash_file('sha256', $out));
        \WP_CLI::log('Keep automatic renewals stopped on this site until the target site has released the subscriptions, or a period can be charged on both sites.');
        \WP_CLI::success('Package sealed. Send the sender fingerprint through a different channel than the file.');
    }

    /**
     * Open a token package and hand each card to the payment plugin (target site).
     *
     * The output counts blocked cards by reason code and the payment plugin's notes. For TapPay, the
     * card_key_missing count is the number of customers to ask to save their card again.
     *
     * ## OPTIONS
     *
     * <file>
     * : Package file from token-export.
     *
     * --key=<file>
     * : Key file from token-key-create.
     *
     * --sender-fingerprint=<hex>
     * : Sender fingerprint printed by token-export, received through a different channel.
     *
     * [--source-fingerprint=<hash>]
     * : Source site hash. Only needed when the package does not carry one.
     *
     * [--dry-run]
     * : Check every card without writing.
     *
     * [--password-stdin]
     * : Read the key file passphrase from the first line of standard input instead of asking.
     * The passphrase is never taken from an option value or an environment variable.
     *
     * @subcommand token-import
     */
    public function token_import(array $args, array $assoc): void
    {
        $fromStdin = $this->wantsStdin($assoc);
        if (!YSCwciTokenImporter::encryptionKeyReady()) {
            $this->fail('encryption_key_missing');
        }
        $sender = strtolower(trim((string)($assoc['sender-fingerprint'] ?? '')));
        if (preg_match('/^[a-f0-9]{64}\z/', $sender) !== 1) {
            $this->fail('sender_fingerprint_invalid');
        }
        $content = $this->readFile((string)($args[0] ?? ''), 'package_unreadable');
        $keyFile = $this->readFile((string)($assoc['key'] ?? ''), 'key_file_unreadable');
        if (!YSCwciTokenEnvelope::available()) {
            $this->fail('sodium_unavailable');
        }
        $dryRun = !empty($assoc['dry-run']);

        $passphrase = $fromStdin ? $this->stdinSecret() : $this->secret('Passphrase for the key file');
        try {
            $secret = YSCwciTokenKeyring::unlock($keyFile, $passphrase);
            $passphrase = '';
            $opened = YSCwciTokenEnvelope::open($content, $secret, $sender);
            $secret = '';
        } catch (YSCwciTokenEnvelopeException $e) {
            $this->fail($e->reason());
        }
        $content = '';

        $packageFingerprint = (string)($opened['header']['source_fingerprint'] ?? '');
        $given = strtolower(trim((string)($assoc['source-fingerprint'] ?? '')));
        if ($packageFingerprint !== '' && $given !== '' && !hash_equals($packageFingerprint, $given)) {
            $this->fail('source_fingerprint_mismatch');
        }
        $source = $packageFingerprint !== '' ? $packageFingerprint : $given;
        if ($source === '') {
            $this->fail('source_fingerprint_missing');
        }

        $packageId = (string)($opened['header']['package_id'] ?? '');
        $jobs = new JobRepository();
        $jobId = $jobs->create('import', 'payment_tokens', [
            'source_fingerprint' => $source,
            'package_id' => $packageId,
            'dry_run' => $dryRun,
        ], function_exists('get_current_user_id') ? (int)get_current_user_id() : 0);
        $jobs->markRunning($jobId);

        try {
            // 匯入一律不寄信（金流外掛的對映器、核心存卡若觸發信件，一律擋下）。
            $importer = new YSCwciTokenImporter();
            $result = YSCwciMailGuard::runAndRecord(static fn(): array => $importer->import($jobId, $source, $opened, $dryRun), static function (int $blocked) use ($jobId): void {
                // 擋下的信只記數量（不記收件人、主旨），中途失敗也照記。
                (new ErrorRepository())->record($jobId, 'mail', '', 'mail_blocked:' . $blocked, []);
            });
        } catch (Throwable $e) {
            unset($e);
            $opened = [];
            $jobs->fail($jobId, 'token_import_failed');
            $this->fail('token_import_failed');
        }
        $opened = [];

        if ($result['status'] === 'refused') {
            $jobs->fail($jobId, 'refused:' . $result['reason']);
            $this->fail($result['reason']);
        }
        // 卡片不分批，張數在這裡一次寫回工作紀錄（後台的工作紀錄照這些數字與這句話顯示）。
        $counts = $result['counts'];
        $blocked = (int)($counts['blocked'] ?? 0);
        $total = (int)array_sum($counts);
        $jobs->updateProgress($jobId, ['total_count' => $total, 'processed_count' => $total, 'success_count' => $total - $blocked, 'error_count' => $blocked,
            'cursor_json' => wp_json_encode(['note' => YSCwciTokenImporter::summary($counts, $dryRun)])]);
        $jobs->complete($jobId);

        \WP_CLI::log('Job: ' . $jobId);
        \WP_CLI::log('Package id: ' . $packageId);
        \WP_CLI::log('Mode: ' . ($dryRun ? 'dry run' : 'import'));
        if ($dryRun) {
            \WP_CLI::log('Before the export, stop automatic renewals on the source site (匯出前先停來源站自動續扣), or a period can be charged on both sites.');
        }
        foreach (['Created' => 'created', 'Reused' => 'reused', 'Already mapped' => 'existing', 'Would create' => 'would_create',
            'Would reuse' => 'would_reuse', 'Blocked' => 'blocked'] as $label => $key) {
            \WP_CLI::log($label . ': ' . (int)($counts[$key] ?? 0));
        }
        // 依原因碼與 note 列筆數；碼已由匯入器限成小寫英數與底線。
        foreach ((array)($result['reasons'] ?? []) as $reason => $count) {
            \WP_CLI::log('Blocked ' . $reason . ': ' . (int)$count);
        }
        foreach ((array)($result['notes'] ?? []) as $note => $count) {
            \WP_CLI::log('Note ' . $note . ': ' . (int)$count);
        }
        if (($result['reason'] ?? '') === 'package_map_write_failed') {
            \WP_CLI::warning('package_map_write_failed: every card was mapped, but the record that this package was imported could not be written. Run the same import again.');
        }
        $keyless = (int)($result['reasons']['card_key_missing'] ?? 0);
        if ($keyless > 0) {
            \WP_CLI::log(sprintf('card_key_missing: the source site kept no card key for %d card(s); they cannot be charged on this site. Ask these customers to save their card again.', $keyless));
        }
        $sourceless = (int)($result['reasons']['card_package_source_missing'] ?? 0);
        if ($sourceless > 0) {
            \WP_CLI::log(sprintf('card_package_source_missing: %d card(s) came in a package that does not name its source site. Export the card package again on the source site with token-export (請重新匯出卡片包) and import the new package.', $sourceless));
        }
        $kept = (int)($result['notes']['default_kept'] ?? 0);
        if ($kept > 0) {
            \WP_CLI::log(sprintf("default_kept: %d card(s) were saved without becoming the default card, because the customer's own default card on this site was kept.", $kept));
        }
        if ((int)($counts['blocked'] ?? 0) > 0) {
            \WP_CLI::warning('Some cards were blocked. Read the job report, fix the cause and run again; mapped cards are skipped.');
            return;
        }
        \WP_CLI::success($dryRun ? 'Dry run finished. Nothing was written.' : 'Cards imported.');
    }

    /**
     * Run the next batch of an import or export job (one batch per call, the same as "Run next batch" on the import page).
     *
     * Each call is a new PHP process. When a temperature layer write comes back unproven the batch stops; run the same
     * command again and the same product, variation and layer are sent again before the next rows. When the import gate
     * refuses a subscription the batch stops too: check the hold_rejected row in the job report by hand, then run the
     * command again for the next rows. An order import whose site has a too old Meian plugin does not start (the
     * command ends with an error); update the Meian plugin within 24 hours, then run the command again.
     *
     * While this command runs a job, the site schedule does not run batches of the same job (filters added for this
     * command would not apply to them). The site schedule takes the job over 10 minutes after the last batch run by
     * this command; a finished job needs nothing more.
     *
     * ## OPTIONS
     *
     * <job_id>
     * : The job number shown on the import page.
     *
     * @subcommand job-run
     */
    public function job_run(array $args, array $assoc): void
    {
        $jobId = (int)($args[0] ?? 0);
        if ($jobId < 1) {
            \WP_CLI::error('Give the job number shown on the import page.');
        }

        // 指令在跑的工作，背景排程不接（這個指令掛的 filter 套不到背景跑的批次）；跑完的工作拿掉標記，
        // 還沒跑完的從這一批結束起再等 10 分鐘，指令中斷滿 10 分鐘背景才接手。
        JobRunner::holdForCli($jobId);
        $result = (new JobRunner())->runNext($jobId);
        $status = (string)($result['status'] ?? '');
        if (($result['done'] ?? false) === true || $status === 'missing') {
            JobRunner::releaseCliHold($jobId);
        } else {
            JobRunner::holdForCli($jobId);
        }
        if (array_key_exists('processed', $result)) {
            \WP_CLI::log(sprintf('Processed: %d, succeeded: %d', (int)$result['processed'], (int)($result['success'] ?? 0)));
        }
        if ($status === 'temperature_retry_required') {
            \WP_CLI::error(sprintf(
                'A temperature layer write came back unproven, so this batch stopped. 換新程序用同參數重跑: run `wp ys-wc-import job-run %d` again (a new process); the same product, variation and layer are sent again before the next rows. See the job report (temperature_unproven).',
                $jobId
            ));
        }
        if ($status === 'import_gate_hold_rejected') {
            // 訊息是匯入器自己組的（哪一筆、有沒有移到垃圾桶），不含核心例外原文。
            \WP_CLI::error(sprintf(
                '%s A subscription was refused by the import gate, so this batch stopped. Check the hold_rejected row in the job report by hand, then run `wp ys-wc-import job-run %d` for the next rows.',
                str_replace(["\r", "\n"], ' ', (string)($result['message'] ?? '')),
                $jobId
            ));
        }
        if ($status === 'meian_update_required') {
            // 訊息是匯入器的固定說明（YSCwciMeianCarry::OUTDATED_STOP 加 OUTDATED_RESUME）；這一批什麼都沒做，也沒排下一批。
            \WP_CLI::error(sprintf(
                '%s The Meian plugin on this site is too old, so the order import did not start (no order was changed). Update the Meian plugin, then run `wp ys-wc-import job-run %d` to go on.',
                str_replace(["\r", "\n"], ' ', (string)($result['message'] ?? '')),
                $jobId
            ));
        }
        if ($status === 'failed') {
            // 失敗原因留在工作紀錄（後台看得到），這裡不印例外原文。
            \WP_CLI::error('failed: the job stopped with an error. See the job on the import page.');
        }
        if (in_array($status, ['missing', 'locked', 'reconciliation_required'], true)) {
            \WP_CLI::error($status . ': ' . (string)($result['message'] ?? 'The batch did not run.'));
        }
        \WP_CLI::success(($result['done'] ?? false) === true ? 'The job has finished.' : 'Batch done. More batches remain: run this command again. The site schedule takes the job over 10 minutes after the last batch run by this command.');
    }

    /**
     * Release imported subscriptions from the YS CART import gate (core 3.0.6 or later).
     *
     * Each subscription keeps the next payment date it was imported with; the core refuses when that date was changed
     * meanwhile. Missed periods are never collected: a date that has passed by at most one period is kept and the next
     * hourly renewal run charges that one period; check on the source site first that it was not charged there. A date
     * more than one period behind at import was moved to the next cycle date (the line prints both dates). A date that
     * has fallen more than one period behind since the import is refused (next_payment_overdue_periods) with the next
     * cycle date: change the next payment date on the YS CART subscription page, then release it there.
     * Before asking (and with --yes), it lists how many of the given subscriptions are due on the next hourly run after
     * release, each with its next payment date, the amount each period (next amount plus renewal shipping) and whether
     * the saved card is charged or a manual renewal order is created, then the total per currency.
     * It also lists the subscriptions whose paid first period is shorter than one billing period (the source site moved the
     * first renewal forward): each is charged once, and its line says when, worked out from the YS CART subscription settings.
     * A next payment date less than one day after the start is moved to one day after the start, the earliest next payment
     * date the target site takes once the first period is paid; both times are printed.
     * A subscription whose product ships is refused
     * (fulfillment_missing) until its delivery details are bound, because its renewals would create no order.
     * The import binds them when the core supports it; the refusal names the last bind result from the import report.
     * Fix the shipping method map or the source data, then import the subscription package again in skip mode.
     *
     * Each renewal charges the subscription amount plus the renewal shipping the target site works out: the fixed renewal
     * shipping the import set to the Woo shipping (core 3.0.6 or later), otherwise the shipping worked out when the delivery
     * details were bound. Each line says whether the renewal shipping is fixed. A subscription whose renewal shipping
     * differs from the Woo shipping, or cannot be compared, is
     * refused (renewal_shipping_changed, renewal_shipping_unknown) with both totals and the difference each period.
     * Release a difference with --accept-shipping-diff once the new amount is right; the confirmation is recorded in the
     * import map and printed on the line. A total that cannot be read cannot be confirmed. For the Woo shipping, check it on
     * the source site (export again if it was wrong) and import the subscription package again in skip mode to record it.
     * The YS CART admin cannot edit a renewal shipping: when the target site's total cannot be read, cancel the
     * subscription in YS CART and have the customer subscribe again.
     *
     * A subscription whose product ships nothing on the target site but carries shipping is refused
     * (fulfillment_mismatch_shipping): the core renews those only with no renewal shipping. A subscription claimed by two
     * or more import map rows is refused (import_map_duplicate) with every row listed.
     *
     * ## OPTIONS
     *
     * <subscription_id>...
     * : YS CART subscription ids (ys_id in the import report).
     *
     * [--yes]
     * : Do not ask before releasing.
     *
     * [--accept-shipping-diff]
     * : Release subscriptions whose renewal shipping differs from the Woo shipping; they are charged the new amount each period. Totals that cannot be read are still refused.
     *
     * @subcommand subscription-release
     */
    public function subscription_release(array $args, array $assoc): void
    {
        if (!YSCwciImportGate::available()) {
            \WP_CLI::error('core_import_gate_missing - ' . YSCwciImportGate::CORE_MISSING);
        }
        $ids = [];
        foreach ($args as $arg) {
            if (!is_string($arg) || preg_match('/^[1-9][0-9]{0,9}\z/', $arg) !== 1) {
                \WP_CLI::error('Give YS CART subscription ids (ys_id in the import report).');
            }
            $ids[(int)$arg] = true;
        }
        if ($ids === []) {
            \WP_CLI::error('Give YS CART subscription ids (ys_id in the import report).');
        }

        // 只認單純的旗標（WP-CLI 給 true）；--accept-shipping-diff=no 之類的值不算確認。
        $acceptShipping = ($assoc['accept-shipping-diff'] ?? false) === true;
        // 放行前清單：放行後下一次每小時排程就會收款的筆數、每筆的日期與金額（--yes 也照印）；
        // 日期還沒到、但在核心提前開續約單的天數以內的另一行（讀不到核心的訂閱設定時印一句請先看設定）。
        $timing = YSCwciImportGate::renewalTiming();
        $due = [];
        $soon = [];
        foreach (array_keys($ids) as $id) {
            $one = YSCwciImportGate::dueOnRelease($id, $timing['lead'] ?? null);
            if ($one === null) {
                continue;
            }
            if ($one['soon']) {
                $soon[$id] = $one;
            } else {
                $due[$id] = $one;
            }
        }
        foreach (self::dueLines($due, count($ids)) as $line) {
            \WP_CLI::log($line);
        }
        \WP_CLI::log(self::soonLine($soon, count($ids), $timing));
        foreach (self::firstPeriodLines(array_filter(array_map(static fn (int $id): ?array => YSCwciImportGate::firstPeriodShown($id),
            array_combine(array_keys($ids), array_keys($ids)))), count($ids), $timing) as $line) {
            \WP_CLI::log($line);
        }
        \WP_CLI::confirm(sprintf(
            'Release %d imported subscription(s)? %d of them are due on the next hourly run (listed above). Each keeps its imported next payment date. Missed periods are not collected: a date that has passed by at most one period is charged on the next hourly run, for that one period only; one more than a period behind is not released. Check on the source site that these periods were not charged there.%s',
            count($ids),
            count($due) + count($soon),
            $acceptShipping ? ' A subscription whose renewal shipping differs from the Woo shipping is released too and charged the new amount each period.' : ''
        ), $assoc);

        $refused = 0;
        // 運費不同的看過差額後可以用旗標確認；讀不出的旗標放不了，分開數，結尾只對前者提旗標。
        $shippingRefused = 0;
        $shippingUnknown = 0;
        $overdue = 0;
        foreach (array_keys($ids) as $id) {
            $result = YSCwciImportGate::release($id, $acceptShipping);
            $accepted = $result['accepted'] ?? null;
            \WP_CLI::log(rtrim(sprintf('#%d %s %s', $id, $result['code'], $result['message'])) . (is_array($accepted)
                ? sprintf(' Renewal shipping confirmed: new %s, Woo %s.', $accepted['core_shipping_total'], $accepted['woo_shipping_total']) : '')
                . self::scheduleNote($result['schedule'] ?? null) . self::lockNote($result['renewal_shipping'] ?? null));
            if ($result['success'] !== true) {
                $refused++;
                $shippingRefused += $result['code'] === 'renewal_shipping_changed' ? 1 : 0;
                $shippingUnknown += $result['code'] === 'renewal_shipping_unknown' ? 1 : 0;
                $overdue += $result['code'] === YSCwciImportGate::OVERDUE_PERIODS ? 1 : 0;
            }
        }
        if ($refused > 0) {
            \WP_CLI::error(sprintf('%d of %d subscriptions were not released. The code on each line says why; those subscriptions were not changed.%s%s%s', $refused, count($ids),
                $shippingRefused > 0
                    ? sprintf(' %d would be charged a different renewal shipping: check the difference, then run again with --accept-shipping-diff.', $shippingRefused)
                    : '',
                $shippingUnknown > 0
                    ? sprintf(' The renewal shipping cannot be read for %d: follow the next step on each of those lines.', $shippingUnknown)
                    : '',
                $overdue > 0
                    ? sprintf(' %d are more than one period behind: change the next payment date on the YS CART subscription page to the date on the line, then release them there.', $overdue)
                    : ''));
        }
        \WP_CLI::success(sprintf('%d subscription(s) released.', count($ids)));
    }

    /**
     * Rebuild imported subscriptions that are still in the YS CART import gate from a subscription package.
     *
     * A re-run of a subscription package compares each subscription that is still in the import gate with the new
     * export, worked out by the same rules as the first import. When the quantity, amount, product, variation, billing
     * period, end date, saved card, payment method, renewal mode or bound delivery details differ, the row is held
     * (source_changed) and cannot be released. Once checked, this command creates a new subscription import job for the
     * same package and options that rebuilds the given subscriptions: the quantity, amount, saved card, payment method,
     * renewal mode and end date are changed to the export; they stay in the import gate. Other rows are re-run as usual
     * (skip mode).
     *
     * Only subscriptions that are still in the import gate and were never released are rebuilt. A different product,
     * variation or billing period, or an export that cannot be imported now (source_not_importable), is refused: have
     * the customer subscribe again on the YS CART site. Delivery details are never changed by the import: change them on
     * the YS CART subscription page first, then add --fulfillment-done.
     *
     * The package must still be on the site. A finished import removes its package; a check-only (dry run) job keeps it,
     * so upload the package again, run a check-only import, and give that job number.
     *
     * ## OPTIONS
     *
     * <job_id>
     * : A subscription import job that used the package (the job number shown on the import page).
     *
     * <subscription_id>...
     * : YS CART subscription ids (ys_id in the import report).
     *
     * [--fulfillment-done]
     * : The delivery details were changed on the YS CART subscription page to match the export.
     *
     * [--yes]
     * : Do not ask before creating the job.
     *
     * @subcommand subscription-rebuild
     */
    public function subscription_rebuild(array $args, array $assoc): void
    {
        $jobArg = array_shift($args);
        if (!is_string($jobArg) || preg_match('/^[1-9][0-9]{0,9}\z/', $jobArg) !== 1) {
            \WP_CLI::error('Give the subscription import job number shown on the import page, then the YS CART subscription ids.');
        }
        $ids = [];
        foreach ($args as $arg) {
            if (!(is_string($arg) && preg_match('/^[1-9][0-9]{0,9}\z/', $arg) === 1)) {
                \WP_CLI::error('Give YS CART subscription ids (ys_id in the import report).');
            }
            $ids[(int)$arg] = true;
        }
        if ($ids === [] || count($ids) > YSCwciImportOptions::REBUILD_MAX) {
            \WP_CLI::error(sprintf('Give 1 to %d YS CART subscription ids (ys_id in the import report).', YSCwciImportOptions::REBUILD_MAX));
        }
        $built = YSCwciRebuildJob::create((int)$jobArg, array_keys($ids), ($assoc['fulfillment-done'] ?? false) === true, get_current_user_id(),
            static fn (string $question) => \WP_CLI::confirm($question, $assoc));
        if ($built['job_id'] === 0) {
            \WP_CLI::error($built['code'] . ': ' . $built['message']);
        }
        \WP_CLI::success(sprintf('Job #%d created. Run `wp ys-wc-import job-run %d` (it also runs on the site schedule); the report line of each subscription says rebuilt, or why not.',
            $built['job_id'], $built['job_id']));
    }

    /**
     * Put Chinese names imported as "given family" (for example 「小明 王」) in family-first order (「王小明」).
     *
     * Looks only at orders, members, invoice records and subscriptions this plugin imported, and only at values still in the
     * "given family" form: names changed on this site, already in the new order, English or mixed names are left alone.
     * Without --yes it only lists what would change and the counts; orders not shipped yet come first. Recipients of
     * orders that have a shipping label or have shipped are not changed. Subscription delivery details are listed only:
     * change the recipient on the subscription page. Running it again finds nothing.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Write the changes (through the YS CART order, member and invoice writes, each read back).
     *
     * [--show=<n>]
     * : Lines to list per kind (default 50).
     *
     * @subcommand name-order
     */
    public function name_order(array $args, array $assoc): void
    {
        $show = (string)($assoc['show'] ?? '50');
        if (preg_match('/^[0-9]{1,5}\z/', $show) !== 1) {
            \WP_CLI::error('--show takes a number of lines.');
        }
        $plan = YSCwciNameRepair::plan();
        $line = static fn (array $changes): string => implode(', ', array_map(
            static fn (string $field, array $pair): string => sprintf('%s "%s" -> "%s"', $field, $pair[0], $pair[1]),
            array_keys($changes),
            $changes
        ));
        $writable = array_filter($plan['orders'], static fn (array $order): bool => $order['changes'] !== []);
        $unshipped = count(array_filter($writable, static fn (array $order): bool => $order['unshipped']));
        $kept = count(array_filter($plan['orders'], static fn (array $order): bool => $order['kept'] !== []));
        \WP_CLI::log(sprintf('Orders to change: %d (not shipped yet: %d). Members: %d. Invoice records: %d. '
            . 'Recipients kept (shipping label or shipped): %d. Subscriptions to change on the subscription page: %d.',
            count($writable), $unshipped, count($plan['customers']), count($plan['invoices']), $kept, count($plan['subscriptions'])));
        foreach (array_slice($plan['orders'], 0, (int)$show) as $order) {
            \WP_CLI::log(sprintf('order #%s%s %s%s', $order['number'], $order['unshipped'] ? ' (not shipped)' : '', $line($order['changes']),
                $order['kept'] !== [] ? ' (recipient kept: has a shipping label or has shipped)' : ''));
        }
        foreach (array_slice($plan['customers'], 0, (int)$show) as $customer) {
            \WP_CLI::log(sprintf('member %d %s', $customer['id'], $line($customer['changes'])));
        }
        foreach (array_slice($plan['invoices'], 0, (int)$show) as $invoice) {
            \WP_CLI::log(sprintf('invoice record %d (order %d) %s', $invoice['id'], $invoice['order_id'], $line($invoice['changes'])));
        }
        foreach (array_slice($plan['subscriptions'], 0, (int)$show) as $subscription) {
            \WP_CLI::log(sprintf('subscription %d recipient "%s" -> "%s" (change it on the subscription page)', $subscription['id'], $subscription['from'], $subscription['to']));
        }
        if (($assoc['yes'] ?? false) !== true) {
            \WP_CLI::success(sprintf('Listed only, nothing written. %d rows to change; run again with --yes to write them.',
                count($writable) + count($plan['customers']) + count($plan['invoices'])));
            return;
        }
        $done = YSCwciNameRepair::apply(['orders' => array_values($writable), 'customers' => $plan['customers'], 'invoices' => $plan['invoices']]);
        foreach ($done['refused'] as $refused) {
            \WP_CLI::warning($refused);
        }
        $message = sprintf('Written: %d orders, %d members, %d invoice records. Not written: %d.',
            $done['written']['orders'], $done['written']['customers'], $done['written']['invoices'], count($done['refused']));
        $done['refused'] === [] ? \WP_CLI::success($message) : \WP_CLI::warning($message);
    }

    /**
     * 放行行尾的下次扣款日說明：落後不超過一期（這一期下一次每小時排程扣）、匯入時從 Woo 原日期推過的（兩個日期）。
     * 還沒到、落後超過一期（說明已在訊息裡）、讀不懂的不加。
     */
    private static function scheduleNote(mixed $schedule): string
    {
        if (!is_array($schedule)) {
            return '';
        }
        $next = (string)($schedule['next_payment_date'] ?? '');

        return match ($schedule['rule'] ?? null) {
            'overdue_one_period' => sprintf(' Next payment %s has passed by at most one period: the next hourly run charges this one period.', $next),
            'overdue_period_unknown' => sprintf(' Next payment %s has passed: the next hourly run charges one period; missed periods are not collected.', $next),
            'rolled_forward' => sprintf(' Next payment moved from %s to %s at import: it was more than one period behind and missed periods are not collected.',
                (string)($schedule['source_next_payment_date'] ?? ''), $next),
            default => '',
        };
    }

    /**
     * 放行前清單的文字：放行後下一次每小時排程就會收款的筆數，每筆的下次扣款日、每期金額（商品金額＋續約運費）與收法，
     * 最後按幣別加總；金額讀不出的印 ?、另外數。
     *
     * @param array<int, array{next_payment_date: string, amount: string, amount_cents: int|null, currency: string, manual: bool}> $due
     * @return list<string>
     */
    private static function dueLines(array $due, int $total): array
    {
        $lines = [sprintf('Due on the next hourly run after release (next payment date passed by at most one period): %d of %d subscription(s).', count($due), $total)];
        foreach ($due as $id => $one) {
            $lines[] = sprintf('  #%d next payment %s, %s, %s.', $id, $one['next_payment_date'], trim(($one['amount'] === '' ? '?' : $one['amount']) . ' ' . $one['currency']),
                $one['manual'] ? 'manual renewal: an order to pay is created' : 'the saved card is charged');
        }
        if ($due === []) {
            return $lines;
        }
        $lines[] = 'Total due: ' . self::dueTotal($due) . '.';

        return $lines;
    }

    /**
     * 放行前清單：首期還沒滿一期就要扣款的（YSCwciImportGate::firstPeriodShown()），每筆寫下次扣款日與照訂閱設定哪時候扣款；
     * 離開始日不到 1 天、改成開始日＋1 天的寫舊站、新站兩個時間與晚多久。沒有就不印。
     *
     * @param array<int, array{start: string, from: string, next_payment_date: string}> $shown
     * @param array{lead: int, delay: int, anchored: bool}|null $timing
     * @return list<string>
     */
    private static function firstPeriodLines(array $shown, int $total, ?array $timing): array
    {
        if ($shown === []) {
            return [];
        }
        $lines = [sprintf('First renewal less than one billing period after the start: %d of %d subscription(s). Each is charged once, for the same amount:', count($shown), $total)];
        foreach ($shown as $id => $one) {
            $minutes = intdiv(max(0, (int)strtotime($one['next_payment_date'] . ' UTC') - (int)strtotime($one['from'] . ' UTC')), 60);
            $lines[] = ($one['from'] === $one['next_payment_date']
                ? sprintf('  #%d starts %s, next payment date %s as on the source site', $id, $one['start'], $one['next_payment_date'])
                : sprintf('  #%d source site %s, target site %s (%dh %dm later: less than one day after the start %s, and the target site takes a next payment date one day after the start at the earliest)',
                    $id, $one['from'], $one['next_payment_date'], intdiv($minutes, 60), $minutes % 60, $one['start'])) . ': ' . self::chargeTime($one['next_payment_date'], $timing) . '.';
        }

        return $lines;
    }

    /**
     * 照訂閱設定，這一期哪時候建續約訂單、哪時候扣款（YSCwciSubscriptionMapper::chargePlan()）。
     *
     * @param array{lead: int, delay: int, anchored: bool}|null $timing
     */
    private static function chargeTime(string $due, ?array $timing): string
    {
        if ($timing === null) {
            return 'the YS CART subscription settings decide the day it is charged';
        }
        $plan = YSCwciSubscriptionMapper::chargePlan($due, $timing, current_time('mysql'));
        $from = ' on the first hourly run after ' . ($plan['begun'] ? 'release' : ($timing['anchored'] ? $plan['charge'] : $plan['build']));

        return match (true) {
            $timing['anchored'] => 'charged' . $from,
            $timing['delay'] === 0 => 'renewal order created and charged' . $from,
            default => 'renewal order created' . $from . sprintf(', charged %d day(s) later', $timing['delay']),
        };
    }

    /**
     * 放行前清單的另一行：日期還沒到、但在核心提前開續約單的天數以內的（下一次每小時排程就開續約單，開單後照設定的天數扣款），
     * 筆數與按幣別的加總。讀不到核心的訂閱設定時改印一句，請操作的人先看後台訂閱設定。
     *
     * 扣款時間照核心的算法：錨定到期日（兩個設定都沒存過的 3.0.6 起核心）是到期日－提前天數＋延遲天數（已過就開單當下），
     * 否則是開單後加延遲天數。
     *
     * @param array<int, array{amount_cents: int|null, currency: string, manual?: bool}> $soon
     * @param array{lead: int, delay: int, anchored?: bool}|null $timing
     */
    private static function soonLine(array $soon, int $total, ?array $timing): string
    {
        if ($timing === null) {
            return 'The YS CART subscription settings cannot be read (how many days before the next payment date a renewal order is created, and how many days after that it is charged): '
                . 'check them on the YS CART subscription settings page before releasing. A subscription whose next payment date falls within those days is charged soon after release too.';
        }
        $when = match (true) {
            ($timing['anchored'] ?? false) !== true => $timing['delay'] === 0 ? 'charges it at once' : sprintf('charges it %d day(s) later', $timing['delay']),
            $timing['delay'] === $timing['lead'] => 'charges it on its next payment date',
            $timing['delay'] < $timing['lead'] => sprintf('charges it %d day(s) before its next payment date, or at once when that time has passed', $timing['lead'] - $timing['delay']),
            default => sprintf('charges it %d day(s) after its next payment date', $timing['delay'] - $timing['lead']),
        };
        $line = sprintf('Due within %d day(s) after release (next payment date not reached yet, but within the %d day(s) ahead that renewal orders are created, so the next hourly run creates the renewal order and %s): %d of %d subscription(s)',
            $timing['lead'], $timing['lead'], $when, count($soon), $total);
        // 手動續約的不扣卡，只開一張待付款的續約單：另外數。
        $manual = count(array_filter($soon, static fn (array $one): bool => ($one['manual'] ?? false) === true));

        return $line . ($soon === [] ? '.' : ', total ' . self::dueTotal($soon) . '.')
            . ($manual > 0 ? sprintf(' %d of them are manual renewals: an order to pay is created, no card is charged.', $manual) : '');
    }

    /**
     * 按幣別加總（分）；金額讀不出的不加，另外數。
     *
     * @param array<int, array{amount_cents: int|null, currency: string}> $items
     */
    private static function dueTotal(array $items): string
    {
        $sums = [];
        $unknown = 0;
        foreach ($items as $one) {
            if ($one['amount_cents'] === null) {
                $unknown++;
                continue;
            }
            $sums[$one['currency']] = ($sums[$one['currency']] ?? 0) + $one['amount_cents'];
        }
        $parts = [];
        foreach ($sums as $currency => $cents) {
            $parts[] = trim(intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT) . ' ' . $currency);
        }

        return ($parts === [] ? '?' : implode(' + ', $parts)) . ($unknown > 0 ? sprintf('; the amount cannot be read for %d', $unknown) : '');
    }

    /** 放行行尾的續約運費鎖定結果（YSCwciImportGate::release() 的 renewal_shipping）。 */
    private static function lockNote(mixed $lock): string
    {
        if (!is_array($lock)) {
            return '';
        }
        $charged = (string)($lock['charged'] ?? '') === '' ? '?' : (string)$lock['charged'];

        return match ($lock['state'] ?? null) {
            'fixed' => sprintf(' Renewal shipping fixed at %s.', (string)($lock['fixed_total'] ?? '')),
            'not_fixed' => sprintf(' Renewal shipping not fixed: renewals charge %s worked out from the delivery details.', $charged),
            'core_missing' => sprintf(' Renewal shipping not fixed: this YS CART core cannot fix it; renewals charge %s worked out from the delivery details.', $charged),
            'unknown' => ' Renewal shipping lock cannot be read.',
            default => '',
        };
    }

    private function secret(string $question): string
    {
        $value = \cli\prompt($question, false, ': ', true);

        return is_string($value) ? $value : '';
    }

    /**
     * --password-stdin：沒給或 --no-password-stdin → false；只給旗標 → true；帶了值（--password-stdin=…）就停，
     * 那個值不印出來（它已經留在 shell 歷史裡）。
     *
     * @param array<string, mixed> $assoc
     */
    private function wantsStdin(array $assoc): bool
    {
        if (!array_key_exists('password-stdin', $assoc) || $assoc['password-stdin'] === false) {
            return false;
        }
        if ($assoc['password-stdin'] !== true) {
            $this->fail('password_stdin_value');
        }

        return true;
    }

    /** 從標準輸入讀第一行當口令（去掉行尾的 \r\n）；標準輸入是終端機、或什麼都沒讀到就停。 */
    private function stdinSecret(): string
    {
        if (($this->isTty)()) {
            $this->fail('password_stdin_tty');
        }
        $handle = $this->input();
        $line = is_resource($handle) ? fgets($handle, 4097) : false;
        if (!is_string($line)) {
            $this->fail('password_stdin_missing');
        }

        return rtrim($line, "\r\n");
    }

    /** @return resource|null */
    private function input()
    {
        if ($this->stdin !== null) {
            return $this->stdin;
        }

        return defined('STDIN') ? STDIN : null;
    }

    /**
     * --token-ids 的值 → 由小到大、去重的 id；重複的另外列出。空的、有空項目、不是正整數就停，什麼都不讀。
     *
     * @return array{ids: array<int, int>, duplicates: array<int, int>}
     */
    private function tokenIds(mixed $raw): array
    {
        if (!is_string($raw) || trim(str_replace(',', '', $raw)) === '') {
            $this->fail('token_ids_empty');
        }
        $ids = [];
        $duplicates = [];
        foreach (explode(',', $raw) as $item) {
            $item = trim($item);
            if ($item === '') {
                $this->fail('token_ids_blank_item');
            }
            if (preg_match('/^[1-9][0-9]{0,17}\z/', $item) !== 1) {
                $shown = substr((string)preg_replace('/[^\x21-\x7e]/', '?', $item), 0, 20);
                $this->fail('token_ids_not_positive_integer', 'Not a valid id: "' . $shown . '".');
            }
            $id = (int)$item;
            if (isset($ids[$id])) {
                $duplicates[$id] = true;
                continue;
            }
            $ids[$id] = true;
        }
        $ids = array_keys($ids);
        sort($ids);
        $duplicates = array_keys($duplicates);
        sort($duplicates);

        return ['ids' => $ids, 'duplicates' => $duplicates];
    }

    private function readFile(string $path, string $reason): string
    {
        $content = $path !== '' && is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if (!is_string($content) || $content === '') {
            $this->fail($reason);
        }

        return $content;
    }

    /** 新檔路徑：資料夾要存在、在網站目錄外、檔案還不存在。 */
    private function newFilePath(string $path): string
    {
        if (trim($path) === '') {
            $this->fail('out_missing');
        }
        $dir = realpath(dirname($path));
        $name = basename($path);
        if ($dir === false || !is_dir($dir) || $name === '' || $name === '.' || $name === '..') {
            $this->fail('out_dir_missing');
        }

        $full = self::norm($dir) . '/' . $name;
        $site = YSCwciSitePaths::fromWordPress();
        if ($site->exposes($path) || $site->exposes($full)) {
            $this->fail('out_inside_site');
        }
        // 檔名本身是連結時（連結的目標還不存在也算），寫下去會落在別的地方。
        if (file_exists($full) || is_link($full)) {
            $this->fail('out_exists');
        }

        return $full;
    }

    private function writeNewFile(string $path, string $content): void
    {
        $previous = umask(0077);
        $handle = @fopen($path, 'xb');
        umask($previous);
        if ($handle === false) {
            $this->fail('out_write_failed');
        }
        $written = fwrite($handle, $content);
        fclose($handle);
        @chmod($path, 0600);
        if ($written !== strlen($content)) {
            @unlink($path);
            $this->fail('out_write_failed');
        }
    }

    private static function norm(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    private function fail(string $reason, string $detail = ''): never
    {
        \WP_CLI::error($reason . ' - ' . ($detail !== '' ? $detail . ' ' : '') . (self::HINTS[$reason] ?? 'See the job report.'));
        exit(1);
    }
}
