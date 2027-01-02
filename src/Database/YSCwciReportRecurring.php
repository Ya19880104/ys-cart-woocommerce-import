<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Subscriptions\YSCwciSourceChanges;

/**
 * 訂閱、信用卡報告列的一句話：結果碼（冒號接好幾段）一段一段換成中文，再接匯入器寫的說明、下一步與幾個看得懂的欄位。
 * 沒有列在這裡的細節欄位不寫（都是給程式看的），資料表的 context_json 照舊留著。
 */
final class YSCwciReportRecurring
{
    /** 結果碼的第一段。 */
    private const HEADS = [
        'created' => '已匯入：新站建立了這筆訂閱，先留在匯入閘門，放行前不扣款',
        'adopted' => '已匯入：新站已經有同一張首期訂單、同一個商品的訂閱，這次接到那一筆，先留在匯入閘門，放行前不扣款',
        'would_create' => '只檢查：這筆可以匯入，正式匯入時會建立，先留在匯入閘門不扣款',
        'would_adopt' => '只檢查：這筆可以匯入，新站已經有同一張首期訂單、同一個商品的訂閱，正式匯入時會接到那一筆，先留在匯入閘門不扣款',
        'existing' => '之前已經匯入過，這次沒有重複建立',
    ];

    /** existing 後面那一段：這次看到的情況（怎麼做在匯入器寫的下一步）。 */
    private const STATES = [
        'released_kept' => '已經放行，這次沒有改這筆',
        'in_trash' => '在新站的訂閱垃圾桶裡，這次沒有動',
        'core_missing' => '新站找不到這筆訂閱',
        'core_unreadable' => '讀不到新站這筆訂閱的狀態',
        'map_not_updated' => '這次的結果沒有寫進匯入對照表',
        'source_ended_trashed' => '舊站這筆已經結束，新站這筆不會扣款',
        'would_trash' => '舊站這筆已經結束，正式匯入時會取消新站這筆',
        'would_record_discarded' => '舊站這筆已經結束，新站這筆已在訂閱垃圾桶',
        'package_older' => '這份套件比較舊，這次沒有動這筆',
        'source_live_again' => '舊站這筆又恢復了，新站那筆已經取消',
        'source_not_in_package' => '這份套件裡沒有這筆',
        'source_pending_cancel' => '舊站這筆已申請取消',
        'source_status_changed' => '舊站這筆的狀態變了',
        'source_next_payment_missing' => '舊站這筆沒有下次扣款日',
        'source_next_payment_overdue' => '舊站這筆的下次扣款日落後超過一期',
        'source_next_payment_unknown' => '算不出舊站這筆落後幾期',
        'source_next_payment_not_synced' => '新站的下次扣款日還沒跟上舊站',
        'source_ended_not_trashed' => '舊站這筆已經結束，新站這筆沒能移到訂閱垃圾桶',
        'source_not_importable' => '舊站這筆現在不能匯入',
        'source_changed' => '舊站這筆的內容和新站不同',
        'rebuild_refused' => '重建沒有做',
        'rebuild_failed' => '重建沒有改成',
    ];

    /** 發票欄位不合核心格式的規則（匯入器記成「欄位:規則」）。 */
    private const INVOICE_RULES = [
        'shape' => '格式不對', 'missing' => '缺這一欄', 'unknown' => '多了認不得的欄位', 'type' => '不是文字', 'control' => '有不能用的字', 'length' => '太長',
        'choice' => '不是可以選的值', 'tax_id' => '統一編號不對', 'required' => '沒有填', 'mobile' => '手機條碼的格式不對', 'cdc' => '自然人憑證號碼的格式不對',
        'donate' => '捐贈碼的格式不對', 'check_failed' => '檢查時出錯', 'other' => '不合新站的格式',
    ];

    private const INVOICE_FIELDS = ['type', 'buyer_type', 'carrier_type', 'carrier_id', 'tax_id', 'buyer_name', 'donate_code'];

