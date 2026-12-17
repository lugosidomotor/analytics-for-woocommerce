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
        return strlen($raw) <= 680 && preg_match($pattern, $raw) ? $raw : '';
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
        foreach (['ga'=>'analytics','ads'=>'marketing','meta'=>'marketing'] as $channel=>$grant) {
            $basis = settings()[$channel.'_value'];
            $ctx[$channel.'_value'] = $grants[$grant] && isset(value_bases()[$basis]) ? $basis : 'net';
        }
        $ctx['enhanced_details'] = $grants['marketing'] && settings()['enhanced'] && settings()['enhanced_details'];
        $ctx['matching'] = $grants['marketing'] && settings()['matching'];
        $ctx['new_customer'] = self::new_customer($order);
        if ($grants['analytics']) {
            preg_match('/^GA\d+\.\d+\.(\d+\.\d+)$/D', cookie('_ga'), $m);
            $ctx['cid'] = self::clean_cookie('afw_client_id','/^\d{1,20}\.\d{1,20}$/D') ?: ($m[1] ?? (wp_rand(100000, 2147483647).'.'.time()));
            $session = rawurldecode(cookie('_ga_' . substr(settings()['ga'], 2)));
            $sid = self::clean_cookie('afw_session_id','/^[1-9]\d{0,11}$/D');
            if (!$sid && (preg_match('/^GS1\.\d+\.(\d{1,12})(?:\.|$)/D',$session,$m)
                || (preg_match('/^GS2\.\d+\./',$session) && preg_match('/[.$]s(\d{1,12})(?:\$|$)/D',$session,$m)))) {
                $sid = $m[1];
            }
            if ($sid) {
                $ctx['sid'] = (int)$sid;
            }
            $at = (int) self::clean_cookie('afw_utm_time','/^\d{13}$/D');
            if ($at && abs(time()-intdiv($at,1000)) <= 1800 && (!$sid || intdiv($at,1000)+60 >= (int)$sid)) {
                $ctx['fresh_campaign'] = true;
            }
        }
        if ($grants['marketing']) {
            foreach (['_fbp','_fbc'] as $name) {
                $ctx[substr($name,1)] = self::clean_cookie($name, '/^fb\.\d+\.\d+\.[\w.~-]+$/D');
            }
        }
        foreach (['utm_source','utm_medium','utm_campaign','utm_content','utm_term','utm_id','utm_source_platform','utm_creative_format','utm_marketing_tactic','dclid','gclid','gbraid','wbraid','gad_source','gad_campaignid','fbclid'] as $key) {
            if (str_starts_with($key,'utm_') ? !$grants['analytics'] : !$grants['marketing']) {
                continue;
            }
            $pattern = str_starts_with($key,'utm_') ? '#^[\pL\pN _.:~|/()+,-]{1,160}$#uD' : '/^[A-Za-z0-9_.~-]{1,512}$/D';
            $first = self::clean_cookie('afw_first_'.$key, $pattern);
            if ($first !== '' && stripos($first,'wc_order_') === false) {
                $ctx['first'][$key] = $first;
            }
            $v = self::clean_cookie('afw_'.$key, $pattern);
            if ($v !== '' && stripos($v,'wc_order_') === false) {
                $ctx['campaign'][$key] = $v;
            }
        }
        $click = $ctx['campaign']['fbclid'] ?? '';
        if ($click && preg_match('/^[A-Za-z0-9_.~-]+$/D',$click)) {
            $at = (int) self::clean_cookie('afw_fbtime','/^\d{13}$/D');
            $now = (int)(microtime(true)*1000);
            if ($at <= $now+60000 && $at >= $now-30*DAY_IN_SECONDS*1000 && !str_ends_with($ctx['fbc'],'.'.$click)) {
                $ctx['fbc'] = 'fb.1.'.$at.'.'.$click;
            }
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
        return active() && ($ctx['time'] ?? 0) >= time()-Queue::RETENTION && ($ctx['mode'] ?? '') === settings()['mode'] && allowed($channel, $ctx['consent'] ?? [])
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
        if ($order->has_status('cancelled')) {
            // A cancellation after partial refunds only reverses the remaining amount.
            self::refund($id, 0);
            return;
        }
        if (!self::eligible($order)) {
            return;
        }
        foreach (['ga','meta'] as $channel) {
            if (self::permits($order,$channel) && server($channel) && destination($channel) && !Queue::exists($id,$channel,'browser')) {
                Queue::resume($id,$channel);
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
        if (Queue::exists($id,'ga','purchase') && !in_array(Queue::exists($id,'ga','cancel'),['sent','test','review'],true)) {
            Queue::add($id,'ga',$refund_id ? 'refund' : 'cancel',$refund_id);
        }
    }

    public static function reversal(\WC_Order $order, int $refund_id): array {
        if ($refund_id) {
            return Events::reversal($order,$refund_id);
        }
        // Only subtract credits actually delivered. Pending credits finish first.
        $left = Events::totals($order);
        foreach ($order->get_refunds() as $refund) {
            if (!in_array(Queue::exists($order->get_id(),'ga','refund',$refund->get_id()),['sent','test'],true)) {
                continue;
            }
            $part = Events::reversal($order,$refund->get_id());
            foreach (Events::CREDIT_FIELDS as $key) {
                if (isset($left[$key])) {
                    $balance = round($left[$key]-($part[$key] ?? 0),wc_get_price_decimals());
                    $left[$key] = $key === 'fee_value' ? $balance : max(0,$balance);
                }
            }
        }
        return $left;
    }

    // Only called for orders with matching enabled at checkout and at dispatch.
    public static function matching(\WC_Order $order): array {
        $country = strtoupper(trim($order->get_billing_country()));
        $values = [
            'fn'=>$order->get_billing_first_name(),'ln'=>$order->get_billing_last_name(),
            'ct'=>$order->get_billing_city(),'zp'=>$order->get_billing_postcode(),'country'=>$country,
        ];
        $digits = self::phone($order);
        if ($digits !== '') {
            $values['ph'] = $digits;
        }
        $hashes = [];
        foreach ($values as $key=>$value) {
            $clean = preg_replace('/[^\p{L}\p{N}]/u','',wc_strtolower($value));
            if ($clean !== '') {
                $hashes[$key] = [hash('sha256',$clean)];
            }
        }
        if ($order->get_customer_id()) {
            $hashes['external_id'] = [hash('sha256',home_url('/').':customer:'.$order->get_customer_id())];
        }
        return $hashes;
    }

    // International number without the plus sign: country code and subscriber number, 7 to 15 digits.
    private static function phone(\WC_Order $order): string {
        $country = strtoupper(trim($order->get_billing_country()));
        $phone = trim($order->get_billing_phone());
        $digits = preg_replace('/\D/','',$phone);
        // "00" counts after punctuation too, e.g. "(0036) 30 …".
        if ($digits && !str_starts_with($phone,'+') && str_starts_with($digits,'00')) {
            $digits = substr($digits,2);
        } elseif ($digits && !str_starts_with($phone,'+')) {
            // WooCommerce lists some codes with an area code: +1809 (North America), +441534 (Jersey),
            // +35818 (Åland). The area code belongs to the national number, so only the country code is
            // prepended, plus the area code when a short local number omits it.
            $code = (string) preg_replace('/\D/','',(string) WC()->countries->get_country_calling_code($country));
            $prefix = str_starts_with($code,'1') ? '1' : (strlen($code) > 3 ? (str_starts_with($code,'44') ? '44' : substr($code,0,3)) : $code);
            $area = (string) substr($code,strlen($prefix));
            if (!$prefix) {
                $digits = '';
            } elseif (!str_starts_with($digits,$prefix)) {
                $national = $country === 'HU' ? preg_replace('/^06/','',$digits) : $digits;
                $national = $country === 'IT' ? $national : ltrim($national,'0');
                if ($area !== '' && !str_starts_with($national,$area) && strlen($national) <= 7) {
                    $national = $area.$national;
                }
                $digits = $prefix.$national;
            }
        }
        return preg_match('/^[1-9]\d{6,14}$/D',(string)$digits) ? $digits : '';
    }

    // Google enhanced conversions with pre-hashed values: lowercase and trimmed before SHA-256,
    // phone in E.164 with the plus sign. Postal code and country travel unhashed by design.
    // Phone alone is not allowed, and an address needs first name, last name, postal code and country.
    public static function google_user_data(\WC_Order $order,bool $details = false): array {
        $data = [];
        $email = self::email_hash($order,true);
        if ($email !== '') {
            $data['sha256_email_address'] = $email;
        }
        if (!$details) {
            return $data;
        }
        $first = trim(wc_strtolower($order->get_billing_first_name()));
        $last = trim(wc_strtolower($order->get_billing_last_name()));
        $postal = trim($order->get_billing_postcode());
        $country = strtoupper(trim($order->get_billing_country()));
        if ($first !== '' && $last !== '' && $postal !== '' && preg_match('/^[A-Z]{2}$/D',$country)) {
            $data['address'] = ['sha256_first_name'=>hash('sha256',$first),'sha256_last_name'=>hash('sha256',$last),
                'postal_code'=>$postal,'country'=>$country];
        }
        $phone = self::phone($order);
        if ($phone !== '' && $data) {
            $data['sha256_phone_number'] = hash('sha256','+'.$phone);
        }
        return $data;
    }

    // Google also ignores dots and plus suffixes in Gmail addresses.
    public static function email_hash($order, bool $google = false): string {
        $email = strtolower(trim($order->get_billing_email()));
        if (!is_email($email)) {
            return '';
        }
        [$local,$host] = explode('@',$email,2);
        if ($google && in_array($host,['gmail.com','googlemail.com'],true)) {
            $email = str_replace('.','',explode('+',$local,2)[0]).'@'.$host;
        }
        return hash('sha256',$email);
    }

    // Google Ads new customer acquisition: no paid order with this email or account in the lookback
    // window (540 days by default). Unknown identity stays unknown instead of counting as new.
    public static function new_customer(\WC_Order $order): ?bool {
        $email = strtolower(trim($order->get_billing_email()));
        $customer = (int)$order->get_customer_id();
        if (!is_email($email) && !$customer) {
            return null;
        }
        $days = max(1,(int)apply_filters('afw_new_customer_days',540));
        // On-hold orders count as purchases when the store counts them as purchases.
        $paid = array_merge(['processing','completed','refunded'],settings()['hold'] ? ['on-hold'] : []);
        $args = ['type'=>'shop_order','limit'=>1,'return'=>'ids','exclude'=>[$order->get_id()],
            'status'=>$paid,'date_created'=>'>'.(time()-$days*DAY_IN_SECONDS)];
        if (is_email($email) && wc_get_orders($args+['billing_email'=>$email])) {
            return false;
        }
        if ($customer && wc_get_orders($args+['customer_id'=>$customer])) {
            return false;
        }
        return true;
    }
}
