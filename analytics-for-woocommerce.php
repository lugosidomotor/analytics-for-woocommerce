<?php
/**
 * Plugin Name: Analytics for WooCommerce
 * Description: Google Analytics 4, Google Ads and Meta Pixel with consent-aware checkout tracking and asynchronous delivery.
 * Version: 1.1.0
 * Author: Dömötör Lugosi
 * Requires PHP: 8.1
 * Requires at least: 6.5
 * Requires Plugins: woocommerce
 * WC requires at least: 8.5
 * WC tested up to: 11.3
 * License: GPL-2.0-or-later
 * Update URI: https://github.com/lugosidomotor/analytics-for-woocommerce
 */
namespace AFW;

defined('ABSPATH') || exit;

const VERSION = '1.1.0';
const FILE = __FILE__;

foreach (['settings','events','queue','meta-queue','funnel','orders','storefront','feeds','admin'] as $file) {
    require_once __DIR__ . '/includes/' . $file . '.php';
}
register_activation_hook(FILE, __NAMESPACE__ . '\install');
register_deactivation_hook(FILE, __NAMESPACE__ . '\deactivate');
add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', FILE, true);
    }
});
add_action('plugins_loaded', static function () {
    if (!class_exists('WooCommerce')) {
        return;
    }
    if (get_option('afw_schema') !== VERSION) {
        install();
    }
    Admin::hooks();
    Queue::hooks();
    MetaQueue::hooks();
    Funnel::hooks();
    Storefront::hooks();
    Orders::hooks();
}, 30);
