<?php
namespace AFW;

defined('ABSPATH') || exit;

function settings(): array {
    return (array) get_option('afw_settings', []) + [
        'mode'=>'test', 'ga'=>'', 'pixel'=>'', 'ads'=>'', 'label'=>'',
        'mp'=>false, 'capi'=>false, 'enhanced'=>false, 'hold'=>false, 'profit'=>false, 'capi_funnel'=>false,
        'ads_gross'=>false, 'meta_gross'=>false, 'matching'=>false, 'purge'=>false,
    ];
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
