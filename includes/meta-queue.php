<?php
namespace AFW;

defined('ABSPATH') || exit;

// Short-lived, orderless events never occupy the order ledger or its retry budget.
final class MetaQueue {
    private const HOOK = 'afw_meta_drain';
    private const TTL = HOUR_IN_SECONDS;

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix.'afw_meta_events';
    }

    public static function install(): void {
        global $wpdb;
        $table = self::table();
        dbDelta("CREATE TABLE $table (
            event_id char(36) NOT NULL,
            name varchar(24) NOT NULL,
            visitor char(64) NOT NULL,
            bucket char(64) NOT NULL,
            pixel varchar(25) NOT NULL,
            payload mediumtext NOT NULL,
            state varchar(12) NOT NULL,
            attempts tinyint unsigned NOT NULL DEFAULT 0,
            due bigint NOT NULL,
            created bigint NOT NULL,
            lease char(36) NOT NULL DEFAULT '',
            PRIMARY KEY  (event_id),
            KEY pending (state,due),
            KEY lease (lease),
            KEY visitor (visitor),
            KEY throttle (bucket,created),
            KEY retention (created)
        ) ".$wpdb->get_charset_collate().';');
    }

    public static function hooks(): void {
        add_action(self::HOOK,[self::class,'drain']);
        add_action('afw_meta_cleanup',[self::class,'cleanup']);
        add_action('update_option_afw_settings',static function ($old,$new) {
            foreach (['mode','pixel','capi','capi_funnel'] as $key) {
                if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                    self::clear();
                    break;
                }
            }
        },10,2);
        foreach (['action_scheduler_failed_execution','action_scheduler_unexpected_shutdown','action_scheduler_failed_action'] as $hook) {
            add_action($hook,static function ($id) {
                if (\ActionScheduler::store()->fetch_action((int)$id)->get_hook() === self::HOOK) {
                    self::wake();
                }
            });
        }
    }

    public static function clear(): void {
        global $wpdb;
        $wpdb->query('DELETE FROM '.self::table());
        wp_clear_scheduled_hook('afw_meta_cleanup');
    }

    private static function key(): string {
        return hash_hmac('sha256','afw-meta-queue',wp_salt('auth'),true);
    }

    private static function encode(array $event): string {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $json = wp_json_encode($event);
        return $json ? base64_encode($nonce.sodium_crypto_secretbox($json,$nonce,self::key())) : '';
    }

    private static function decode(string $value): ?array {
        $bytes = base64_decode($value,true);
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (!$bytes || strlen($bytes) <= $n+SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $json = sodium_crypto_secretbox_open(substr($bytes,$n),substr($bytes,0,$n),self::key());
        return $json ? json_decode($json,true) : null;
    }

    public static function revoke(string $visitor,bool $current = true): void {
        global $wpdb;
        $removed = $wpdb->delete(self::table(),['visitor'=>$visitor]);
        if (!$removed && !$current) {
            return;
        }
        // Also reject late keepalive requests from a page that was just closed.
        set_transient('afw_stop_'.$visitor,1,self::TTL);
    }

    public static function push(array $events,string $visitor): bool {
        global $wpdb;
        if (!Funnel::enabled() || !$events || !consent()['marketing'] || get_transient('afw_stop_'.$visitor)) {
            return false;
        }
        $table = self::table();
        $now = time();
        $bucket = hash_hmac('sha256',($_SERVER['REMOTE_ADDR'] ?? '').':'.intdiv($now,60),wp_salt('nonce'));
        if ((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE bucket=%s",$bucket))+count($events)>240) {
            return false;
        }
        $values = [];
        $test = settings()['mode'] === 'test';
        foreach ($events as $event) {
            $payload = $test ? '' : self::encode($event);
            if (!$test && !$payload) {
                return false;
            }
            $values[] = $wpdb->prepare('(%s,%s,%s,%s,%s,%s,%s,%d,%d)',
                $event['event_id'],$event['event_name'],$visitor,$bucket,destination('meta'),
                $payload,$test ? 'test' : 'pending',$now+5,$now);
        }
        $n = $wpdb->query("INSERT IGNORE INTO $table (event_id,name,visitor,bucket,pixel,payload,state,due,created) VALUES ".implode(',',$values));
        if ($n) {
            if (!$test) {
                Queue::schedule(self::HOOK,$now+5);
            }
            self::schedule_cleanup();
        }
        return $n !== false;
    }

    private static function schedule_cleanup(): void {
        if (!wp_next_scheduled('afw_meta_cleanup')) {
            wp_schedule_single_event(time()+self::TTL,'afw_meta_cleanup');
        }
    }

    public static function cleanup(): void {
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE created<=%d",time()-self::TTL));
        if ($wpdb->get_var("SELECT 1 FROM $table LIMIT 1")) {
            self::schedule_cleanup();
            self::wake();
        }
    }

    private static function wake(): void {
        global $wpdb;
        $due = $wpdb->get_var("SELECT MIN(due) FROM ".self::table()." WHERE state IN ('pending','working')");
        if ($due !== null) {
            Queue::schedule(self::HOOK,(int)$due);
        }
    }

    public static function drain(): void {
        global $wpdb;
        $table = self::table();
        if (!Funnel::enabled() || settings()['mode'] !== 'live') {
            $wpdb->query("DELETE FROM $table WHERE state IN ('pending','working')");
            return;
        }
        $lease = wp_generate_uuid4();
        $now = time();
        // Atomic lease. Another worker cannot send the same batch, even after a crash.
        $claimed = $wpdb->query($wpdb->prepare("UPDATE $table SET state='working',lease=%s,due=%d,attempts=attempts+1
            WHERE state IN ('pending','working') AND due<=%d ORDER BY due,created LIMIT 50",$lease,$now+120,$now));
        if (!$claimed) {
            self::wake();
            return;
        }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE state='working' AND lease=%s",$lease));
        if (!wp_using_ext_object_cache() && function_exists('wp_prime_option_caches')) {
            $keys = [];
            foreach (array_unique(array_column($rows,'visitor')) as $visitor) {
                $keys[] = '_transient_afw_stop_'.$visitor;
                $keys[] = '_transient_timeout_afw_stop_'.$visitor;
            }
            if ($keys) {
                wp_prime_option_caches($keys);
            }
        }
        $batch = $revoked = [];
        foreach ($rows as $row) {
            $event = self::decode($row->payload);
            $revoked[$row->visitor] ??= (bool)get_transient('afw_stop_'.$row->visitor);
            if (!$event || $row->pixel !== destination('meta') || $row->created <= $now-self::TTL ||
                $revoked[$row->visitor] ||
                apply_filters('afw_meta_event_allowed',true,$row->visitor,$row->name) !== true) {
                $wpdb->delete($table,['event_id'=>$row->event_id,'lease'=>$lease]);
                continue;
            }
            $batch[] = $event;
        }
        if ($batch) {
            try {
                [$state] = Queue::meta($batch,destination('meta'),'live');
            } catch (\Throwable $e) {
                $state = 'pending';
            }
            if ($state === 'pending') {
                $wpdb->query($wpdb->prepare("UPDATE $table SET due=%d+30*POW(2,attempts-1),
                    state=IF(attempts>=6,'failed','pending'),payload=IF(attempts>=6,'',payload),lease=''
                    WHERE lease=%s",$now,$lease));
            } else {
                // Successful and permanently rejected deliveries retain no matching data.
                $wpdb->update($table,['state'=>$state,'payload'=>'','lease'=>''],['lease'=>$lease]);
            }
        }
        self::wake();
    }

    public static function summary(): string {
        global $wpdb;
        $counts = $wpdb->get_results($wpdb->prepare('SELECT state, COUNT(*) n FROM '.self::table().
            ' WHERE created>%d GROUP BY state',time()-self::TTL),OBJECT_K);
        return sprintf('függő %d · elküldött %d · hibás %d · teszt %d',
            ($counts['pending']->n ?? 0)+($counts['working']->n ?? 0),$counts['sent']->n ?? 0,
            $counts['failed']->n ?? 0,$counts['test']->n ?? 0);
    }
}
