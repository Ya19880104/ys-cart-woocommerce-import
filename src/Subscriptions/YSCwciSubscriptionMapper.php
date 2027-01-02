<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Subscriptions;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields;
use YangSheep\YsCartWooImport\YsCart\YSCwciPersonName;
use YangSheep\YsCartWooImport\YsCart\YSCwciTaiwanAddress;

/**
 * 一筆 Woo 訂閱（subscriptions.jsonl 的一列）→ YS CART 訂閱表的寫入資料。
 *
 * 純函式：不讀資料庫、不寫任何東西。對應表查到的 id 由匯入器解析好，從 $refs 傳進來。
 * 擋下的列不回寫入資料（data 為空陣列），原因碼全部列出。
 *
 * 狀態規則：匯入的訂閱一律交給核心的匯入閘門（YSCwciImportGate），所以都寫成閘門收的樣子：
 * - active、on-hold：suspended＋paused，suspended_at＝hold_since＝匯入時間，要有下次扣款日。
 *   不寫 on-hold＋payment_declined：那種列會被核心的需處理自動取消，閘門也不收。
 * - 來源 on-hold（不論有沒有未付續約單）在警告與摘要標 source_on_hold，給店家判斷要不要放行；未付續約單數照記。
 * - pending 與其他狀態：不匯入。
 * 暫停起算時間用匯入時間：帶來源站的舊日期，閘門不收（核心也會把它當成過期暫停）。
 */
final class YSCwciSubscriptionMapper
{
    public const DEFAULT_GATEWAY_MAP = ['cwtpfw' => 'ys_ec_tappay_credit'];
    public const MAX_INTERVAL = 52;
    public const SUPPORTED_PERIODS = ['week'];

    private const UNPAID_RENEWAL_STATUSES = ['pending', 'failed', 'on-hold'];

