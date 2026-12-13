<?php
/**
 * Plugin Name: Yozigo GEO — Track AI Bots, Crawlers and LLM Referral Traffic
 * Description: Tracks visits and sends them to Yozigo GEO analytics for bot/AI-crawler and traffic-share reporting.
 * Version: 1.2.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 5.0
 * Requires PHP: 7.2
 * Text Domain: yozigo-geo
 * Author: Yozigo
 * Author URI: https://www.yozigo.ai
 */

if (!defined('ABSPATH')) exit;

// Override hook: define this in wp-config.php to point a dev or stage site at
// another collector. Left undefined, the plugin reports to production.
if (!defined('YOZIGO_GEO_TRACK_ENDPOINT')) {
    define('YOZIGO_GEO_TRACK_ENDPOINT', 'https://yozigo-geo-backend-service.fly.dev/api/v1/crawl/track');
}

require_once plugin_dir_path(__FILE__) . 'admin/settings-page.php';
require_once plugin_dir_path(__FILE__) . 'includes/geo-tracker.php';
require_once plugin_dir_path(__FILE__) . 'includes/site-fixes.php';

add_action('admin_menu', 'yozigo_geo_add_settings_menu');

function yozigo_geo_add_settings_menu() {
    add_options_page(
        'Yozigo GEO',
        'Yozigo GEO',
        'manage_options',
        'yozigo-geo',
        'yozigo_geo_settings_page'
    );
}
