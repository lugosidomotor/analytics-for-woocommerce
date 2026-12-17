<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Orders {
    public static function hooks(): void {
        add_action('woocommerce_privacy_before_remove_order_personal_data',[self::class,'erase']);
        add_action('woocommerce_before_delete_order',[self::class,'deleted']);
        add_action('woocommerce_checkout_order_created', [self::class,'capture']);
        add_action('woocommerce_store_api_checkout_order_processed', [self::class,'capture']);
        add_action('woocommerce_order_status_changed', [self::class,'changed'], 20, 1);
        add_action('woocommerce_payment_complete', [self::class,'changed'], 20, 1);
        add_action('woocommerce_order_refunded', [self::class,'refund'], 20, 2);
    }

    public static function deleted(int $id): void {
        global $wpdb;
        $wpdb->delete(Queue::table(), ['order_id'=>$id]);
    }

    public static function erase($order): void {
        $order->delete_meta_data('_afw_context');
        $order->save_meta_data();
        self::deleted($order->get_id());
    }

    private static function clean_cookie(string $name, string $pattern): string {
        $raw = cookie($name);
        return strlen($raw) <= 180 && preg_match($pattern, $raw) ? $raw : '';
    }

    public static function capture($order): void {
        if (!active() || !$order instanceof \WC_Order) {
            return;
        }
        $grants = consent();
        if (!$grants['analytics'] && !$grants['marketing']) {
            $order->delete_meta_data('_afw_context');
            $order->save_meta_data();
            return;
        }
        $ctx = ['consent'=>$grants,'mode'=>settings()['mode'], 'time'=>time()];
        if ($grants['analytics']) {
            preg_match('/^GA\d+\.\d+\.(\d+\.\d+)$/D', cookie('_ga'), $m);
            $ctx['cid'] = $m[1] ?? (wp_rand(100000, 2147483647).'.'.time());
            $session = cookie('_ga_' . substr(settings()['ga'], 2));
            if (preg_match('/^GS[12]\.\d+\.s?(\d{1,12})(?:\$|\.)/', $session, $m)) {
                $ctx['sid'] = (int) $m[1];
            }
        }
        if ($grants['marketing']) {
            foreach (['_fbp','_fbc'] as $name) {
                $ctx[substr($name,1)] = self::clean_cookie($name, '/^fb\.\d+\.\d+\.[\w.-]+$/D');
            }
        }
        foreach (['utm_source','utm_medium','utm_campaign','utm_content','utm_term','gclid','gbraid','wbraid','fbclid'] as $key) {
            if (str_starts_with($key,'utm_') ? !$grants['analytics'] : !$grants['marketing']) {
                continue;
            }
            $first = self::clean_cookie('afw_first_'.$key, '/^[\pL\pN _.:~-]{1,160}$/uD');
            if ($first !== '') {
                $ctx['first'][$key] = $first;
            }
            $v = self::clean_cookie('afw_'.$key, '/^[\pL\pN _.:~-]{1,160}$/uD');
            if ($v !== '') {
                $ctx['campaign'][$key] = $v;
            }
        }
        if (empty($ctx['fbc']) && isset($ctx['campaign']['fbclid']) && preg_match('/^[A-Za-z0-9_-]+$/D',$ctx['campaign']['fbclid'])) {
            $ctx['fbc'] = 'fb.1.'.(int)(microtime(true)*1000).'.'.$ctx['campaign']['fbclid'];
        }
        $order->update_meta_data('_afw_context', $ctx);
        $order->save_meta_data();
        self::changed($order->get_id());
    }

    public static function eligible($order): bool {
        return $order instanceof \WC_Order && $order->get_total() > 0 && $order->get_item_count() > 0 &&
            ($order->has_status(['processing','completed']) || (settings()['hold'] && $order->has_status('on-hold')));
    }

    public static function permits($order, string $channel): bool {
        $ctx = $order->get_meta('_afw_context');
        return active() && ($ctx['mode'] ?? '') === settings()['mode'] && allowed($channel, $ctx['consent'] ?? [])
            && apply_filters('afw_order_allowed', true, $order, $channel) === true;
    }

    public static function changed(int $id): void {
        if (!active()) {
            return;
        }
        $order = wc_get_order($id);
        if (!$order instanceof \WC_Order) {
            return;
        }
        if ($order->has_status(['cancelled','failed'])) {
            // A cancellation after partial refunds only reverses the remaining amount.
            self::refund($id, 0);
            return;
        }
        if (!self::eligible($order)) {
            return;
        }
        foreach (['ga','meta'] as $channel) {
            if (self::permits($order,$channel) && server($channel) && destination($channel) && !Queue::exists($id,$channel,'browser')) {
                Queue::add($id,$channel,'purchase');
            }
        }
    }

    public static function refund(int $id, int $refund_id): void {
        if (!active()) {
            return;
        }
        $order = wc_get_order($id);
        if (!$order instanceof \WC_Order || !self::permits($order,'ga') || !server('ga') || !destination('ga')) {
            return;
        }
        // Never emit an orphan refund for an order that was not tracked.
        if (Queue::exists($id, 'ga', 'purchase') && (!Queue::exists($id,'ga','cancel') || !$refund_id)) {
            Queue::add($id,'ga',$refund_id ? 'refund' : 'cancel',$refund_id);
        }
    }

    public static function reversal(\WC_Order $order, int $refund_id): array {
        if ($refund_id) {
            $refund = wc_get_order($refund_id);
            if (!$refund instanceof \WC_Order_Refund || (int) $refund->get_parent_id() !== $order->get_id()) {
                return [];
            }
            return Events::order($order,$refund);
        }
        $amount = Events::order($order);
        unset($amount['items'],$amount['coupon']);
        foreach ($order->get_refunds() as $refund) {
            if (!Queue::exists($order->get_id(),'ga','refund',$refund->get_id())) {
                continue;
            }
            $partial = Events::order($order, $refund);
            foreach (['tax','shipping','value'] as $key) {
                $amount[$key] = max(0, round($amount[$key]-$partial[$key],wc_get_price_decimals()));
            }
        }
        return $amount;
    }

    public static function email_hash($order, bool $google = false): string {
        $email = strtolower(trim($order->get_billing_email()));
        if (!is_email($email)) {
            return '';
        }
        [$local,$host] = explode('@',$email,2);
        if ($google && in_array($host,['gmail.com','googlemail.com'],true)) {
            $email = str_replace('.','',$local).'@'.$host;
        }
        return hash('sha256',$email);
    }
}