    /**
     * @param array<string, mixed> $record     匯出列
     * @param array<string, mixed> $refs       匯入器解析好的對應：customer_id、user_id、product_id、variant_id、initial_order_id、card_id
     * @param string               $importTime 站台時間 Y-m-d H:i:s
     * @param array<string, mixed> $gatewayMap 額外的付款方式對應（Woo gateway id → YS gateway id）
     * @param array<string, string> $shippingMethodMap Woo 運送方式（方式 id:實例 id 或方式 id）→ YS CART 物流方式 id
     * @param array{lead: int, delay: int, anchored: bool}|null $timing 核心的續約時機設定（YSCwciImportGate::renewalTiming()），只用在說明的句子
     * @return array{decision: string, reasons: array<int, string>, warnings: array<int, string>, data: array<string, mixed>, summary: array<string, mixed>, renewals: array<int, array<string, mixed>>, fulfillment: array<string, string>, first_period: array{kind: string, start: string, from: string, next_payment_date: string, cycle: array{billing_period: string, billing_interval: int}}|null}
     */
    public static function map(array $record, array $refs, string $importTime, \DateTimeZone $siteTz, array $gatewayMap = [], array $shippingMethodMap = [],
        array $methodTypes = [], ?array $timing = null): array
    {
        // 履約（運送方式、門市、收件人）：這裡只對照與檢查，結果以代碼放進摘要與對應表。收件資料由匯入器在進閘門後
        // 交給核心綁定（bindInput()）；對不到的不擋匯入，訂閱照樣進匯入閘門（暫停、不扣款），報告標出來。
        $fulfillment = self::fulfillment($record, $shippingMethodMap, $methodTypes);

        $reasons = [];
        $warnings = [];
        // 報告裡給店家看的說明，一項一句（代碼另在 warnings）。
        $notes = [];

        $sourceStatus = self::normalizeStatus((string)($record['status'] ?? ''));
        $renewals = self::renewalSequence(is_array($record['renewals'] ?? null) ? $record['renewals'] : []);
        $unpaid = self::unpaidRenewalCount($record);

        $state = self::decideState($sourceStatus, $importTime);
        if (isset($state['blocked'])) {
            $reasons[] = $state['blocked'];
        }
        if ($sourceStatus === 'on-hold') {
            $warnings[] = 'source_on_hold';
        }

        // 品項：只收一個品項。
        $items = array_values(array_filter((array)($record['items'] ?? []), 'is_array'));
        $item = $items[0] ?? [];
        if ($items === []) {
            $reasons[] = 'no_items';
        } elseif (count($items) > 1) {
            $reasons[] = 'multiple_items';
        }

        // 週期。
        $period = (string)($record['billing_period'] ?? '');
        $intervalRaw = $record['billing_interval'] ?? 0;
        $interval = is_int($intervalRaw) || (is_string($intervalRaw) && preg_match('/^[0-9]{1,3}\z/', $intervalRaw) === 1) ? (int)$intervalRaw : 0;
        if (!in_array($period, self::SUPPORTED_PERIODS, true) || $interval < 1 || $interval > self::MAX_INTERVAL) {
            $reasons[] = 'period_unsupported';
        }

        // 日期。
        $schedule = is_array($record['schedule'] ?? null) ? $record['schedule'] : [];
        $start = self::toSiteTime((string)($schedule['start'] ?? ''), $siteTz);
        $next = self::toSiteTime((string)($schedule['next_payment'] ?? ''), $siteTz);
        $endRaw = (string)($schedule['end'] ?? '');
        $end = $endRaw === '' ? null : self::toSiteTime($endRaw, $siteTz);
        if ($start === null) {
            $reasons[] = 'start_missing';
        }
        if ($endRaw !== '' && $end === null) {
            $reasons[] = 'end_invalid';
        }
        if ((string)($schedule['trial_end'] ?? '') !== '') {
            $reasons[] = 'trial_present';
        }
        // 閘門只收有下次扣款日的列，放行時也要帶這個日期。
        if (!isset($state['blocked']) && $next === null) {
            $reasons[] = 'next_payment_missing';
        }
        // 下次扣款日已過（照標準訂閱流程，落後的期數不補收）：落後不超過一期保留原日期，放行後核心下一次每小時排程只收這一期；
        // 超過一期就推到第一個晚於匯入時間的週期日寫進核心，原日期記在摘要與對應表，報告標 next_payment_rolled。
        // 首期已付、下次扣款日離開始日還沒滿一期（舊站改早）：見 firstPeriodPlan()；離開始日不到 1 天的改成開始日＋1 天，標 first_period_moved。
        $schedulePlan = ['rule' => 'on_schedule', 'next_payment_date' => $next, 'first' => null];
        if ($next !== null && in_array($period, self::SUPPORTED_PERIODS, true) && $interval >= 1 && $interval <= self::MAX_INTERVAL) {
            $schedulePlan = self::nextPaymentPlan(($record['parent_paid'] ?? false) === true ? $start : null, $next, $importTime, $period, $interval);
        }
        $storedNext = $schedulePlan['next_payment_date'];
        $first = $schedulePlan['first'];
        $moved = $first !== null && $first['from'] !== $first['next_payment_date'];
        if ($schedulePlan['rule'] === 'rolled_forward') {
            $warnings[] = 'next_payment_rolled';
            $notes[] = sprintf('下次扣款日 %s 已落後超過一期，照標準訂閱流程不補收落後的期數：已改成下一個週期日 %s。', $next, $storedNext);
        }
        if ($first !== null) {
            if ($moved) {
                $warnings[] = 'first_period_moved';
            }
            $notes[] = self::firstPeriodNote($first, $timing, $importTime);
        }
        if ($schedulePlan['rule'] !== 'rolled_forward' && $storedNext !== null && $storedNext < $importTime) {
            $warnings[] = 'next_payment_past';
            $notes[] = sprintf('下次扣款日 %s 已過、落後不到一期：%s放行後一小時內會建這一期的訂單%s，只扣這一期。', $storedNext, $moved ? '' : '保留原日期，',
                $timing !== null && !$timing['anchored'] && $timing['delay'] > 0 ? sprintf('，再過 %d 天扣款', $timing['delay']) : '並扣款');
        }

        // 金額。
        $currency = (string)($record['currency'] ?? '');
        if (preg_match('/^[A-Z]{3}\z/', $currency) !== 1) {
            $reasons[] = 'currency_invalid';
        }
        $totals = is_array($record['totals'] ?? null) ? $record['totals'] : [];
        $amountCents = self::cents($item['total'] ?? null);
        $shippingCents = self::cents($totals['shipping_total'] ?? '0');
        $totalCents = self::cents($totals['total'] ?? null);
        if ($amountCents === null || $amountCents <= 0 || $shippingCents === null) {
            $reasons[] = 'amount_invalid';
        } elseif ($items !== [] && count($items) === 1 && ($totalCents === null || $totalCents !== $amountCents + $shippingCents)) {
            $reasons[] = 'total_mismatch';
        }
        // 費用行：金額與稅都是 0 的略過（報告寫一句），其他費用照擋。
        $fees = self::feeLines($record);
        if ($fees['blocked']) {
            $reasons[] = 'fees_present';
        } elseif ($fees['zero'] > 0) {
            $warnings[] = 'zero_fee_skipped';
            $notes[] = sprintf('來源訂閱有 %d 行 0 元費用，金額與稅都是 0，不影響扣款金額：匯入時略過這些費用行。', $fees['zero']);
        }
        if ((int)($record['coupons_count'] ?? 0) > 0 || (self::cents($totals['discount_total'] ?? '0') ?? 1) !== 0) {
            $reasons[] = 'discount_present';
        }
        if ((self::cents($record['sign_up_fee'] ?? '0') ?? 1) !== 0) {
            $reasons[] = 'sign_up_fee_present';
        }
        if ((self::cents($totals['total_tax'] ?? '0') ?? 1) !== 0 || (self::cents($totals['shipping_tax'] ?? '0') ?? 1) !== 0
            || (self::cents($item['tax_total'] ?? '0') ?? 1) !== 0) {
            $reasons[] = 'tax_present';
        }

        // 首期單：沒有付款紀錄時，有已付款的續約單（例如首期單取消、同一天改由續約單收款）照常匯入並在報告寫明；一張都沒有才擋。
        $paidRenewals = count(array_filter($renewals, static fn (array $r): bool => $r['paid']));
        if (($record['parent_paid'] ?? false) !== true) {
            if ($paidRenewals > 0) {
                $warnings[] = 'initial_order_unpaid_renewal_paid';
                $notes[] = sprintf('首期單沒有付款紀錄，但有 %d 張續約單已付款：照常匯入；放行前請在來源站核對這筆的扣款紀錄。', $paidRenewals);
            } else {
                $reasons[] = 'initial_order_unpaid';
            }
        }

        // 對應表。
        $customerId = (int)($refs['customer_id'] ?? 0);
        $productId = (int)($refs['product_id'] ?? 0);
        $variantId = isset($refs['variant_id']) && (int)$refs['variant_id'] > 0 ? (int)$refs['variant_id'] : null;
        $initialOrderId = (int)($refs['initial_order_id'] ?? 0);
        $cardId = isset($refs['card_id']) && (int)$refs['card_id'] > 0 ? (int)$refs['card_id'] : null;
        $sourceVariation = (string)($item['source_variation_id'] ?? '');
        if ($customerId <= 0) {
            $reasons[] = 'customer_missing';
        }
        if ($productId <= 0) {
            $reasons[] = 'product_missing';
        }
        if ($sourceVariation !== '' && $sourceVariation !== '0' && $variantId === null) {
            $reasons[] = 'variant_missing';
        }
        // 品項沒有變體、單品訂閱的方案列也沒匯進來，而 YS 商品要用規格才能買：不建立沒有規格的訂閱。
        if (($refs['plan_required'] ?? false) === true) {
            $reasons[] = 'variant_missing';
        }
        if ($initialOrderId <= 0) {
            $reasons[] = 'initial_order_missing';
        }

        // 付款方式與卡片。
        $manual = ($record['requires_manual_renewal'] ?? false) === true;
        $gateways = self::gatewayMap($gatewayMap);
        $sourceGateway = (string)($record['payment_method'] ?? '');
        $gatewayId = $gateways[$sourceGateway] ?? null;
        if ($manual) {
            $warnings[] = 'manual_renewal';
        } else {
            if ($gatewayId === null) {
                $reasons[] = 'gateway_unmapped';
            }
            if ($cardId === null) {
                $reasons[] = 'card_missing';
            }
        }

        $reasons = array_values(array_unique($reasons));
        $summary = [
            'source_id' => (string)($record['source_id'] ?? ''),
            'source_status' => $sourceStatus,
            'status' => $state['status'] ?? '',
            'hold_reason' => $state['hold_reason'] ?? null,
            'billing_period' => $period,
            'billing_interval' => $interval,
            'next_payment_date' => $storedNext,
            'source_next_payment_date' => $next,
            'next_payment_rule' => $schedulePlan['rule'],
            'amount' => $amountCents === null ? '' : self::money($amountCents),
            'renewal_shipping_total' => $shippingCents === null ? '' : self::money($shippingCents),
            'renewal_payment_mode' => $manual ? 'manual' : 'automatic',
            'token_source' => (string)($record['token_source'] ?? ''),
            'renewal_count' => count($renewals),
            'unpaid_renewal_count' => $unpaid,
            'paid_renewal_count' => $paidRenewals,
            'zero_fee_count' => $fees['zero'],
            'source_on_hold' => $sourceStatus === 'on-hold',
            'warnings' => $warnings,
            'notes' => $notes,
        ] + $fulfillment;

        if ($reasons !== []) {
            return ['decision' => 'blocked', 'reasons' => $reasons, 'warnings' => $warnings, 'data' => [], 'summary' => $summary, 'renewals' => $renewals,
                'fulfillment' => $fulfillment, 'first_period' => $first];
        }

        $data = [
            'customer_id' => $customerId,
            'user_id' => (int)($refs['user_id'] ?? 0),
            'product_id' => $productId,
            'variant_id' => $variantId,
            'status' => $state['status'],
            'product_title' => (string)($item['name'] ?? ''),
            'variant_label' => '',
            'quantity' => max(1, (int)($item['quantity'] ?? 1)),
            'amount' => self::money((int)$amountCents),
            'next_amount' => self::money((int)$amountCents),
            'currency' => $currency,
            'billing_period' => $period,
            'billing_interval' => $interval,
            'start_date' => $start,
            'end_date' => $end,
            'next_payment_date' => $storedNext,
            'gateway_id' => $gatewayId,
            'card_id' => $cardId,
            'initial_order_id' => $initialOrderId,
            'renewal_shipping_total' => self::money((int)$shippingCents),
            'schedule_authority' => 'core',
            'renewal_payment_mode' => $manual ? 'manual' : 'automatic',
            'hold_reason' => $state['hold_reason'],
            'hold_since' => $state['hold_since'],
            'suspended_at' => $state['suspended_at'],
        ];

        return ['decision' => 'import', 'reasons' => [], 'warnings' => $warnings, 'data' => $data, 'summary' => $summary, 'renewals' => $renewals,
            'fulfillment' => $fulfillment, 'first_period' => $first];
    }

