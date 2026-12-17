<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Storefront {
    public static function hooks(): void {
        add_action('wp_enqueue_scripts',[self::class,'enqueue']);
        add_filter('woocommerce_available_variation',static function ($data,$parent,$variation) {
            if (active() && is_array($data)) {
                $data['afw_item'] = Events::item($variation);
            }
            return $data;
        },20,3);
        add_action('woocommerce_before_shop_loop_item',[self::class,'marker'],2);
        add_action('woocommerce_add_to_cart',[self::class,'added'],50,3);
        add_action('woocommerce_cart_item_removed',[self::class,'removed'],50,2);
        add_action('woocommerce_after_cart_item_quantity_update',[self::class,'quantity'],50,4);
        add_action('wc_ajax_afw_events',[self::class,'endpoint']);
    }

    public static function marker(): void {
        global $product;
        if (!active() || !$product instanceof \WC_Product) {
            return;
        }
        echo '<span hidden data-afw-item="'.esc_attr(wp_json_encode(Events::item($product))).'"></span>';
    }

    public static function enqueue(): void {
        if (!active() || is_admin()) {
            return;
        }
        $s = settings();
        $config = [
            'mode'=>$s['mode'],'ga'=>$s['ga'],'pixel'=>$s['pixel'],'ads'=>$s['ads'],'label'=>$s['label'],
            'endpoint'=>\WC_AJAX::get_endpoint('afw_events'),
            'currency'=>get_woocommerce_currency(),'decimals'=>wc_get_price_decimals(),
            'page'=>'other',
        ];
        if (is_order_received_page()) {
            $config['page'] = 'receipt';
        } elseif (is_checkout() || is_cart()) {
            $config['page'] = is_cart() ? 'cart' : 'checkout';
            $lines = WC()->cart ? WC()->cart->get_cart() : [];
            $config['cart'] = Events::basket(array_map([Events::class,'cart_item'],$lines));
        } elseif (is_product() && ($product = wc_get_product(get_queried_object_id()))) {
            $config['page'] = 'product';
            $config['product'] = Events::item($product);
            $config['variable'] = $product->is_type('variable');
        }
        $config['list'] = is_product_category() ? single_term_title('',false) : (is_shop() ? 'Shop' : 'Related products');
        wp_enqueue_script('afw-store',plugins_url('assets/store.js',FILE),[],VERSION,true);
        wp_add_inline_script('afw-store','window.afwConfig='.wp_json_encode($config,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS).';','before');
    }

    private static function record(string $event, array $line, int $qty): void {
        $permission = consent();
        if (!active() || !$qty || !WC()->session || !($permission['analytics'] || $permission['marketing'])) {
            return;
        }
        $list = WC()->session->get('afw_events',[]);
        // The add-to-cart action runs after WooCommerce recalculates discounts.
        // Removal callbacks still have the original line in the removed cart.
        $list[] = ['name'=>$event,'data'=>Events::basket([Events::cart_item($line,$qty)]),
            'expires'=>time()+120,'consent'=>$permission,'mode'=>settings()['mode']];
        WC()->session->set('afw_events',array_slice($list,-25));
        wc_setcookie('afw_cart_changed','1',time()+120,is_ssl(),false);
    }

    public static function added($key,$product,$qty): void {
        $line = WC()->cart->get_cart_item($key);
        if ($line) {
            self::record('add_to_cart',$line,(int)$qty);
        }
    }

    public static function removed($key,$cart): void {
        $line = $cart->removed_cart_contents[$key] ?? [];
        if ($line) {
            $line['data'] = wc_get_product($line['variation_id'] ?: $line['product_id']);
            if ($line['data']) {
                self::record('remove_from_cart',$line,(int)$line['quantity']);
            }
        }
    }

    public static function quantity($key,$qty,$old,$cart): void {
        $line = $cart->get_cart_item($key);
        // WC also emits this hook before add_to_cart for an existing line.
        if (active() && $line && $qty != $old && !in_array('add_to_cart',wp_list_pluck(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,9),'function'),true)) {
            unset($line['line_total']);
            self::record($qty > $old ? 'add_to_cart' : 'remove_from_cart',$line,abs((int)$qty-(int)$old));
        }
    }

    public static function endpoint(): void {
        nocache_headers();
        if (!active() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
            ($_SERVER['HTTP_X_AFW_REQUEST'] ?? '') !== '1' ||
            (isset($_SERVER['HTTP_ORIGIN']) && !is_allowed_http_origin($_SERVER['HTTP_ORIGIN']))) {
            wp_send_json([],403);
        }
        $grants = consent();
        $result = ['events'=>[]];
        if (isset($_POST['key'])) {
            $key = is_string($_POST['key']) ? wc_clean(wp_unslash($_POST['key'])) : '';
            $id = $key !== '' ? wc_get_order_id_by_order_key($key) : 0;
            $order = $id ? wc_get_order($id) : false;
            if (!$order instanceof \WC_Order || !hash_equals($order->get_order_key(),$key) ||
                ($order->get_user_id() && (int) $order->get_user_id() !== get_current_user_id())) {
                wp_send_json([],403);
            }
            $result['purchase'] = self::receipt($order,$grants);
        } elseif (WC()->session) {
            $list = WC()->session->get('afw_events',[]);
            WC()->session->__unset('afw_events');
            wc_setcookie('afw_cart_changed','',time()-3600,is_ssl(),false);
            foreach ($list as $event) {
                if ($event['expires'] >= time() && $event['mode'] === settings()['mode']) {
                    $result['events'][] = $event;
                }
            }
        }
        wp_send_json($result);
    }

    public static function receipt(\WC_Order $order,array $grants): array {
        if (!Orders::eligible($order)) {
            return [];
        }
        global $wpdb;
        $lock = 'afw-' . md5(DB_NAME.':'.$wpdb->prefix.':'.$order->get_id());
        $held = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock));
        if ((string)$held === '0') {
            return [];
        }
        try {
            return self::claim($order,$grants);
        } finally {
            if ((string)$held === '1') {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    private static function claim(\WC_Order $order, array $grants): array {
        $result = [];
        foreach (['ga','meta','ads'] as $channel) {
            if (!destination($channel) || !allowed($channel,$grants) || !Orders::permits($order,$channel)) {
                continue;
            }
            $id = $order->get_id();
            if ($channel === 'ga' && (server('ga') || Queue::exists($id,'ga','purchase'))) {
                continue;
            }
            if ($channel === 'meta' && server('meta') && !Queue::exists($id,'meta','purchase')) {
                Queue::add($id,'meta','purchase');
            }
            if (!Queue::add($id,$channel,'browser')) {
                continue;
            }
            $result[$channel] = true;
            if ($channel === 'ads' && settings()['enhanced'] && settings()['mode'] === 'live') {
                $result['email'] = Orders::email_hash($order,true);
            }
        }
        if ($result) {
            $result['data'] = Events::order($order);
            $result['eventId'] = event_id($order->get_id());
        }
        return $result;
    }
}
