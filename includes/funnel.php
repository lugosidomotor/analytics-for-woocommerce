<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Funnel {
    public static function hooks(): void {
        add_action('wc_ajax_afw_meta',[self::class,'endpoint']);
    }

    public static function enabled(): bool {
        $s = settings();
        return active() && $s['capi_funnel'] && server('meta') && (bool)$s['pixel']
            && ($s['mode'] === 'test' || (secret('meta') !== '' && function_exists('sodium_crypto_secretbox')));
    }

    private static function source(string $url): string {
        return preg_split('/[?#]/',$url,2)[0];
    }

    // Only canonical public routes. Never include a checkout key, search term or account path.
    private static function page(): string {
        if (is_checkout() || is_order_received_page()) {
            return wc_get_checkout_url();
        }
        if (is_cart()) {
            return wc_get_cart_url();
        }
        if (is_shop()) {
            return wc_get_page_permalink('shop');
        }
        if (is_product_category() || is_product_tag()) {
            $link = get_term_link(get_queried_object());
            if (!is_wp_error($link)) {
                return $link;
            }
        }
        if (is_singular() && !is_account_page() && !post_password_required()) {
            return (string)get_permalink();
        }
        return home_url('/');
    }

    public static function config(array $config): array {
        if (!self::enabled()) {
            return [];
        }
        $out = ['url'=>\WC_AJAX::get_endpoint('afw_meta'),'page'=>self::proof('page',self::page())];
        if (!empty($config['product'])) {
            $out['view'] = self::view($config['product'],get_queried_object_id(),$config['variable']);
        }
        if ($config['page'] === 'checkout' && !empty($config['cart']['items'])) {
            $out['checkout'] = self::checkout($config['cart']);
        }
        return $out;
    }

    public static function view(array $item,int $parent,bool $group = false): string {
        $data = Events::basket([$item]);
        $custom = Events::meta($data);
        $custom['content_type'] = $group ? 'product_group' : 'product';
        return self::proof('view',(string)get_permalink($parent),$custom);
    }

    public static function checkout(array $cart): string {
        return !empty($cart['items']) ? self::proof('checkout',wc_get_checkout_url(),Events::meta($cart)) : '';
    }

    // Cacheable offer snapshots contain only public product IDs, prices and quantities.
    // The browser can report an interaction, never choose amounts, order data or a pixel.
    private static function proof(string $scope,string $url,array $data = []): string {
        $body = base64_encode(wp_json_encode([$scope,self::source($url),$data,time()+7*DAY_IN_SECONDS]));
        return $body.'.'.self::signature($body);
    }

    private static function signature(string $body): string {
        return hash_hmac('sha256','afw-meta|'.settings()['mode'].'|'.destination('meta').'|'.$body,wp_salt('secure_auth'));
    }

    private static function user(): array {
        $user = [];
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (filter_var($ip,FILTER_VALIDATE_IP)) {
            $user['client_ip_address'] = $ip;
        }
        $user['client_user_agent'] = substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? '')),0,512);
        foreach (['fbp','fbc'] as $name) {
            $v = cookie('_'.$name);
            if (preg_match('/^fb\.\d{1,3}\.\d{10,13}\.[A-Za-z0-9_.~-]{1,512}$/D',$v)) {
                $user[$name] = $v;
            }
        }
        $click = cookie('afw_fbclid');
        $when = cookie('afw_fbtime');
        if (preg_match('/^[A-Za-z0-9_.~-]{1,512}$/D',$click) && preg_match('/^\d{13}$/D',$when)
            && (int)$when >= (time()-30*DAY_IN_SECONDS)*1000 && (int)$when <= (time()+60)*1000
            && !str_ends_with($user['fbc'] ?? '', '.'.$click)) {
            $user['fbc'] = 'fb.1.'.$when.'.'.$click;
        }
        return array_filter($user);
    }

    private static function event(string $name,string $id,string $url,array $custom,array $user): array {
        $event = [
            'event_name'=>$name,'event_id'=>$id,'event_time'=>time(),'action_source'=>'website',
            'event_source_url'=>self::source($url),'user_data'=>$user,
        ];
        if ($custom) {
            $event['custom_data'] = $custom;
        }
        return $event;
    }

    private static function visitor(string $id): string {
        return hash_hmac('sha256','afw-visitor:'.$id,wp_salt('nonce'));
    }

    // The cart mutation, amount and UUID come from WooCommerce, not an AJAX claim.
    public static function added(array $basket): string {
        if (!self::enabled() || !consent()['marketing']) {
            return '';
        }
        $sid = cookie('afw_meta_sid');
        if (!wp_is_uuid($sid,4)) {
            $sid = wp_generate_uuid4();
            wc_setcookie('afw_meta_sid',$sid,time()+HOUR_IN_SECONDS,is_ssl(),false);
            $_COOKIE['afw_meta_sid'] = $sid;
        }
        $id = wp_generate_uuid4();
        $url = get_permalink((int)$basket['items'][0]['item_id']) ?: wc_get_cart_url();
        $event = self::event('AddToCart',$id,$url,Events::meta($basket),self::user());
        MetaQueue::push([$event],self::visitor($sid));
        return $id;
    }

    public static function collect(array $input,string $sid): int {
        if (!self::enabled() || !consent()['marketing'] || !wp_is_uuid($sid,4) || !$input || count($input)>10) {
            return 403;
        }
        $scopes = ['PageView'=>'page','ViewContent'=>'view','InitiateCheckout'=>'checkout','AddPaymentInfo'=>'checkout'];
        $events = [];
        $user = self::user();
        foreach ($input as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null) || !isset($scopes[$entry['name']])
                || !is_string($entry['id'] ?? null) || !wp_is_uuid($entry['id'],4) || !is_string($entry['proof'] ?? null)) {
                return 400;
            }
            [$body,$mac] = array_pad(explode('.',$entry['proof'],2),2,'');
            if (!hash_equals(self::signature($body),$mac)) {
                return 403;
            }
            [$scope,$url,$custom,$expires] = json_decode(base64_decode($body),true);
            if ($scope !== $scopes[$entry['name']] || $expires < time()) {
                return 403;
            }
            $events[] = self::event($entry['name'],$entry['id'],$url,$custom,$user);
        }
        return MetaQueue::push($events,self::visitor($sid)) ? 200 : 429;
    }

    public static function endpoint(): void {
        nocache_headers();
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $home = wp_parse_url(home_url('/'));
        $expected = $home['scheme'].'://'.$home['host'].(isset($home['port']) ? ':'.$home['port'] : '');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_AFW_REQUEST'] ?? '') !== '1'
            || $origin !== $expected || ($_SERVER['CONTENT_LENGTH'] ?? 0)>60000) {
            wp_send_json([],403);
        }
        $sid = cookie('afw_meta_sid');
        if (isset($_POST['revoke'])) {
            // The browser may already have expired the cookie by the time fetch starts.
            $old = is_string($_POST['revoke']) ? $_POST['revoke'] : '';
            if (wp_is_uuid($old,4)) {
                MetaQueue::revoke(self::visitor($old),hash_equals($sid,$old));
            }
            wp_send_json([]);
        }
        if (($_POST['mode'] ?? '') !== settings()['mode'] || !is_string($_POST['batch'] ?? null)
            || strlen($_POST['batch'])>48000) {
            wp_send_json([],400);
        }
        $input = json_decode(wp_unslash($_POST['batch']),true,5);
        $status = is_array($input) ? self::collect($input,$sid) : 400;
        wp_send_json([],$status);
    }
}
