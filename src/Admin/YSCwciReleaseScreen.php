<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Admin;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Subscriptions\YSCwciFirstPeriod;
use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate;
use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionMapper;

/**
 * YS CART 訂閱詳情頁的「放行」：首期還沒滿一期就要扣款的匯入訂閱（YSCwciFirstPeriod）。
 *
 * - 按「放行」：核心在畫這一頁的時候才處理送出的表單，admin_init 一定先跑；這裡用同一個送出（同一組 nonce、同一個權限）先把首期單
 *   記好，核心再照常放行，店家按一次就好。寫不進去時不用另外報：核心放行前會問外掛（YSCwciImportGate::releaseBlockers()），
 *   沒記好就不放行，原因寫在核心原本的紅字裡。
 * - 還在閘門時在「放行」上方寫舊站、新站的扣款時間（離開始日不到 1 天的會晚幾小時）。核心這一頁沒有給外掛放字的地方，
 *   所以在頁尾用核心的文字元件印好，再移到「放行」的表單前面；沒有 JavaScript 時留在頁尾，一樣看得到。
 */
final class YSCwciReleaseScreen
{
    private const PAGE = 'ys-ec-subscriptions';
    private const ACTION = 'import_release';
    private const NONCE = 'ys_ec_subscription_action';
    private const CAPABILITY = 'manage_options';
    private const TEXT = '\\YangSheep\\Ecommerce\\Admin\\Partials\\YSAdminTextPartial';
    private const NOTE_ID = 'ys-cwci-release-note';

    public static function register(): void
    {
        add_action('admin_init', [self::class, 'beforeRelease']);
        add_action('admin_footer', [self::class, 'note']);
    }

    /** 送出的是這一頁的「放行」才做事；其他一律不動。 */
    public static function beforeRelease(): void
    {
        // nonce 在下面驗；這裡只看是不是這個送出。
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || self::text($_GET, 'page') !== self::PAGE || self::text($_POST, 'ys_ec_sub_action') !== self::ACTION) {
            return;
        }
        $id = self::id($_POST, 'subscription_id');
        if ($id < 1 || !current_user_can(self::CAPABILITY) || wp_verify_nonce(self::text($_POST, '_wpnonce'), self::NONCE) === false) {
            return;
        }
        YSCwciImportGate::prepareFirstPeriod($id, self::text($_POST, 'expected_next_payment_date'));
    }

    /** 訂閱詳情頁：這一筆還在閘門、首期還沒滿一期就要扣款時，寫舊站與新站的扣款時間。 */
    public static function note(): void
    {
        $id = self::id($_GET, 'id');
        if (self::text($_GET, 'page') !== self::PAGE || $id < 1 || !current_user_can(self::CAPABILITY)) {
            return;
        }
        $shown = YSCwciImportGate::firstPeriodShown($id);
        if ($shown === null) {
            return;
        }
        $text = $shown['pending'] ? YSCwciFirstPeriod::moveStep($shown['start'], $shown['from'], $shown['next_payment_date'])
            : YSCwciSubscriptionMapper::firstPeriodNote($shown, YSCwciImportGate::renewalTiming(), current_time('mysql'));
        echo '<div id="' . esc_attr(self::NOTE_ID) . '">';
        $class = self::TEXT;
        if (method_exists($class, 'render')) {
            $class::render(['tag' => 'p', 'tone' => 'muted', 'text' => $text]);
        } else {
            echo '<p>' . esc_html($text) . '</p>';
        }
        echo '</div>';
        wp_print_inline_script_tag(sprintf(
            '(function(){var note=document.getElementById(%s),action=document.querySelector(%s),form=action&&action.closest("form");if(note&&form){form.parentNode.insertBefore(note,form);}})();',
            wp_json_encode(self::NOTE_ID),
            wp_json_encode('input[name="ys_ec_sub_action"][value="' . self::ACTION . '"]')
        ));
    }

    /** @param array<string, mixed> $from */
    private static function text(array $from, string $key): string
    {
        $value = $from[$key] ?? '';

        return is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
    }

    /** @param array<string, mixed> $from */
    private static function id(array $from, string $key): int
    {
        $value = self::text($from, $key);

        return preg_match('/^[1-9][0-9]{0,9}\z/', $value) === 1 ? (int)$value : 0;
    }
}
