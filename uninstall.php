<?php
// WordPress only ever loads this file directly, as part of its own plugin-
// deletion flow — WP_UNINSTALL_PLUGIN is the marker it sets to prove that.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('yozigo_geo_settings');
delete_option('yozigo_geo_retry_queue'); // orphaned leftover from <= 1.0.0; the retry queue was removed in 1.1.0
delete_option('yozigo_geo_redirects');
delete_option('yozigo_geo_llms_txt');
delete_option('yozigo_geo_head');
delete_transient('yozigo_geo_admin_error');