    /**
     * 履約對照（只有代碼與物流方式 id，不含收件內容）：運送方式對不對得到、門市與收件人齊不齊。
     * 對照以 Woo 的方式 id（可加實例 id）為鍵，方式名稱不參與。
     * 對到的 YS CART 物流方式是宅配（$methodTypes 裡是 home）時，訂閱上留著的門市（顧客從超商改宅配留下的）不用：
     * 門市記 pickup_store_ignored，收件人照宅配要街道地址。型別不知道時照舊，門市交給核心判斷。
     *
     * @param array<string, mixed>  $record
     * @param array<string, string> $shippingMethodMap
     * @param array<string, string> $methodTypes YS CART 物流方式 id → 型別（home、cvs），匯入器向核心讀
     * @return array{shipping_method: string, woo_shipping_method: string, ys_shipping_method_id: string, pickup_store: string, recipient: string}
     */
    public static function fulfillment(array $record, array $shippingMethodMap, array $methodTypes = []): array
    {
        $shippingPlan = YSCwciMigrationFields::shippingMethod(is_array($record['shipping_methods'] ?? null) ? $record['shipping_methods'] : [], $shippingMethodMap);
        $store = YSCwciMigrationFields::pickupStore($record['pickup_store'] ?? null);
        $home = $shippingPlan['status'] === 'mapped' && ($methodTypes[$shippingPlan['ys_method']] ?? '') === 'home';
        $ignored = $home && $store['reason'] !== 'missing';

        return [
            'shipping_method' => $shippingPlan['status'],
            'woo_shipping_method' => $shippingPlan['woo_method'],
            'ys_shipping_method_id' => $shippingPlan['ys_method'],
            'pickup_store' => $ignored ? 'pickup_store_ignored' : ($store['ok'] ? 'ready' : $store['reason']),
            'recipient' => YSCwciMigrationFields::recipient($record['recipient'] ?? null, $store['ok'] && !$home),
        ];
    }

