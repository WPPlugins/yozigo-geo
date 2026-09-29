<?php
if (!defined('ABSPATH')) exit;

/**
 * Settings page for Yozigo GEO
 *
 * Stores options in single option 'yozigo_geo_settings' as an assoc array:
 * [
 *   'api_key' => '...',
 *   'org_id' => '...',
 *   'brand_id' => '...',
 * ]
 */

add_action('admin_init', 'yozigo_geo_admin_init');

function yozigo_geo_admin_init() {
    register_setting(
        'yozigo_geo_settings_group',
        'yozigo_geo_settings',
        'yozigo_geo_validate_settings' // callback for sanitization/validation
    );

    // Suggested wording for the site's own privacy policy (Settings → Privacy
    // → Policy Guide). Visitor IPs leave the site, so site owners must be able
    // to disclose that without reading our code.
    wp_add_privacy_policy_content(
        'Yozigo GEO',
        '<p>' . esc_html__('This site sends every front-end page visit (IP address, user agent, referer, request path and query string) to the Yozigo GEO service to classify bot and AI-crawler traffic. Yozigo privacy policy: https://www.yozigo.ai/privacy', 'yozigo-geo') . '</p>'
    );
}

// Validation callback
function yozigo_geo_validate_settings($input) {
    // Sanitize
    $out = [];
    $out['api_key'] = isset($input['api_key']) ? sanitize_text_field($input['api_key']) : '';
    $out['org_id'] = isset($input['org_id']) ? sanitize_text_field($input['org_id']) : '';
    $out['brand_id'] = isset($input['brand_id']) ? sanitize_text_field($input['brand_id']) : '';

    // Validation: require API key.
    // add_settings_error() (rendered by settings_errors() below) is what
    // stops WP's own default "Settings saved." from also appearing here —
    // options.php only adds that message when no settings error has been
    // registered yet.
    if (empty($out['api_key'])) {
        add_settings_error(
            'yozigo_geo_settings',
            'yozigo_geo_api_key_required',
            __('API Key is required.', 'yozigo-geo'),
            'error'
        );
        return get_option('yozigo_geo_settings', []);
    }

    return $out;
}

// Render settings page
function yozigo_geo_settings_page() {
    if (!current_user_can('manage_options')) return;

    $options = get_option('yozigo_geo_settings', [
        'api_key' => '',
        'org_id' => '',
        'brand_id' => '',
    ]);

    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Yozigo GEO Settings', 'yozigo-geo'); ?></h1>
        <?php settings_errors(); ?>

        <form method="post" action="options.php">
            <?php settings_fields('yozigo_geo_settings_group'); ?>

            <h2><?php esc_html_e('API Configuration', 'yozigo-geo'); ?></h2>
            <table class="form-table">
                <tr>
                    <th><label for="yozigo_api_key"><?php esc_html_e('API Key', 'yozigo-geo'); ?></label></th>
                    <td>
                        <input type="password" id="yozigo_api_key" name="yozigo_geo_settings[api_key]"
                            value="<?php echo esc_attr($options['api_key'] ?? ''); ?>"
                            class="regular-text" />
                        <p class="description"><?php esc_html_e('Your collector API key. Hidden for security.', 'yozigo-geo'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yozigo_org_id"><?php esc_html_e('Org ID', 'yozigo-geo'); ?></label></th>
                    <td>
                        <input type="text" id="yozigo_org_id" name="yozigo_geo_settings[org_id]"
                            value="<?php echo esc_attr($options['org_id'] ?? ''); ?>"
                            class="regular-text" />
                        <p class="description"><?php esc_html_e('Organization identifier.', 'yozigo-geo'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yozigo_brand_id"><?php esc_html_e('Brand ID', 'yozigo-geo'); ?></label></th>
                    <td>
                        <input type="text" id="yozigo_brand_id" name="yozigo_geo_settings[brand_id]"
                            value="<?php echo esc_attr($options['brand_id'] ?? ''); ?>"
                            class="regular-text" />
                        <p class="description"><?php esc_html_e('Brand identifier.', 'yozigo-geo'); ?></p>
                    </td>
                </tr>
            </table>

            <?php submit_button(); ?>
        </form>
    </div>

    <?php
}
