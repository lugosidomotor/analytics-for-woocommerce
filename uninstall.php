<?php
defined('WP_UNINSTALL_PLUGIN') || exit;

if (empty(get_option('afw_settings',[])['purge'])) {
    return;
}

global $wpdb;
wp_clear_scheduled_hook('afw_drain');
wp_clear_scheduled_hook('afw_cleanup');
wp_clear_scheduled_hook('afw_meta_cleanup');
if (function_exists('as_unschedule_all_actions') && did_action('action_scheduler_init')) {
    as_unschedule_all_actions('afw_meta_drain',[],'afw');
    as_unschedule_all_actions('afw_drain',[],'afw');
}
delete_metadata('post',0,'_afw_context','',true);
$meta = $wpdb->prefix.'wc_orders_meta';
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($meta))) === $meta) {
    $wpdb->delete($meta,['meta_key'=>'_afw_context']);
}
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}afw_delivery");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}afw_meta_events");
foreach (['afw_settings','afw_check','afw_validation','afw_last_run','afw_schema'] as $name) {
    delete_option($name);
}
