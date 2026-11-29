<?php
/**
 * Plugin Name: WCPOS StoreApps Smart Coupons
 * Description: StoreApps Smart Coupons store credit compatibility for WCPOS.
 * Version: 0.2.3
 * Author: kilbot
 * Update URI: https://github.com/wcpos/wcpos-storeapps-smart-coupons
 * Requires Plugins: woocommerce
 * Text Domain: wcpos-storeapps-smart-coupons
 */

namespace WCPOS\StoreAppsSmartCoupons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '0.2.3';

require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-coupon-contract.php';

Plugin::instance();
Coupon_Contract::register();
