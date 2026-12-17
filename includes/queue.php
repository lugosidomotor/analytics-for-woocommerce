<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Queue {
    public const RETENTION = 180 * DAY_IN_SECONDS;
    private const META_VERSION = 'v26.0';

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix.'afw_delivery';
    }

    public static function hooks(): void {
        add_action('afw_drain',[self::class,'drain']);
        add_action('afw_cleanup',[self::class,'cleanup']);
        add_action('deactivated_plugin',[self::class,'wake']);
        add_action('update_option_afw_settings',[self::class,'wake']);
        add_action('add_option_afw_settings',[self::class,'wake']);
        // Exceptions, fatal errors and timeouts all end a drain without its own reschedule.
        $retry = static function ($id) {
            $action = \ActionScheduler::store()->fetch_action((int)$id);
            if ($action->get_hook() === 'afw_drain') {
                self::wake();
            }
        };
        foreach (['action_scheduler_failed_execution','action_scheduler_unexpected_shutdown','action_scheduler_failed_action'] as $hook) {
            add_action($hook,$retry,10,1);
        }
    }

    // Only on migration, configuration changes, inserts and worker completion.
    public static function wake(): void {
        global $wpdb;
        if (!did_action('action_scheduler_init')) {
            add_action('action_scheduler_init',[self::class,'wake']);
            return;
        }
        if (!active()) {
            return;
        }
        $due = $wpdb->get_var($wpdb->prepare("SELECT MIN(due) FROM ".self::table().
            " WHERE mode=%s AND state IN ('pending','working')",settings()['mode']));
        if ($due === null) {
            return;
        }
        self::schedule('afw_drain',(int)$due);
    }

    public static function schedule(string $hook,int $due): void {
        $when = max(time()+2,$due);
        $scheduled = as_get_scheduled_actions([
            'hook'=>$hook,'group'=>'afw','status'=>'pending','per_page'=>1,
            'date'=>$when,'date_compare'=>'<=',
        ],'ids');
        if (!$scheduled) {
            as_schedule_single_action($when,$hook,[],'afw');
        }
    }

    public static function migrate(): void {
        if (!did_action('action_scheduler_init')) {
            add_action('action_scheduler_init',[self::class,'migrate']);
            return;
        }
        // Remove the recurring action from 1.0.0, then restore outstanding work.
        as_unschedule_all_actions('afw_drain',[],'afw');
        self::wake();
        self::schedule_cleanup();
    }

    public static function schedule_cleanup(): void {
        if (!wp_next_scheduled('afw_cleanup')) {
            wp_schedule_single_event(time()+DAY_IN_SECONDS,'afw_cleanup');
        }
    }

    public static function exists(int $id, string $channel, string $kind, int $source = 0): ?string {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SELECT state FROM '.self::table().' WHERE order_id=%d AND channel=%s AND kind=%s AND source_id=%d AND mode=%s',
            $id,$channel,$kind,$source,settings()['mode']));
    }

    public static function states(array $ids): array {
        global $wpdb;
        if (!$ids) {
            return [];
        }
        $list = implode(',',array_map('absint',$ids));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT order_id,channel,kind,state FROM ".self::table().
            " WHERE mode=%s AND order_id IN ($list) AND kind IN ('purchase','browser')",settings()['mode']));
        $states = [];
        foreach ($rows as $row) {
            $states[$row->order_id][$row->channel.'_'.$row->kind] = $row->state;
        }
        return $states;
    }

    public static function resume(int $id,string $channel): void {
        global $wpdb;
        $table = self::table();
        $mode = settings()['mode'];
        $wpdb->query($wpdb->prepare("UPDATE $table SET state='pending',result='',attempts=0,due=%d,created=%d
            WHERE order_id=%d AND channel=%s AND mode=%s AND kind='purchase' AND state='skipped' AND result='reversed_before_send'",
            time(),time(),$id,$channel,$mode));
        if ($channel === 'ga') {
            $wpdb->query($wpdb->prepare("UPDATE $table SET state='review',result='reopened_after_cancel'
                WHERE order_id=%d AND channel='ga' AND mode=%s AND kind='cancel' AND state IN ('sent','test')",$id,$mode));
        }
    }

    public static function cleanup(): void {
        global $wpdb;
        $table = self::table();
        $cutoff = time()-self::RETENTION;
        // Never remove the purchase key while another row for this order is still active.
        $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT order_id FROM $table AS old
            WHERE old.created < %d AND NOT EXISTS (SELECT 1 FROM $table AS newer
            WHERE newer.order_id=old.order_id AND (newer.created >= %d OR newer.state IN ('working','pending')))
            LIMIT 200",$cutoff,$cutoff));
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if ($order && ($order->get_meta('_afw_context')['time'] ?? 0) < $cutoff) {
                $order->delete_meta_data('_afw_context');
                $order->save_meta_data();
            }
            $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE order_id=%d AND created < %d AND state NOT IN ('working','pending')",$id,$cutoff));
        }
        if (count($ids) === 200) {
            wp_schedule_single_event(time()+60,'afw_cleanup');
        } elseif ($wpdb->get_var("SELECT 1 FROM $table LIMIT 1")) {
            self::schedule_cleanup();
        }
        // Daily safety net for open work whose worker was lost.
        self::wake();
    }

    public static function add(int $id, string $channel, string $kind, int $source = 0): bool {
        global $wpdb;
        // A single atomic insert covers retries, refreshes and simultaneous callbacks.
        $state = $kind === 'browser' ? 'rendered' : 'pending';
        $target = destination($channel);
        $due = time();
        if (in_array($kind,['cancel','refund'],true)) {
            $target = $wpdb->get_var($wpdb->prepare('SELECT destination FROM '.self::table().
                " WHERE order_id=%d AND channel=%s AND mode=%s AND kind='purchase' AND source_id=0",$id,$channel,settings()['mode']));
            if (!$target) {
                return false;
            }
            if ($kind === 'cancel') {
                $due += HOUR_IN_SECONDS;
                $wpdb->query($wpdb->prepare("UPDATE ".self::table()." SET state='pending',result='',attempts=0,due=%d,created=%d
                    WHERE order_id=%d AND channel=%s AND mode=%s AND kind='cancel' AND state='skipped' AND result IN ('reopened','no_purchase_sent')",
                    $due,time(),$id,$channel,settings()['mode']));
            }
        }
        $sql = 'INSERT IGNORE INTO '.self::table().' (order_id,channel,kind,source_id,mode,destination,state,due,created)
                VALUES (%d,%s,%s,%d,%s,%s,%s,%d,%d)';
        $inserted = $wpdb->query($wpdb->prepare($sql,$id,$channel,$kind,$source,settings()['mode'],$target,$state,$due,time())) === 1;
        if ($inserted) {
            self::schedule_cleanup();
        }
        if ($state === 'pending') {
            self::wake();
        }
        return $inserted;
    }

    public static function drain(): void {
        global $wpdb;
        if (!active()) {
            return;
        }
        $table = self::table();
        update_option('afw_last_run',time(),false);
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
            if ($state === 'pending' && in_array($result,['waiting_purchase','waiting_refund'],true)) {
                $attempt--;
            } elseif ($state === 'pending' && $attempt >= 7) {
                $state = 'failed';
            }
            $wpdb->update($table,['state'=>$state,'result'=>$result,'attempts'=>$attempt,'due'=>time()+min(3600,60*(2 ** max(0,min(6,$attempt-1))))],['id'=>$row->id,'state'=>'working']);
            if ($row->kind === 'purchase' && $row->channel === 'ga' && in_array($state,['sent','test'],true)) {
                $wpdb->query($wpdb->prepare("UPDATE $table SET state='pending',attempts=0,due=%d,result=''
                    WHERE order_id=%d AND mode=%s AND channel='ga' AND kind IN ('refund','cancel')
                    AND result IN ('waiting_purchase','no_purchase_sent') AND state IN ('pending','skipped','failed')",
                    time(),$row->order_id,$row->mode));
            }
        }
        self::wake();
    }

    private static function has_open_refunds(int $id): bool {
        global $wpdb;
        return (bool)$wpdb->get_var($wpdb->prepare("SELECT 1 FROM ".self::table().
            " WHERE order_id=%d AND channel='ga' AND mode=%s AND kind='refund' AND state IN ('pending','working') LIMIT 1",$id,settings()['mode']));
    }

    public static function send(object $row): array {
        $channel = $row->channel;
        $order = wc_get_order($row->order_id);
        if (!$order instanceof \WC_Order || !Orders::permits($order,$channel) || $row->mode !== settings()['mode']) {
            return ['skipped','no_permission'];
        }
        $purchase = $row->kind === 'purchase';
        $original = $purchase ? null : self::exists($order->get_id(),'ga','purchase');
        if (!$purchase && in_array($original,[null,'skipped','failed'],true)) {
            return ['skipped','no_purchase_sent'];
        }
        if (!server($channel) || ($row->mode === 'live' && !secret($channel)) || !$row->destination || $row->destination !== destination($channel)) {
            return ['failed','check_config'];
        }
        if (time() - $row->created > ($channel === 'ga' ? 71 : 167)*HOUR_IN_SECONDS) {
            return ['failed','expired'];
        }
        if (!$purchase && !in_array($original,['sent','test'],true)) {
            return ['pending','waiting_purchase'];
        }
        if ($row->kind === 'cancel' && !$order->has_status('cancelled')) {
            return ['skipped','reopened'];
        }
        if ($row->kind === 'cancel' && self::has_open_refunds($order->get_id())) {
            return ['pending','waiting_refund'];
        }
        if ($row->kind === 'refund' && in_array(self::exists($order->get_id(),'ga','cancel'),['sent','test','review'],true)) {
            return ['skipped','already_cancelled'];
        }
        if ($purchase && $order->has_status(['cancelled','failed','refunded']) && ((int)$row->attempts === 0 || $order->has_status('failed'))) {
            return ['skipped','reversed_before_send'];
        }
        $data = $purchase ? Events::order($order) : Orders::reversal($order,(int)$row->source_id);
        if (!$data || ($purchase && empty($data['items']))) {
            return ['skipped','missing_data'];
        }
        if (!$purchase && !$data['value'] && !$data['shipping'] && !$data['tax'] && empty($data['fee_value']) && empty($data['gross_order_value'])) {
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
            // With auto-tagging the browser session already carries the click. A manual campaign
            // must not override it, or the imported Ads conversion can lose its Google Ads click.
            $tagged = array_intersect_key($ctx['campaign'] ?? [],array_flip(['gclid','gbraid','wbraid','dclid','gad_source','gad_campaignid']));
            if ($purchase && !empty($ctx['fresh_campaign']) && !($tagged && isset($data['session_id']))) {
                $campaign = [];
                foreach (['source','medium','campaign','term','content','id'] as $field) {
                    if (isset($ctx['campaign']['utm_'.$field])) {
                        $campaign[$field === 'id' ? 'campaign_id' : $field] = $ctx['campaign']['utm_'.$field];
                    }
                }
                if ($campaign) {
                    if (isset($data['session_id'])) {
                        $campaign['session_id'] = $data['session_id'];
                    }
                    array_unshift($body['events'],['name'=>'campaign_details','params'=>$campaign]);
                }
            }
        } else {
            $email = Orders::email_hash($order);
            $user = array_filter([
                'em'=>$email ? [$email] : [], 'fbp'=>$ctx['fbp'] ?? '', 'fbc'=>$ctx['fbc'] ?? '',
                'client_ip_address'=>$order->get_customer_ip_address(),
                'client_user_agent'=>$order->get_customer_user_agent(),
            ]);
            if (!empty($ctx['matching']) && settings()['matching']) {
                $user += Orders::matching($order);
            }
            $data['value'] = Events::conversion_value($order,$data,'meta');
            if (!$user) {
                return ['skipped','no_match_data'];
            }
            return self::meta([[
                'event_name'=>'Purchase','event_time'=>(int)$row->created,'action_source'=>'website',
                'event_source_url'=>wc_get_checkout_url(),'event_id'=>event_id($order->get_id()),
                'user_data'=>$user,'custom_data'=>Events::meta($data),
            ]],$row->destination,$row->mode);
        }
        return self::deliver($url,$headers,$body,$row->mode);
    }

    public static function meta(array $events,string $pixel,string $mode): array {
        $version = (string)apply_filters('afw_meta_api_version',self::META_VERSION);
        if (!preg_match('/^v\d{1,3}\.\d{1,2}$/D',$version)) {
            return ['failed','invalid_meta_version'];
        }
        if (!active() || !server('meta') || $mode !== settings()['mode'] || $pixel !== destination('meta')
            || !preg_match('/^[0-9]{5,25}$/D',$pixel) || ($mode === 'live' && !secret('meta'))) {
            return ['failed','check_config'];
        }
        $url = 'https://graph.facebook.com/'.$version.'/'.$pixel.'/events';
        $headers = ['Content-Type'=>'application/json','Authorization'=>'Bearer '.secret('meta')];
        return self::deliver($url,$headers,['data'=>$events],$mode);
    }

    private static function deliver(string $url,array $headers,array $body,string $mode): array {
        $json = wp_json_encode($body);
        if (!$json) {
            return ['failed','json'];
        }
        if ($mode === 'test') {
            return ['test','not_sent'];
        }
        $response = wp_safe_remote_post($url,['timeout'=>8,'redirection'=>0,'headers'=>$headers,'body'=>$json]);
        if (is_wp_error($response)) {
            return ['pending','transport'];
        }
        $code = wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            if (isset($body['data']) && (int)(json_decode(wp_remote_retrieve_body($response),true)['events_received'] ?? 0) !== count($body['data'])) {
                return ['pending','meta_count_mismatch'];
            }
            return ['sent','http_'.$code];
        }
        return [($code >= 500 || in_array($code,[408,429],true)) ? 'pending' : 'failed','http_'.$code];
    }
}