    /**
     * 核心 YSSubscriptionImportGate::bind_fulfillment() 要的收件欄位（source、import_ref 由閘門轉接補上）。
     * 運送方式要對到、門市有帶就要合格、收件人要齊；不齊時回第一個原因，不送。
     * 收件人帶進 billing_*（核心用這組當收件地址）；國家依序取收件人地址、訂閱收件地址、帳單地址。
     * 宅配不帶門市三欄；超商帶門市三欄，地址可以空著。每個值都是字串（核心只收文字）。
     * 物流方式是宅配、訂閱上卻留著門市時，門市不帶、照常綁宅配，notes 記 pickup_store_ignored（沒送成時也記）。
     * 台灣地址的縣市、鄉鎮換成 YS CART 的放法（YSCwciTaiwanAddress）；宅配拆不出縣市時不送，原因 recipient_city_missing。
     * $legacyLayout＝true：照舊版的放法（同名欄位直接放、不檢查縣市），比對舊版已綁好的收件資料用。
     *
     * @param array<string, mixed>  $record
     * @param array<string, string> $shippingMethodMap
     * @param array<string, string> $methodTypes 見 fulfillment()
     * @return array{ok: bool, reason: string, fields: array<string, string>, notes: list<string>}
     */
    public static function bindInput(array $record, array $shippingMethodMap, array $methodTypes = [], bool $legacyName = false, bool $legacyLayout = false): array
    {
        $plan = self::fulfillment($record, $shippingMethodMap, $methodTypes);
        $ignored = $plan['pickup_store'] === 'pickup_store_ignored';
        $notes = $ignored ? ['pickup_store_ignored'] : [];
        $refused = static fn (string $reason): array => ['ok' => false, 'reason' => $reason, 'fields' => [], 'notes' => $notes];
        $shipping = match ($plan['shipping_method']) {
            'mapped' => '',
            'missing' => 'shipping_method_missing',
            'multiple_shipping' => 'shipping_method_multiple',
            default => 'shipping_method_unmapped',
        };
        if ($shipping !== '') {
            return $refused($shipping);
        }
        $store = YSCwciMigrationFields::pickupStore($record['pickup_store'] ?? null);
        if (!$ignored && !$store['ok'] && $store['reason'] !== 'missing') {
            return $refused('pickup_store_invalid');
        }
        if ($plan['recipient'] !== 'ready') {
            return $refused('recipient_' . $plan['recipient']);
        }

        $recipient = (array)$record['recipient'];
        $address = is_array($recipient['address'] ?? null) ? $recipient['address'] : [];
        $text = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $located = self::recipientPlace($record, $legacyLayout);
        $country = $located['country'];
        $place = $located['place'];
        $fields = [
            'shipping_method_id' => $plan['ys_shipping_method_id'],
            'billing_name' => self::recipientName($record, $legacyName) ?? $text($recipient['name'] ?? null),
            'billing_phone' => $text($recipient['phone'] ?? null),
            'billing_country' => $country,
            'billing_postcode' => $text($address['postcode'] ?? null),
            'billing_state' => $place['state'],
            'billing_city' => $place['city'],
            'billing_district' => $place['district'],
            'billing_address' => $place['address'],
            'billing_address2' => $text($address['address_2'] ?? null),
        ];
        if (!$legacyLayout && !($store['ok'] && !$ignored) && $place['city'] === '') {
            // 宅配要有縣市（核心 normalize_destination 的規則）：拆不出縣市的這裡就不送，報告單獨列出訂閱編號與下一步。
            return $refused('recipient_city_missing');
        }
        if ($store['ok'] && !$ignored) {
            $fields += [
                'cvs_store_id' => $store['columns']['cvs_store_id'],
                'cvs_store_name' => $store['columns']['cvs_store_name'],
                'cvs_store_address' => $store['columns']['cvs_store_addr'],
            ];
        }

        return ['ok' => true, 'reason' => '', 'fields' => $fields, 'notes' => $notes];
    }

