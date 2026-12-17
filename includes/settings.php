<?php
namespace AFW;

defined('ABSPATH') || exit;

function settings(): array {
    $s = (array) get_option('afw_settings', []);
    // 1.0.1 stored a gross switch per channel. Read it as the full order total.
    foreach (['ga','ads','meta'] as $channel) {
        if (!isset($s[$channel.'_value'])) {
            $s[$channel.'_value'] = !empty($s[$channel.'_gross']) ? 'total' : 'net';
        }
        unset($s[$channel.'_gross']);
    }
    return $s + [
        'mode'=>'test', 'ga'=>'', 'pixel'=>'', 'ads'=>'', 'label'=>'',
        'merchant'=>'', 'feed_country'=>'', 'feed_language'=>'', 'feed_label'=>'',
        'mp'=>false, 'capi'=>false, 'enhanced'=>false, 'hold'=>false, 'profit'=>false,
        'capi_funnel'=>false, 'enhanced_details'=>false,
        'matching'=>false, 'purge'=>false,
    ];
}

// Merchant Center target for conversions with cart data. Item IDs already match the feed.
// aw_feed_label is documented for GA4-sourced conversions only; Merchant Center Next labels
// may differ from the country code, so it has its own setting.
function feed_target(bool $label = false): array {
    $s = settings();
    $country = strtoupper($s['feed_country'] ?: (function_exists('WC') && WC()->countries ? WC()->countries->get_base_country() : ''));
    $target = ['aw_feed_country'=>$country,'aw_feed_language'=>strtoupper($s['feed_language'] ?: substr((string) get_locale(),0,2))];
    if ($s['merchant'] !== '') {
        $target = ['aw_merchant_id'=>(int)$s['merchant']] + $target;
    }
    if ($label) {
        $target['aw_feed_label'] = $s['feed_label'] ?: $country;
    }
    return array_filter((array) apply_filters('afw_feed_target',$target,$label));
}

// Purchase value sent to direct Google Ads conversions and Meta.
function value_bases(): array {
    return [
        'net'=>'Nettó termékérték kedvezményekkel (alapértelmezett)',
        'items'=>'Bruttó termékérték kedvezményekkel, szállítás és díjak nélkül',
        'total'=>'Bruttó végösszeg szállítással és díjakkal',
    ];
}

// The Cloudflare plugin reads this list while it loads, so it is registered before plugins_loaded.
// With APO or its page cache enabled, every afw_purge_page_cache call purges the zone.
add_filter('cloudflare_purge_everything_actions', static function ($actions) {
    $actions = (array) $actions;
    $actions[] = 'afw_purge_page_cache';
    return $actions;
});

// Mirrors the Cloudflare plugin: it only purges with credentials and APO or its page cache enabled.
function cloudflare_purges(): bool {
    $on = static function (string $option): bool {
        $setting = get_option($option);
        $value = is_array($setting) ? ($setting['value'] ?? null) : null;
        return $value !== null && $value !== false && $value !== 'off';
    };
    $key = (defined('CLOUDFLARE_API_KEY') && CLOUDFLARE_API_KEY !== '') || (string) get_option('cloudflare_api_key','') !== '';
    return $key && ($on('automatic_platform_optimization') || $on('plugin_specific_cache'));
}

// Cached HTML carries window.afwConfig, so a frontend change needs fresh pages everywhere.
function purge_page_cache(): array {
    $done = [];
    if (function_exists('rocket_clean_domain')) {
        rocket_clean_domain();
        $done[] = 'rocket';
    }
    if (has_action('afw_purge_page_cache')) {
        do_action('afw_purge_page_cache');
        $done[] = class_exists('\\CF\\WordPress\\Hooks') && !cloudflare_purges() ? 'cloudflare-idle' : 'cdn';
    }
    return $done;
}

function conflict(): bool {
    return defined('PYS_FREE_VERSION') || defined('PYS_VERSION') || function_exists('PixelYourSite\PYS');
}

function active(): bool {
    $mode = settings()['mode'];
    return $mode === 'test' || ($mode === 'live' && !conflict());
}

function secret(string $channel): string {
    $name = $channel === 'ga' ? 'AFW_GA_SECRET' : 'AFW_META_TOKEN';
    return defined($name) ? trim((string) constant($name)) : '';
}

function server(string $channel): bool {
    $s = settings();
    return !empty($s[$channel === 'ga' ? 'mp' : 'capi']);
}

function destination(string $channel): string {
    $s = settings();
    return match ($channel) {
        'ga' => $s['ga'],
        'meta' => $s['pixel'],
        'ads' => $s['ads'] && $s['label'] ? $s['ads'].'/'.$s['label'] : '',
        default => '',
    };
}

function cookie(string $key): string {
    return isset($_COOKIE[$key]) && is_string($_COOKIE[$key]) ? wp_unslash($_COOKIE[$key]) : '';
}

// No affirmative signal means no measurement. A custom CMP must also supply
// the matching browser event. Never infer advertising permission from analytics.
function consent(): array {
    $pairs = [];
    foreach (explode(',', rawurldecode(cookie('cookieyes-consent'))) as $pair) {
        [$name, $value] = array_pad(explode(':', $pair, 2), 2, '');
        $pairs[trim($name)] = trim($value);
    }
    $yes = ($pairs['action'] ?? '') === 'yes' && ($pairs['consent'] ?? '') === 'yes';
    $grants = apply_filters('afw_consent', [
        'analytics' => $yes && ($pairs['analytics'] ?? '') === 'yes',
        'marketing' => $yes && ($pairs['advertisement'] ?? '') === 'yes',
    ]);
    return ['analytics'=>($grants['analytics'] ?? false) === true, 'marketing'=>($grants['marketing'] ?? false) === true];
}

function allowed(string $channel, array $grants): bool {
    return !empty($grants[$channel === 'ga' ? 'analytics' : 'marketing']);
}

function event_id(int $order): string {
    return 'wc-' . substr(hash('sha256', home_url('/') . ':' . $order), 0, 32);
}

function install(): void {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = $wpdb->prefix . 'afw_delivery';
    dbDelta("CREATE TABLE $table (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        order_id bigint unsigned NOT NULL,
        channel varchar(16) NOT NULL,
        kind varchar(32) NOT NULL,
        source_id bigint unsigned NOT NULL DEFAULT 0,
        mode varchar(10) NOT NULL,
        destination varchar(128) NOT NULL,
        state varchar(16) NOT NULL,
        attempts int NOT NULL DEFAULT 0,
        due bigint NOT NULL,
        created bigint NOT NULL,
        result varchar(64) NOT NULL DEFAULT '',
        PRIMARY KEY  (id),
        UNIQUE KEY once_only (order_id,channel,kind,source_id,mode),
        KEY pending (state,due),
        KEY history (mode,state,id),
        KEY retention (created)
    ) " . $wpdb->get_charset_collate() . ';');
    MetaQueue::install();
    update_option('afw_schema', VERSION, false);
    if (class_exists('WooCommerce')) {
        Queue::migrate();
    }
}

function deactivate(): void {
    if (function_exists('as_unschedule_all_actions') && did_action('action_scheduler_init')) {
        as_unschedule_all_actions('afw_meta_drain', [], 'afw');
        as_unschedule_all_actions('afw_drain', [], 'afw');
    }
    wp_clear_scheduled_hook('afw_drain');
    MetaQueue::clear();
    wp_clear_scheduled_hook('afw_cleanup');
}