    /**
     * 訂閱這一列的一句話；開頭認不得的回 null（照一般的代碼寫）。
     *
     * @param array<mixed> $context
     */
    public static function subscription(string $sourceId, string $message, array $context): ?string
    {
        $parts = YSCwciReportCodes::parts($message);
        $head = (string)array_shift($parts);

        return match (true) {
            $head === 'blocked' => self::blocked($sourceId, (string)array_shift($parts), $parts, $context),
            $head === 'hold_rejected' => self::rejected((string)array_shift($parts), $context),
            $head === 'not_in_package_check_skipped' => self::join(['沒有核對「匯入閘門裡有、套件裡沒有」的訂閱', self::said($context, 'next_step')]),
            isset(self::HEADS[$head]) => self::imported($head, $parts, $context),
            default => null,
        };
    }

    /**
     * 不能匯入的：每個原因都寫，下一步去掉重複的；匯入器已經寫好下一步的用它的。
     *
     * @param list<string> $flags 原因後面的其他段（綁定、續約運費）
     * @param array<mixed> $context
     */
    private static function blocked(string $sourceId, string $codes, array $flags, array $context): string
    {
        $codes = array_values(array_filter(explode(',', $codes), static fn (string $code): bool => $code !== ''));
        $which = $sourceId !== '' ? '（舊站訂閱編號 ' . $sourceId . '）' : '';
        $said = self::said($context, 'next_step');
        if ($codes === ['not_in_package_check_failed']) {
            return self::join(['沒能核對「匯入閘門裡有、套件裡沒有」的訂閱', $said]);
        }
        if ($codes === ['map_write_failed']) {
            return self::join(['沒有匯入完' . $which . '：新站已經建好這筆、留在匯入閘門不扣款，但匯入對照表沒有寫進去', ...self::flags($flags, $context), $said, self::facts($context)]);
        }
        $why = [];
        $steps = [];
        foreach ($codes as $code) {
            [$text, $step] = YSCwciReportCodes::BLOCKED[$code] ?? [YSCwciReportCodes::reason($code), ''];
            $status = self::text($context, 'source_status');
            $why[] = $text . match (true) {
                $code === 'duplicate_initial_item' && self::text($context, 'duplicate_of') !== '' => '（舊站訂閱編號 ' . self::text($context, 'duplicate_of') . '）',
                $code === 'status_not_importable' && $status !== '' => '（現在是' . YSCwciReportCodes::status($status) . '）',
                default => '',
            };
            $steps[] = $step;
        }
        $steps = $said !== '' ? [$said] : array_values(array_unique(array_filter($steps)));
        // 寫入沒成功、途中出錯的不是這筆不能匯入，再匯一次可能就好：不說「新站不會建立」。
        $lead = match ($codes) { ['lookup_failed'] => '沒有匯入完', ['core_write_failed'] => '沒有匯入', default => '不能匯入' };

        return self::join([$lead . $which . '：' . ($why === [] ? YSCwciReportCodes::reason('unknown') : implode('；', $why)),
            $lead === '不能匯入' ? '新站不會建立這筆，也不會扣款' : '', $steps === [] ? '' : '下一步：' . implode('；', $steps)]);
    }

    /** @param array<mixed> $context */
    private static function rejected(string $code, array $context): string
    {
        $trash = self::text($context, 'trash_code');
        // 代碼說移好了、結果卻不是：不能照代碼寫成「已移到」。
        $trash = $trash === 'subscription_trashed' ? 'trash_unknown_result' : $trash;

        return self::join([
            '沒能放進匯入閘門：' . YSCwciReportCodes::reason($code),
            self::core($context, 'import_gate_message', $code),
            match (self::text($context, 'trash')) {
                'trashed' => '這次剛建立的這筆已移到訂閱垃圾桶',
                'not_trashed' => '沒能移到訂閱垃圾桶' . ($trash === '' ? '' : '：' . YSCwciReportCodes::reason($trash)),
                default => '',
            },
            self::said($context, 'next_step'),
            self::facts($context),
        ]);
    }

