<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Storefront {
    public static function hooks(): void {
        add_filter('rocket_delay_js_exclusions',static function ($items) {
            return array_merge($items,['window.afwConfig','/analytics-for-woocommerce/assets/store.js','afw-store-js']);
        });
        add_action('wp_enqueue_scripts',[self::class,'enqueue']);
        add_filter('woocommerce_available_variation',static function ($data,$parent,$variation) {
            if (active() && is_array($data)) {
                $data['afw_item'] = Events::item($variation);
                if (Funnel::enabled()) {
                    $data['afw_view'] = Funnel::view($data['afw_item'],$parent->get_id());
                }
            }
            return $data;
        },20,3);
        add_action('woocommerce_before_shop_loop_item',[self::class,'marker'],2);
        foreach (['woocommerce/product-template','woocommerce/product-collection','woocommerce/all-products','core/query'] as $block) {
            add_filter('render_block_'.$block,[self::class,'block_list']);
        }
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
        echo '<span hidden '.($product->is_type('variable') ? 'data-afw-group="1" ' : '').
            'data-afw-item="'.esc_attr(wp_json_encode(Events::item($product))).'"></span>';
    }

    public static function block_list(string $html): string {
        if (!active() || !class_exists('\WP_HTML_Tag_Processor') || str_contains($html,'data-afw-item=')) {
            return $html;
        }
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag()) {
            $classes = (string) $tags->get_attribute('class');
            if (!preg_match('/(?:^|\s)(?:wc-block-product|wc-block-grid__product|product)(?:\s|$)/',$classes)
                || !preg_match('/(?:^|\s)post-(\d+)(?:\s|$)/',$classes,$m)) {
                continue;
            }
            $product = wc_get_product((int)$m[1]);
            if ($product && $product->get_status() === 'publish') {
                $tags->set_attribute('data-afw-item',wp_json_encode(Events::item($product)));
                if ($product->is_type('variable')) {
                    $tags->set_attribute('data-afw-group','1');
                }
            }
        }
        return $tags->get_updated_html();
    }

    private static function cart(): array {
        $lines = WC()->cart ? WC()->cart->get_cart() : [];
        return Events::basket(array_map([Events::class,'cart_item'],$lines));
    }

    public static function enqueue(): void {
        if (!active() || is_admin()) {
            return;
        }
        $s = settings();
        $config = [
            'mode'=>$s['mode'],'ga'=>$s['ga'],'pixel'=>$s['pixel'],'ads'=>$s['ads'],'label'=>$s['label'],'enhanced'=>$s['enhanced'],'feed'=>feed_target(),
            'endpoint'=>\WC_AJAX::get_endpoint('afw_events'),
            'currency'=>get_woocommerce_currency(),'decimals'=>wc_get_price_decimals(),
            'page'=>'other',
        ];
        if (is_order_received_page()) {
            $config['page'] = 'receipt';
        } elseif (is_checkout() || is_cart()) {
            $config['page'] = is_cart() ? 'cart' : 'checkout';
            $config['cart'] = self::cart();
        } elseif (is_product() && ($product = wc_get_product(get_queried_object_id()))) {
            $config['page'] = 'product';
            $config['product'] = Events::item($product);
            $config['variable'] = $product->is_type('variable');
        }
        $config['list'] = match (true) {
            is_search() => 'Search results',
            is_product_category(), is_product_tag() => single_term_title('',false),
            is_shop() => 'Shop',
            is_front_page() => 'Home',
            is_product() => 'Related products',
            is_cart() => 'Cross-sells',
            default => 'Products',
        };
        $config['funnel'] = Funnel::config($config);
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
        $basket = Events::basket([Events::cart_item($line,$qty)]);
        $entry = ['name'=>$event,'data'=>$basket,'expires'=>time()+120,'consent'=>$permission,'mode'=>settings()['mode']];
        if ($event === 'add_to_cart' && $permission['marketing'] && Funnel::enabled()) {
            try {
                $entry['eventId'] = Funnel::added($basket);
                $entry['pixel'] = destination('meta');
            } catch (\Throwable $e) {
                // A tracker failure must never abort a WooCommerce cart mutation.
            }
        }
        $list[] = $entry;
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
            if ($qty < $old) {
                $line['quantity'] = $old;
                self::record('remove_from_cart',$line,$old-$qty);
                return;
            }
            // Woo recalculates coupons after this hook, including batch updates.
            $after = static function ($updated) use ($key,$qty,$old,&$after) {
                remove_action('woocommerce_after_calculate_totals',$after,50);
                $line = $updated->get_cart_item($key);
                if ($line) {
                    self::record('add_to_cart',$line,$qty-$old);
                }
            };
            add_action('woocommerce_after_calculate_totals',$after,50);
        }
    }

    public static function endpoint(): void {
        nocache_headers();
        if (!active() || (isset($_POST['mode']) && $_POST['mode'] !== settings()['mode']) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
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
        } elseif (isset($_POST['cart'])) {
            if ($grants['analytics'] || $grants['marketing']) {
                $result['cart'] = self::cart();
                if ($grants['marketing'] && Funnel::enabled()) {
                    $result['checkoutProof'] = Funnel::checkout($result['cart']);
                }
            }
        } elseif (WC()->session) {
            $list = WC()->session->get('afw_events',[]);
            WC()->session->__unset('afw_events');
            wc_setcookie('afw_cart_changed','',time()-3600,is_ssl(),false);
            foreach ($list as $event) {
                if ($event['expires'] >= time() && $event['mode'] === settings()['mode']) {
                    foreach (['marketing','analytics'] as $scope) {
                        $event['consent'][$scope] = $grants[$scope] && !empty($event['consent'][$scope]);
                    }
                    if (isset($event['pixel']) && $event['pixel'] !== destination('meta')) {
                        $event['consent']['marketing'] = false;
                    }
                    $result['events'][] = $event;
                }
            }
        }
        wp_send_json($result);
    }

    public static function receipt(\WC_Order $order,array $grants): array {
        if (!Orders::eligible($order)) {
            if ($order->has_status(['pending','on-hold'])) {
                foreach (['ga','meta','ads'] as $channel) {
                    if (destination($channel) && allowed($channel,$grants) && Orders::permits($order,$channel)
                        && ($channel !== 'ga' || !server('ga'))) {
                        return ['pending'=>true];
                    }
                }
            }
            return [];
        }
        global $wpdb;
        $lock = 'afw-' . md5(DB_NAME.':'.$wpdb->prefix.':'.$order->get_id());
        $held = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock));
        // Busy: another request is claiming. NULL or an error means no lock support; the
        // unique delivery key still allows each channel once, so claim without the lock.
        if ((string)$held === '0') {
            return ['pending'=>true];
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
                $details = settings()['enhanced_details'] && !empty($order->get_meta('_afw_context')['enhanced_details']);
                if ($user = Orders::google_user_data($order,$details)) {
                    $result['userData'] = $user;
                }
            }
        }
        if ($result) {
            $net = Events::order($order);
            foreach (['meta','ads'] as $channel) {
                if (!empty($result[$channel])) {
                    $result[$channel.'Value'] = Events::conversion_value($order,$net,$channel);
                }
            }
            $result['data'] = $net;
            if (!empty($result['ads'])) {
                $result['adsCart'] = Events::cart_data($order);
                $known = $order->get_meta('_afw_context')['new_customer'] ?? null;
                if (is_bool($known)) {
                    $result['newCustomer'] = $known;
                }
            }
            $result['eventId'] = event_id($order->get_id());
        }
        return $result;
    }
}
