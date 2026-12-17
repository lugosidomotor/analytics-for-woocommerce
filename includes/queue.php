<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Queue {
    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix.'afw_delivery';
    }

    public static function hooks(): void {
        add_action('afw_drain',[self::class,'drain']);
        add_action('action_scheduler_init',static function () {
            if (!as_has_scheduled_action('afw_drain', [], 'afw')) {
                as_schedule_recurring_action(time()+60,60,'afw_drain',[],'afw',true);
            }
        });
    }

    public static function exists(int $id, string $channel, string $kind, int $source = 0): ?string {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SELECT state FROM '.self::table().' WHERE order_id=%d AND channel=%s AND kind=%s AND source_id=%d AND mode=%s',
            $id,$channel,$kind,$source,settings()['mode']));
    }

    public static function add(int $id, string $channel, string $kind, int $source = 0): bool {
        global $wpdb;
        // A single atomic insert covers retries, refreshes and simultaneous callbacks.
        $state = $kind === 'browser' ? 'rendered' : 'pending';
        $sql = 'INSERT IGNORE INTO '.self::table().' (order_id,channel,kind,source_id,mode,destination,state,due,created)
                VALUES (%d,%s,%s,%d,%s,%s,%s,%d,%d)';
        return $wpdb->query($wpdb->prepare($sql,$id,$channel,$kind,$source,settings()['mode'],destination($channel),$state,time(),time())) === 1;
    }

    public static function drain(): void {
        global $wpdb;
        if (!active()) {
            return;
        }
        $table = self::table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE mode=%s AND state IN ('pending','working') AND due<=%d ORDER BY id LIMIT 15",settings()['mode'],time()));
        $start = microtime(true);
        foreach ($rows as $row) {
            if (microtime(true)-$start > 20) {
                break;
            }
            $claim = $wpdb->query($wpdb->prepare("UPDATE $table SET state='working',due=%d,attempts=attempts+1 WHERE id=%d AND due<=%d AND state IN ('pending','working')",time()+180,$row->id,time()));
            if (!$claim) {
                continue;
            }
            try {
                [$state,$result] = self::send($row);
            } catch (\Throwable $e) {
                [$state,$result] = ['pending','handler_error'];
            }
            $attempt = 1 + (int) $row->attempts;
            if ($state === 'pending' && $attempt >= 7) {
                $state = 'failed';
            }
            $wpdb->update($table,['state'=>$state,'result'=>$result,'due'=>time()+min(3600,60*(2 ** min(6,$attempt-1)))],['id'=>$row->id,'state'=>'working']);
        }
    }

    public static function send(object $row): array {
        $channel = $row->channel;
        $order = wc_get_order($row->order_id);
        if (!$order instanceof \WC_Order || !Orders::permits($order,$channel) || $row->mode !== settings()['mode']) {
            return ['skipped','no_permission'];
        }
        if (!server($channel) || !$row->destination || $row->destination !== destination($channel)) {
            return ['failed','check_config'];
        }
        if (time() - $row->created > ($channel === 'ga' ? 71 : 167)*HOUR_IN_SECONDS) {
            return ['failed','expired'];
        }
        $purchase = $row->kind === 'purchase';
        if (!$purchase) {
            $original = self::exists($order->get_id(),'ga','purchase');
            if ($original === 'skipped') {
                return ['skipped','no_purchase_sent'];
            }
            if (!in_array($original,['sent','test'],true)) {
                return ['pending','waiting_purchase'];
            }
        }
        if ($purchase && $order->has_status(['cancelled','failed','refunded']) && (int)$row->attempts === 0) {
            return ['skipped','reversed_before_send'];
        }
        $data = $purchase ? Events::order($order) : Orders::reversal($order,(int)$row->source_id);
        if (!$data || ($purchase && empty($data['items']))) {
            return ['skipped','missing_data'];
        }
        if (!$purchase && !$data['value'] && !$data['shipping'] && !$data['tax']) {
            return ['skipped','zero_balance'];
        }
        $ctx = $order->get_meta('_afw_context');
        $headers = ['Content-Type'=>'application/json'];
        if ($channel === 'ga') {
            $url = 'https://www.google-analytics.com/mp/collect?measurement_id='.rawurlencode($row->destination).'&api_secret='.rawurlencode(secret('ga'));
            if ($purchase && !empty($ctx['sid'])) {
                $data['session_id'] = $ctx['sid'];
                $data['engagement_time_msec'] = 1;
            }
            if ($purchase && settings()['profit'] && ($margin = Events::margin($order)) !== null) {
                $data['gross_profit'] = $margin;
            }
            $ads = Orders::permits($order,'meta') ? 'GRANTED' : 'DENIED';
            $body = [
                'client_id'=>$ctx['cid'],'timestamp_micros'=>(int)$row->created * 1000000,
                'consent'=>['ad_user_data'=>$ads,'ad_personalization'=>$ads],
                'events'=>[['name'=>$purchase ? 'purchase' : 'refund','params'=>$data]],
            ];
        } else {
            $url = 'https://graph.facebook.com/v26.0/'.$row->destination.'/events';
            $headers['Authorization'] = 'Bearer '.secret('meta');
            $email = Orders::email_hash($order);
            $user = array_filter([
                'em'=>$email ? [$email] : [], 'fbp'=>$ctx['fbp'] ?? '', 'fbc'=>$ctx['fbc'] ?? '',
                'client_ip_address'=>$order->get_customer_ip_address(),
                'client_user_agent'=>$order->get_customer_user_agent(),
            ]);
            if (!$user) {
                return ['skipped','no_match_data'];
            }
            $body = ['data'=>[[
                'event_name'=>'Purchase','event_time'=>(int)$row->created,'action_source'=>'website',
                'event_source_url'=>wc_get_checkout_url(),'event_id'=>event_id($order->get_id()),
                'user_data'=>$user,'custom_data'=>Events::meta($data),
            ]]];
        }
        $json = wp_json_encode($body);
        if (!$json) {
            return ['failed','json'];
        }
        if ($row->mode === 'test') {
            return ['test','not_sent'];
        }
        $response = wp_safe_remote_post($url,['timeout'=>8,'redirection'=>0,'headers'=>$headers,'body'=>$json]);
        if (is_wp_error($response)) {
            return ['pending','transport'];
        }
        $code = wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            if ($channel === 'meta' && empty(json_decode(wp_remote_retrieve_body($response),true)['events_received'])) {
                return ['failed','meta_not_accepted'];
            }
            return ['sent','http_'.$code];
        }
        return [($code >= 500 || in_array($code,[408,429],true)) ? 'pending' : 'failed','http_'.$code];
    }
}