    /**
     * @param list<string> $parts
     * @param array<mixed> $context
     */
    private static function imported(string $head, array $parts, array $context): string
    {
        $states = [];
        $flags = [];
        foreach ($parts as $part) {
            if (isset(self::STATES[$part])) {
                $states[] = self::STATES[$part];
            } elseif ($part !== 'would_block') {
                $flags[] = $part;
            }
        }
        $lead = self::HEADS[$head];
        if ($states !== []) {
            // 匯入器的下一步已經用同一句開頭的（例如「重建沒有做：…」）不說兩次。
            $next = self::said($context, 'next_step');
            $states = array_filter($states, static fn (string $state): bool => !str_starts_with($next, $state));
            $lead = (in_array('would_block', $parts, true) ? '只檢查，正式匯入時會擋住放行' : '之前已經匯入過') . ($states === [] ? '' : '：' . implode('；', $states));
        }
        $notes = array_map(static fn (mixed $note): string => is_string($note) ? YSCwciReportCodes::step($note) : '', is_array($context['notes'] ?? null) ? $context['notes'] : []);

        return self::join([$lead, ...self::flags($flags, $context), ...array_values($notes), self::said($context, 'sync_note'), self::said($context, 'first_period_note'),
            self::said($context, 'renewal_shipping_note'), self::said($context, 'next_step'), self::facts($context)]);
    }

    /**
     * 結果碼後面的標記，一個一句；匯入器另外寫了說明的（notes、sync_note 等）不再說一次。
     *
     * @param list<string> $parts
     * @param array<mixed> $context
     * @return list<string>
     */
    private static function flags(array $parts, array $context): array
    {
        $out = [];
        $noted = is_array($context['notes'] ?? null) && $context['notes'] !== [];
        $step = self::said($context, 'next_step');
        $first = self::said($context, 'first_period_note');
        foreach ($parts as $part) {
            [$code, $inside] = preg_match('/^([a-z0-9_]+)\((.*)\)\z/su', $part, $m) === 1 ? [$m[1], $m[2]] : [$part, ''];
            $out[] = match ($code) {
                'source_on_hold' => '舊站這筆現在是保留中，放行前請到舊站核對最近一期付款了沒有',
                'initial_order_unpaid_renewal_paid' => $noted ? '' : '首期訂單沒有付款紀錄，但有已付款的續約單，照常匯入',
                'zero_fee_skipped' => $noted ? '' : '略過 0 元的費用，不影響扣款金額',
                'next_payment_rolled' => $noted ? '' : '下次扣款日落後超過一期，已改成下一個週期日，落後的期數不補收',
                'first_period_moved' => $noted || $first !== '' ? '' : '下次扣款日離開始日不到 1 天，已改成開始日＋1 天',
                'first_period_not_recorded' => $step !== '' || $first !== '' ? '' : '首期訂單還沒有記下首期的長度，放行時會再寫一次，寫不進去就不會放行',
                'next_payment_synced' => self::said($context, 'sync_note') !== '' ? '' : '下次扣款日已照舊站改好',
                'would_sync_next_payment' => self::said($context, 'sync_note') !== '' ? '' : '正式匯入時下次扣款日會照舊站改',
                'rebuilt' => '已照這份套件重建' . self::rebuilt($context),
                'would_rebuild' => '正式匯入時會照這份套件重建' . self::rebuilt($context),
                'woo_shipping_recorded' => '補記了舊站的續約運費 ' . self::text($context, 'renewal_shipping_total'),
                'woo_shipping_changed', 'would_change_woo_shipping' => self::said($context, 'renewal_shipping_note') !== '' ? ''
                    : (preg_match('/^from (\S+), to (\S+)\z/', $inside, $m) === 1 ? '舊站的續約運費從 ' . $m[1] . ' 改成 ' . $m[2] : '舊站的續約運費改過'),
                'fulfillment_bound' => self::bound($inside),
                'fulfillment_bound_in_core' => '收件資料之前已在新站補好，這次沒有改',
                'fulfillment_not_bound' => self::notBound($inside, $context, $step),
                'fulfillment_mismatch_shipping' => $step !== '' ? '' : '新站判定商品不用出貨，舊站卻有運費，放行時會擋下',
                'pickup_store_ignored' => '物流方式是宅配，訂閱上留著的超商門市沒有帶過來',
                'renewal_shipping_fixed' => '續約運費固定成' . ($inside === '?' ? '舊站的金額' : ' ' . $inside),
                'renewal_shipping_not_fixed' => self::join(['續約運費沒有固定：' . YSCwciReportCodes::reason($inside),
                    self::core($context, 'renewal_shipping_fixed_message', $inside)]),
                default => YSCwciReportCodes::unknown($part),
            };
        }

        return $out;
    }

