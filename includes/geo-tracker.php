<?php
if (!defined('ABSPATH')) exit;

/**
 * Main tracker hook.
 *
 * Hooked on 'parse_request', not 'init'. wp-admin, admin-ajax.php and
 * wp-cron.php never call WP::main(), so 'parse_request' simply never fires
 * for them — no manual is_admin()/wp_doing_ajax()/wp_doing_cron() guard
 * needed. REST requests are excluded the same way: core's rest_api_loaded()
 * is itself hooked on 'parse_request' (priority 10) and calls die() after
 * serving a matched route, so our priority-20 callback never runs for a real
 * REST call. (REST_REQUEST can't be checked directly here — it isn't
 * defined until rest_api_loaded() runs, which is after 'init' fires.)
 *
 * Sends every front-end pageview, bot or human, and lets the backend's bot
 * registry classify it — a hand-maintained UA regex here can never keep pace
 * with the backend's bot list, and it also made it impossible for the
 * backend to compute true AI-traffic-share (it never saw human traffic to
 * use as a denominator). Mirrors the Vercel middleware's tracking model.
 */

add_action('parse_request', 'yozigo_geo_run_tracker', 20);

function yozigo_geo_run_tracker() {

    /** -------------------------------
     *  1. LOAD SETTINGS
     * ------------------------------- */
    $opts = get_option('yozigo_geo_settings', []);
    $api_key = isset($opts['api_key']) ? sanitize_text_field($opts['api_key']) : '';
    if (empty($api_key)) {
        return;
    }

    /** -------------------------------
     *  2. BUILD PAYLOAD
     * ------------------------------- */
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';

    // Truncating after sanitizing can cut a multi-byte character in half;
    // re-check/strip so wp_json_encode() never silently fails on the field.
    $referer_raw = isset($_SERVER['HTTP_REFERER']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_REFERER'])) : '';
    $referer = $referer_raw !== '' ? wp_check_invalid_utf8(substr($referer_raw, 0, 500), true) : 'direct';

    $org_id   = isset($opts['org_id']) ? sanitize_text_field($opts['org_id']) : '';
    $brand_id = isset($opts['brand_id']) ? sanitize_text_field($opts['brand_id']) : '';

    // Path and query are sent as separate fields (matching the Vercel
    // middleware) so the backend can group crawls by page without every
    // ?utm_source=chatgpt.com variant fragmenting into its own "page".
    // Both are read from the one request URI. esc_url_raw is WordPress's URL
    // sanitizer; it keeps percent-encoding intact where sanitize_text_field
    // would strip it and mangle non-ASCII paths.
    $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    $path        = wp_parse_url($request_uri, PHP_URL_PATH);
    $pathname    = is_string($path) ? $path : '';

    // The whole query string is forwarded on purpose: the backend's referral
    // classifier reads utm_source / udm and its dedup key hashes every
    // parameter, so the keys cannot be hand-picked here.
    $query        = [];
    $query_string = wp_parse_url($request_uri, PHP_URL_QUERY);
    if (is_string($query_string) && $query_string !== '') {
        wp_parse_str($query_string, $params);
        foreach ($params as $key => $value) {
            if (is_scalar($value)) {
                $query[sanitize_text_field((string) $key)] = sanitize_text_field((string) $value);
            }
        }
    }

    $payload = [
        'apiKey'    => $api_key,
        'orgId'     => $org_id,
        'brandId'   => $brand_id,
        'path'      => $pathname,
        // An empty PHP array encodes as JSON `[]`; the backend expects an
        // object (`{}`) for `query` and rejects the whole request otherwise.
        'query'     => empty($query) ? new stdClass() : $query,
        'referer'   => $referer,
        'ip'        => yozigo_geo_get_client_ip(),
        // The IP above was read from a trusted hop (Cloudflare header, proxy
        // header or the connection itself), which the collector calls "client"
        // provenance; without it the collector treats the IP as unverified.
        'ipSource'  => 'client',
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        'userAgent' => $ua,
    ];

    /** -------------------------------
     *  3. FIRE REMOTE CALL (NON-BLOCKING)
     * ------------------------------- */
    $resp = wp_remote_post(YOZIGO_GEO_TRACK_ENDPOINT, [
        'headers'  => ['Content-Type' => 'application/json'],
        'body'     => wp_json_encode($payload),
        'timeout'  => 2,
        'blocking' => false,
    ]);

    /** -------------------------------
     *  4. DEBUG LOG ON DISPATCH FAILURE (NO error_log)
     * ------------------------------- */
    if (is_wp_error($resp)) {
        do_action(
            'yozigo_geo_debug_log',
            'Yozigo GEO send failed: ' . $resp->get_error_message(),
            $payload
        );

        do_action('yozigo_geo_send_failed', $payload, $resp);
    }
}

/**
 * Real visitor IP. Cloudflare's header first (Cloudflare overwrites it at
 * the edge, so a client can't spoof it on a CF-fronted site), then the
 * standard proxy header, then the direct connection IP. Every candidate
 * must parse as a real IP before it's trusted — X-Forwarded-For is
 * client-settable on any site with no proxy in front of it.
 */
function yozigo_geo_get_client_ip() {
    $candidates = [];

    if (isset($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $candidates[] = sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP']));
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $candidates[] = explode(',', sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR'])))[0];
    }
    if (isset($_SERVER['REMOTE_ADDR'])) {
        $candidates[] = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
    }

    foreach ($candidates as $ip) {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }

    return '';
}