    /**
     * 訂閱收件地址的國家與縣市、鄉鎮放法（bindInput() 用的同一份）：國家依序取收件人地址、訂閱收件地址、帳單地址；
     * 台灣地址換成 YS CART 的放法（和客戶、訂單同一支，見 YSCwciTaiwanAddress）。$legacyLayout＝舊版的放法（同名欄位直接放），
     * 比對舊版綁好的用，code 記 legacy_layout。code、reason 只是代碼，報告用，不含地址內容。
     *
     * @return array{country: string, place: array{state: string, city: string, district: string, address: string}, code: string, reason: string}
     */
    public static function recipientPlace(array $record, bool $legacyLayout = false): array
    {
        $recipient = is_array($record['recipient'] ?? null) ? $record['recipient'] : [];
        $address = is_array($recipient['address'] ?? null) ? $recipient['address'] : [];
        $text = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $country = '';
        foreach ([$address, is_array($record['shipping'] ?? null) ? $record['shipping'] : [], is_array($record['billing'] ?? null) ? $record['billing'] : []] as $source) {
            $country = strtoupper($text($source['country'] ?? null));
            if ($country !== '') {
                break;
            }
        }
        $place = ['state' => $text($address['state'] ?? null), 'city' => $text($address['city'] ?? null), 'district' => '', 'address' => $text($address['address_1'] ?? null)];
        if ($legacyLayout) {
            return ['country' => $country, 'place' => $place, 'code' => 'legacy_layout', 'reason' => ''];
        }
        // 郵遞區號只給台灣地址的四種寫法核對用（YSCwciTaiwanAddress::shapes()），回傳的 place 不帶。
        $result = YSCwciTaiwanAddress::normalize($place + ['postcode' => $text($address['postcode'] ?? null)], $country === 'TW',
            YSCwciTaiwanAddress::coreList()['list'], YSCwciTaiwanAddress::coreList()['zips']);
        $moved = $result['address'];

        return ['country' => $country, 'place' => ['state' => (string)$moved['state'], 'city' => (string)$moved['city'], 'district' => (string)$moved['district'],
            'address' => (string)$moved['address']], 'code' => $result['code'], 'reason' => $result['reason']];
    }

    /** Woo 訂閱的續約運費（totals.shipping_total，兩位小數；沒有這一欄同 map() 當 0）；讀不懂回空字串。 */
    /**
     * 收件人姓名：收件姓名有字用收件的，沒有用帳單的（和匯出端 recipient 同一條規則），照中文順序接（YSCwciPersonName::join()）。
     * 套件的訂閱沒有帶姓名兩欄時回 null（呼叫端改用 recipient.name）。$legacy＝true：舊版的接法「名 姓」，
     * 比對舊版已綁好的收件資料用。
     */
    public static function recipientName(array $record, bool $legacy = false): ?string
    {
        $names = [];
        foreach (['shipping', 'billing'] as $type) {
            $address = is_array($record[$type] ?? null) ? $record[$type] : [];
            if (!array_key_exists('first_name', $address) && !array_key_exists('last_name', $address)) {
                continue;
            }
            $first = is_string($address['first_name'] ?? null) ? $address['first_name'] : '';
            $last = is_string($address['last_name'] ?? null) ? $address['last_name'] : '';
            $names[] = $legacy ? trim(trim($first) . ' ' . trim($last)) : YSCwciPersonName::join($first, $last);
        }
        foreach ($names as $name) {
            if ($name !== '') {
                return $name;
            }
        }

        return $names === [] ? null : '';
    }

    public static function wooShippingTotal(array $record): string
    {
        $totals = is_array($record['totals'] ?? null) ? $record['totals'] : [];

        return self::moneyText($totals['shipping_total'] ?? '0') ?? '';
    }

    /** 金額文字 → 兩位小數（120 → 120.00）；不是金額或超過兩位有效小數回 null。 */
    public static function moneyText(mixed $value): ?string
    {
        $cents = self::cents($value);

        return $cents === null ? null : self::money($cents);
    }

    /** 來源訂閱還沒付款的續約單張數（和匯入摘要的 unpaid_renewal_count 同一個算法），重跑時舊站變成保留中寫進報告。 */
    public static function unpaidRenewalCount(array $record): int
    {
        $renewals = self::renewalSequence(is_array($record['renewals'] ?? null) ? $record['renewals'] : []);

        return count(array_filter($renewals, static fn (array $r): bool => !$r['paid'] && in_array($r['status'], self::UNPAID_RENEWAL_STATUSES, true)));
    }

    /** 來源訂閱的狀態（小寫、去掉 wc- 開頭），重跑時和對應表記的比。 */
    public static function sourceStatus(array $record): string
    {
        return self::normalizeStatus((string)($record['status'] ?? ''));
    }

    /** 來源 UTC 時間（ATOM 或 Y-m-d H:i:s）→ 站台時間 Y-m-d H:i:s；讀不懂回 null。 */
    public static function toSiteTime(string $value, \DateTimeZone $siteTz): ?string
    {
        $value = trim($value);
        if ($value === '' || $value === '0') {
            return null;
        }

        $formats = [DATE_ATOM, 'Y-m-d\TH:i:sP', 'Y-m-d H:i:s'];
        foreach ($formats as $format) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
            $errors = \DateTimeImmutable::getLastErrors();
            if ($dt instanceof \DateTimeImmutable && ($errors === false || ((int)$errors['warning_count'] === 0 && (int)$errors['error_count'] === 0))) {
                return $dt->setTimezone($siteTz)->format('Y-m-d H:i:s');
            }
        }