    /** 收件資料綁好了：新站算的續約運費和舊站的比（? 是讀不到）。 */
    private static function bound(string $inside): string
    {
        [$shop, $woo] = preg_match('/^shipping (\S+), woo (\S+)\z/', $inside, $m) === 1 ? [$m[1], $m[2]] : ['?', '?'];

        return '收件資料已綁定' . match (true) {
            $shop === '?' && $woo === '?' => '',
            $shop === '?' => '，舊站的續約運費是 ' . $woo,
            $woo === '?' => '，新站算的續約運費是 ' . $shop,
            $shop === $woo => '，續約運費 ' . $woo . ' 和舊站一樣',
            default => '，續約運費新站算 ' . $shop . '、舊站是 ' . $woo,
        };
    }

    /** @param array<mixed> $context */
    private static function notBound(string $code, array $context, string $step): string
    {
        if ($code === 'recipient_city_missing' && $step !== '') {
            return '';
        }
        $reason = YSCwciReportCodes::reason($code);
        // 新站已經有收件資料的，再匯一次也不會改。
        $bound = str_starts_with($code, 'import_fulfillment_bound') || $code === 'import_bind_not_legacy';
        $again = $bound || str_contains($reason, '匯一次') || str_contains($reason, YSCwciReportCodes::ASK) ? '' : '；處理好之後用「忽略已匯入」再匯一次就會綁定';

        return self::join(['收件資料沒有綁定：' . $reason . $again, self::core($context, 'fulfillment_bind_message', $code)]);
    }

    /** @param array<mixed> $context */
    private static function rebuilt(array $context): string
    {
        $fields = self::changed(is_array($context['rebuilt_fields'] ?? null) ? $context['rebuilt_fields'] : []);

        return $fields === '' ? '' : '，改了' . $fields;
    }

    /** @param array<mixed> $fields */
    private static function changed(array $fields): string
    {
        return YSCwciSourceChanges::labels(array_values(array_filter($fields, 'is_string')));
    }

    /**
     * 一列最後的幾個欄位：新站編號、日期、金額、付款卡末四碼，和要店家知道的差異。
     *
     * @param array<mixed> $context
     */
    private static function facts(array $context): string
    {
        $out = [];
        $add = static function (string $label, string $value) use (&$out): void {
            if ($value !== '') {
                $out[] = $label . '：' . $value;
            }
        };
        $number = static fn (string $key): string => is_numeric($context[$key] ?? null) && (int)$context[$key] > 0 ? (string)(int)$context[$key] : '';
        $add('新站訂閱編號', $number('ys_id'));
        $add('下次扣款日', self::text($context, 'next_payment_date'));
        $add('每期金額（不含運費）', self::text($context, 'amount'));
        $shipping = self::text($context, 'renewal_shipping_total');
        // 收件資料綁好、續約運費固定好的，前面已經寫了運費。
        if (isset($context['amount']) && $shipping !== '0.00' && self::text($context, 'fulfillment_bind') !== 'bound' && self::text($context, 'renewal_shipping_fixed') !== 'fixed') {
            $add('每期運費', $shipping);
        }
        $add('付款卡末四碼', self::lastFour($context, 'card_last4'));
        $add('續約方式', self::text($context, 'renewal_payment_mode') === 'manual' ? '顧客自己付款，不自動扣款' : '');
        $add('舊站還沒付款的續約單', $number('unpaid_renewal_count') === '' ? '' : $number('unpaid_renewal_count') . ' 張');
        if (!in_array(self::text($context, 'shipping_method'), ['', 'mapped'], true)) {
            $add('舊站的運送方式', self::text($context, 'woo_shipping_method'));
        }
        $options = self::text($context, 'line_options');
        $add('品項的選項', in_array($options, ['', 'missing'], true) ? '' : YSCwciReportCodes::reason($options));
        $add('發票', self::invoice(self::text($context, 'invoice'), self::text($context, 'invoice_reason')));
        $add('發票裡沒有帶過來的欄位', self::cleared(self::text($context, 'invoice_cleared')));
        $add('收件人姓名', self::text($context, 'name_order') === '' ? '' : '之前匯入時名在前、姓在後，請到新站的訂閱頁改');
        $add('收件地址', self::text($context, 'address_layout') === '' ? '' : '之前匯入時鄉鎮市區放在縣市欄，請到新站的訂閱頁改');
        $layout = self::text($context, 'pickup_store_layout');
        $add('超商門市讀自', $layout === '' ? '' : YSCwciReportCodes::layout($layout));
        $add('收件地址取自', match (self::text($context, 'recipient_address_from')) { 'shipping' => '舊站的收件地址', 'billing' => '舊站的帳單地址', default => '' });
        $add('照套件重建', match (self::text($context, 'rebuild')) { 'not_done' => '這次沒有做', 'no_change' => '內容一樣，不用改', default => '' });

        return implode('；', $out);
    }

    /** 訂閱自己的發票資料有沒有帶過來；帶好了、沒有改的不寫。 */
    private static function invoice(string $code, string $reason): string
    {
        $fields = array_filter(explode(',', $reason), static fn (string $field): bool => $field !== '');
        $first = '續約照首期訂單的發票開立';

        return match ($code) {
            '' => '',
            'imported', 'would_send' => $reason === '' ? '' : '改成一般個人發票（' . YSCwciReportCodes::reasons($reason) . '）',
            'same_as_first_order' => $first . '，內容和舊站這筆一樣',
            'bound_without_invoice' => '之前綁定收件資料時沒有帶發票，' . $first,
            'core_invoice_missing' => $first . match (true) {
                $fields === [] => '（新站的 YS CART 版本還不能存訂閱自己的發票）',
                array_diff($fields, self::INVOICE_FIELDS) === [] => '，和舊站這筆不同的欄位：' . YSCwciReportCodes::fields($reason),
                default => '（' . YSCwciReportCodes::reasons($reason) . '）',
            },
            'invoice_invalid' => '沒有帶過來（' . self::invoiceRule($reason) . '），' . $first,
            default => '沒有帶過來（' . YSCwciReportCodes::reason($code) . '），' . $first,
        };
    }

    /** 「欄位:規則」，欄位可能空著或是 other。 */
    private static function invoiceRule(string $reason): string
    {
        [$field, $rule] = array_pad(explode(':', $reason, 2), 2, '');
        // 這幾條規則的說法本身就寫了是哪一種號碼，前面不再寫欄位名。
        $named = !in_array($field, self::INVOICE_FIELDS, true) || in_array($rule, ['tax_id', 'mobile', 'cdc', 'donate'], true);

        return ($named ? '' : YSCwciReportCodes::field($field) . '：') . (self::INVOICE_RULES[$rule !== '' ? $rule : 'other'] ?? YSCwciReportCodes::unknown($rule));
    }

    /** 「欄位:原因,欄位:原因」。 */
    private static function cleared(string $cleared): string
    {
        $out = [];
        foreach (array_filter(explode(',', $cleared), static fn (string $one): bool => $one !== '') as $one) {
            [$field, $why] = array_pad(explode(':', $one, 2), 2, '');
            $out[] = YSCwciReportCodes::field($field) . ($why === '' ? '' : '（' . YSCwciReportCodes::reason($why) . '）');
        }

        return implode('、', $out);
    }