        return null;
    }

    /**
     * 續約單依建立時間排序，序號從 1 開始。
     *
     * @param array<int, mixed> $renewals
     * @return array<int, array{seq: int, source_order_id: string, status: string, paid: bool}>
     */
    public static function renewalSequence(array $renewals): array
    {
        $rows = [];
        foreach ($renewals as $renewal) {
            if (!is_array($renewal)) {
                continue;
            }
            $rows[] = [
                'source_order_id' => (string)($renewal['source_order_id'] ?? ''),
                'created_at' => (string)($renewal['created_at'] ?? ''),
                'status' => self::normalizeStatus((string)($renewal['status'] ?? '')),
                'paid' => ($renewal['paid'] ?? false) === true,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return [$a['created_at'], (int)$a['source_order_id']] <=> [$b['created_at'], (int)$b['source_order_id']];
        });

        $out = [];
        foreach ($rows as $index => $row) {
            $out[] = ['seq' => $index + 1, 'source_order_id' => $row['source_order_id'], 'status' => $row['status'], 'paid' => $row['paid']];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, string>
     */
    public static function gatewayMap(array $extra): array
    {
        $map = self::DEFAULT_GATEWAY_MAP;
        foreach ($extra as $from => $to) {
            $from = (string)$from;
            $to = is_string($to) ? $to : '';
            if (preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $from) === 1 && preg_match('/^[a-z0-9_]{1,50}\z/', $to) === 1) {
                $map[$from] = $to;
            }
        }

        return $map;
    }

    /**
     * 下次扣款日的處理（$next、$now 都是站台時間 Y-m-d H:i:s）：
     * on_schedule（還沒到，含同一刻）、overdue_one_period（已過、落後不超過一期：保留原日期）、
     * rolled_forward（落後超過一期：next_payment_date 是第一個晚於 $now 的週期日，從原日期一期一期往後推）、
     * unknown（日期讀不懂或週期不認得：不推，照原日期）。
     *
     * @return array{rule: string, next_payment_date: string}
     */
    public static function nextPaymentRule(string $next, string $now, string $period, int $interval): array
    {
        $unknown = ['rule' => 'unknown', 'next_payment_date' => $next];
        if (!self::isSiteTime($next) || !self::isSiteTime($now)) {
            return $unknown;
        }
        if (strcmp($now, $next) <= 0) {
            return ['rule' => 'on_schedule', 'next_payment_date' => $next];
        }
        $date = self::advancePeriod($next, $period, $interval);
        if ($date === null) {
            return $unknown;
        }
        if (strcmp($now, $date) <= 0) {
            return ['rule' => 'overdue_one_period', 'next_payment_date' => $next];
        }
        for ($steps = 0; $steps < 5000 && strcmp($date, $now) <= 0; $steps++) {
            $date = self::advancePeriod($date, $period, $interval);
            if ($date === null) {
                return $unknown;
            }
        }

        return strcmp($date, $now) > 0 ? ['rule' => 'rolled_forward', 'next_payment_date' => $date] : $unknown;
    }

    /**
     * 匯入時的下次扣款日：先照 nextPaymentRule()，再看首期（$start 是已付首期的開始日；首期沒付給 null，不看首期）。
     * first：首期還沒滿一期就要扣款時的 firstPeriodPlan()，加 start（開始日）與 from（改之前的日期；沒有改就和 next_payment_date 相同），其他是 null。
     *
     * @return array{rule: string, next_payment_date: string, first: array{kind: string, start: string, from: string, next_payment_date: string, cycle: array{billing_period: string, billing_interval: int}}|null}
     */
    public static function nextPaymentPlan(?string $start, string $next, string $now, string $period, int $interval): array
    {
        $plan = self::nextPaymentRule($next, $now, $period, $interval);
        $first = $start === null ? null : self::firstPeriodPlan($start, $plan['next_payment_date'], $period, $interval);
        if ($first === null) {
            return $plan + ['first' => null];
        }
        $from = $plan['next_payment_date'];
        if ($first['next_payment_date'] !== $from) {
            // 日期晚了不到 1 天：落後不超過一期的規則用新的日期再看一次（可能變成還沒到）。
            $rule = $plan['rule'] === 'rolled_forward' ? $plan['rule'] : self::nextPaymentRule($first['next_payment_date'], $now, $period, $interval)['rule'];
            $plan = ['rule' => $rule, 'next_payment_date' => $first['next_payment_date']];
        }

        return $plan + ['first' => ['start' => $start, 'from' => $from] + $first];
    }

    /**
     * 首期已經付清、下次扣款日 $next 卻在「開始日 $start＋一期」之前（舊站對齊扣款日、把第一次續扣改早）：核心會當成首期已付的期間、
     * 把日期往後改，所以要在首期單記下首期實際的長度 cycle（日或週的整數倍，核心只收 1～52；加上開始日不晚於下次扣款日）。
     * 離開始日不到 1 天的沒有這麼短的長度可記：下次扣款日改成開始日＋1 天。日期相差照站台時間算，不進位。
     * kind：same_time（差不到 1 分鐘）、under_day（不到 1 天，含比開始日早）、short（1 天以上，日期不變）。滿一期、讀不懂回 null。
     *
     * @return array{kind: string, next_payment_date: string, cycle: array{billing_period: string, billing_interval: int}}|null
     */
    public static function firstPeriodPlan(string $start, string $next, string $period, int $interval): ?array
    {
        $full = self::advancePeriod($start, $period, $interval);
        if ($full === null || !self::isSiteTime($next) || strcmp($next, $full) >= 0) {
            return null;
        }
        $seconds = self::secondsBetween($start, $next);
        $days = intdiv(max(0, $seconds), 86400);
        if ($days < 1) {
            return ['kind' => abs($seconds) < 60 ? 'same_time' : 'under_day', 'next_payment_date' => (string)self::advancePeriod($start, 'day', 1),
                'cycle' => ['billing_period' => 'day', 'billing_interval' => 1]];
        }

        return ['kind' => 'short', 'next_payment_date' => $next, 'cycle' => $days <= self::MAX_INTERVAL
            ? ['billing_period' => 'day', 'billing_interval' => $days]
            : ['billing_period' => 'week', 'billing_interval' => min(self::MAX_INTERVAL, intdiv($days, 7))]];
    }

    /**
     * 首期還沒滿一期的說明（匯入報告與放行畫面同一句）：改了時間的寫舊站、新站兩個時間、晚多久與原因；沒改的寫照舊站的日期。
     * 後面接實際哪時候扣款：下次扣款日不一定就是扣款那一天，要看訂閱設定（chargePlan()）；讀不到設定就寫看哪兩項，不寫日期。
     *
     * @param array{start: string, from: string, next_payment_date: string} $first nextPaymentPlan() 的 first
     * @param array{lead: int, delay: int, anchored: bool}|null $timing YSCwciImportGate::renewalTiming()
     * @param string $now 現在的站台時間
     */
    public static function firstPeriodNote(array $first, ?array $timing = null, string $now = ''): string
    {
        [$start, $from, $next] = [$first['start'], $first['from'], $first['next_payment_date']];
        $said = $from === $next
            ? sprintf('下次扣款時間 %s 離開始日 %s 還沒滿一期（舊站把日期改早）：新站照舊站的日期，沒有改，只扣一次。', $next, $start)
            : sprintf('舊站的下次扣款時間是 %s，新站的是 %s（%s）：舊站的時間%s，首期已經付清，新站的下次扣款時間最早只能排在開始日滿 1 天。金額不變，只扣一次。', $from, $next,
                self::laterBy($from, $next), self::secondsBetween($start, $from) <= -60 ? sprintf('比開始日 %s 早', $start) : sprintf('離開始日 %s 不到 1 天', $start));
        if ($timing === null || !self::isSiteTime($next) || !self::isSiteTime($now)) {
            return $said . '實際哪一天扣款，照新站訂閱設定的「續約訂單產生時機」與「自動扣款延遲」。';
        }
        $plan = self::chargePlan($next, $timing, $now);
        $delay = $timing['delay'];
        $said .= '照新站現在的訂閱設定，' . match (true) {
            // 核心的續約排程每小時跑一次，幾分跑看網站，所以寫「一小時內」。
            $timing['anchored'] && $plan['begun'] => '放行後一小時內扣款。',
            $timing['anchored'] => sprintf('%s 之後一小時內扣款；在那之後才放行，就在放行後一小時內扣款。', $plan['charge']),
            $plan['begun'] => '放行後一小時內建續約訂單' . ($delay === 0 ? '並扣款。' : sprintf('，再過 %d 天扣款。', $delay)),
            $delay === 0 => sprintf('%s 之後一小時內建續約訂單並扣款；在那之後才放行，就在放行後一小時內建單並扣款。', $plan['build']),
            default => sprintf('%s 之後一小時內建續約訂單、%s 之後一小時內扣款；在 %s 之後才放行，就在放行後一小時內建單、再過 %d 天扣款。',
                $plan['build'], $plan['charge'], $plan['build'], $delay),
        };
        // 核心同一天最多自動扣一期：今天剛付過首期的，最早隔天，原定扣款日更晚就照原定。
        $today = substr($now, 0, 10);
        if (substr($start, 0, 10) === $today) {
            $said .= sprintf('付首期的當天不會再扣款，最早 %s。', max(substr($next, 0, 10), substr((string)self::advancePeriod($today . ' 00:00:00', 'day', 1), 0, 10)));
        }

        return $said;
    }

    /**
     * 照訂閱設定，下次扣款日是 $due 的那一期什麼時候建續約訂單（build：到期日前幾天）、什麼時候扣款（charge：建單後幾天），算法同核心。
     * begun：那個時間（兩個設定都沒存過的站看扣款時間，其他看建單時間）到 $now 已經過了，放行後下一次每小時排程就會做。
     *
     * @param array{lead: int, delay: int, anchored: bool} $timing
     * @return array{build: string, charge: string, begun: bool}
     */
    public static function chargePlan(string $due, array $timing, string $now): array
    {
        $at = new \DateTimeImmutable($due, new \DateTimeZone('UTC'));
        $build = $at->modify(sprintf('-%d days', $timing['lead']))->format('Y-m-d H:i:s');
        $charge = $at->modify(sprintf('%+d days', $timing['delay'] - $timing['lead']))->format('Y-m-d H:i:s');

        return ['build' => $build, 'charge' => $charge, 'begun' => strcmp($timing['anchored'] ? $charge : $build, $now) <= 0];
    }

    /** $to 比 $from 晚多久：「晚 1 天」「晚 4 小時 5 分」；不到 1 分鐘寫「晚不到 1 分鐘」。 */
    public static function laterBy(string $from, string $to): string
    {
        $minutes = intdiv(max(0, self::secondsBetween($from, $to)), 60);
        $parts = [];
        foreach ([[1440, '天'], [60, '小時'], [1, '分']] as [$size, $unit]) {
            if ($minutes >= $size) {
                $parts[] = intdiv($minutes, $size) . ' ' . $unit;
                $minutes %= $size;
            }
        }

        return $parts === [] ? '晚不到 1 分鐘' : '晚 ' . implode(' ', $parts);
    }

    /** 兩個站台時間相差幾秒（$to 比較早是負數）；讀不懂當 0。 */
    private static function secondsBetween(string $from, string $to): int
    {
        if (!self::isSiteTime($from) || !self::isSiteTime($to)) {
            return 0;
        }
        $utc = new \DateTimeZone('UTC');

        return (new \DateTimeImmutable($to, $utc))->getTimestamp() - (new \DateTimeImmutable($from, $utc))->getTimestamp();
    }

    /**
     * 往後推一期，算法照核心 YSSubscriptionSettlementSchedule::advance_one_period()：日、週在 UTC 牆鐘上加；
     * 月、年先到目標月的 1 日，原日期是月底就用目標月的月底，否則取同一天（超過月底就用月底）。
     * 週期只認 day／week／month／year（含 daily 等寫法），間隔要 1 以上；其他回 null（不猜）。
     */
    public static function advancePeriod(string $date, string $period, int $interval): ?string
    {
        $unit = match (strtolower(trim($period))) {
            'day', 'daily' => 'day',
            'week', 'weekly' => 'week',
            'month', 'monthly' => 'month',
            'year', 'yearly' => 'year',
            default => null,
        };
        if ($unit === null || $interval < 1 || !self::isSiteTime($date)) {
            return null;
        }
        $at = new \DateTime($date, new \DateTimeZone('UTC'));
        if ($unit === 'day' || $unit === 'week') {
            $at->modify("+{$interval} {$unit}");

            return $at->format('Y-m-d H:i:s');
        }
        $day = (int)$at->format('j');
        $monthEnd = $day === (int)$at->format('t');
        $target = clone $at;
        if ($unit === 'month') {
            $target->setDate((int)$at->format('Y'), (int)$at->format('n'), 1);
            $target->modify("+{$interval} months");
        } else {
            $target->setDate((int)$at->format('Y') + $interval, (int)$at->format('n'), 1);
        }
        $last = (int)$target->format('t');
        $target->setDate((int)$target->format('Y'), (int)$target->format('n'), $monthEnd ? $last : min($day, $last));

        return $target->format('Y-m-d H:i:s');
    }

    /** 合法的站台時間文字 Y-m-d H:i:s（不收 2026-02-30 之類會被進位的日期）。 */
    private static function isSiteTime(string $value): bool
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));

        return $at instanceof \DateTimeImmutable && $at->format('Y-m-d H:i:s') === $value;
    }

    /**
     * 費用行：套件有每行的金額與稅（fees），每一行兩個都是 0（空字串同 Woo 當 0）才略過，回略過的行數；
     * 任何一行不是 0、是負數、讀不懂，或明細行數和 fees_count 不同，或套件沒有明細（較早版本只匯出 fees_count），一律擋。
     *
     * @return array{blocked: bool, zero: int}
     */
    private static function feeLines(array $record): array
    {
        $count = (int)($record['fees_count'] ?? 0);
        $lines = $record['fees'] ?? null;
        if ($lines === null || $lines === []) {
            return ['blocked' => $count > 0, 'zero' => 0];
        }
        if (!is_array($lines) || !array_is_list($lines) || count($lines) !== $count) {
            return ['blocked' => true, 'zero' => 0];
        }
        $zero = static fn (mixed $value): bool => $value === '' || self::cents($value) === 0;
        foreach ($lines as $line) {
            if (!is_array($line) || !array_key_exists('total', $line) || !array_key_exists('tax_total', $line)
                || !$zero($line['total']) || !$zero($line['tax_total'])) {
                return ['blocked' => true, 'zero' => 0];
            }
        }

        return ['blocked' => false, 'zero' => count($lines)];
    }

    /** @return array<string, mixed> */
    private static function decideState(string $sourceStatus, string $importTime): array
    {
        if ($sourceStatus === 'active' || $sourceStatus === 'on-hold') {
            return ['status' => 'suspended', 'hold_reason' => 'paused', 'hold_since' => $importTime, 'suspended_at' => $importTime];
        }
        if ($sourceStatus === 'pending') {
            return ['blocked' => 'status_pending'];
        }

        return ['blocked' => 'status_not_importable'];
    }

    private static function normalizeStatus(string $status): string
    {
        $status = strtolower(trim($status));

        return str_starts_with($status, 'wc-') ? substr($status, 3) : $status;
    }

    /** 金額字串 → 分；格式不對回 null。 */
    private static function cents(mixed $value): ?int
    {
        if (is_int($value)) {
            $value = (string)$value;
        } elseif (is_float($value)) {
            $value = number_format($value, 2, '.', '');
        }
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2})0*)?\z/', $value, $m) !== 1) {
            return null;
        }

        return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
    }

    private static function money(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