    /**
     * 信用卡這一列的一句話；開頭認不得的回 null。
     *
     * @param array<mixed> $context
     */
    public static function card(string $message, array $context): ?string
    {
        $parts = YSCwciReportCodes::parts($message);
        $head = $parts[0];
        $note = $parts[1] ?? '';
        $last4 = self::lastFour($context, 'last4');
        $which = $last4 === '' ? '' : '（末四碼 ' . $last4 . '）';
        $card = is_numeric($context['card_id'] ?? null) && (int)$context['card_id'] > 0 ? '新站卡片編號：' . (int)$context['card_id'] : '';
        if ($head === 'blocked') {
            [$why, $next] = YSCwciReportCodes::CARD[$note] ?? [YSCwciReportCodes::reason($note), ''];
            $lead = in_array($note, ['map_write_failed', 'card_meta_write_failed'], true) ? '這張卡沒有匯入完' : '這張卡沒有匯入';

            return self::join([$lead . $which . '：' . $why, $next === '' ? '' : '下一步：' . $next, $card]);
        }
        $lead = match ($head) {
            'created' => '信用卡已匯入' . $which,
            'reused' => '新站已經有同一張卡，直接沿用' . $which,
            'existing' => '這張卡之前已經匯入過' . $which,
            'would_create' => '只檢查：這張卡可以匯入' . $which,
            'would_reuse' => '只檢查：新站已經有同一張卡，正式匯入時會直接沿用' . $which,
            'blocked_by_reason' => '沒有匯入、或沒有做完的卡，照原因算：' . self::tally($note),
            'notes' => '匯入時另外記下的：' . self::tally($note),
            'package_map_write_failed' => '每張卡都匯入了，只有「這份信用卡檔匯過」的紀錄沒有寫進去。下一步：用同一份檔再匯一次會補記，不會重複存卡',
            default => null,
        };

        return $lead === null ? null : self::join([$lead, in_array($head, ['blocked_by_reason', 'notes'], true) || $note === '' ? '' : YSCwciReportCodes::reason($note), $card]);
    }

    /** 「碼=數,碼=數」。 */
    private static function tally(string $counts): string
    {
        $out = [];
        foreach (explode(',', $counts) as $one) {
            [$code, $count] = array_pad(explode('=', $one, 2), 2, '');
            if ($code !== '') {
                $out[] = (YSCwciReportCodes::CARD[$code][0] ?? YSCwciReportCodes::reason($code)) . '（' . (int)$count . ' 張）';
            }
        }

        return implode('；', $out);
    }

    /** @param array<mixed> $context */
    private static function text(array $context, string $key): string
    {
        return is_scalar($context[$key] ?? null) && !is_bool($context[$key]) ? trim((string)$context[$key]) : '';
    }

    /** @param array<mixed> $context */
    private static function lastFour(array $context, string $key): string
    {
        $value = self::text($context, $key);

        return preg_match('/^[0-9]{4}\z/', $value) === 1 ? $value : '';
    }

    /**
     * 匯入器寫好的一句（下一步、說明），裡面的英文狀態與代碼換成中文。
     *
     * @param array<mixed> $context
     */
    private static function said(array $context, string $key): string
    {
        return YSCwciReportCodes::step(self::text($context, $key));
    }

    /**
     * 核心給的說明。
     *
     * @param array<mixed> $context
     */
    private static function core(array $context, string $key, string $code): string
    {
        $said = YSCwciReportCodes::core(self::text($context, $key), $code);

        return $said === '' ? '' : 'YS CART 的說明：' . $said;
    }

    /**
     * 幾句接成一段：空的、重複的不寫，每句之間一個句號。
     *
     * @param list<string> $sentences
     */
    private static function join(array $sentences): string
    {
        $sentences = array_map(static fn (string $one): string => (string)preg_replace('/[。\s]+\z/u', '', $one), $sentences);

        return implode('。', array_values(array_unique(array_filter($sentences, static fn (string $one): bool => $one !== ''))));
    }
}
