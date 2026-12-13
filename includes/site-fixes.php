<?php
if (!defined('ABSPATH')) exit;

/**
 * Site fixes: URL redirects, /llms.txt and per-page <head> tags (canonical,
 * meta, JSON-LD) that the Yozigo GEO dashboard writes over the REST API (namespace yozigo-geo/v1, administrators only;
 * the dashboard signs in with the site's application password) and that this
 * file serves to visitors.
 *
 * /llms.txt is served on 'parse_request' at priority 30: after the tracker
 * (priority 20), so the visit is still reported, and before WordPress runs
 * its page query. Admin, AJAX, cron and REST requests never reach it (see
 * includes/geo-tracker.php). A redirect is served on 'template_redirect' and
 * only when WordPress found no page (404), so a page recreated later at the
 * same path wins over its old redirect. Head tags print on 'wp_head' at
 * priority 1; a page's canonical replaces the one WordPress core, Yoast SEO
 * and Rank Math would print, so the page keeps exactly one.
 */

define('YOZIGO_GEO_REDIRECTS_OPTION', 'yozigo_geo_redirects');
define('YOZIGO_GEO_LLMS_TXT_OPTION', 'yozigo_geo_llms_txt');
// The redirects option is autoloaded on every request, so it stays small.
define('YOZIGO_GEO_MAX_REDIRECTS', 500);
define('YOZIGO_GEO_MAX_LLMS_TXT_BYTES', 100000);
define('YOZIGO_GEO_HEAD_OPTION', 'yozigo_geo_head');
// Not autoloaded (JSON-LD makes it large), but read on every front-end page, so capped.
define('YOZIGO_GEO_MAX_HEAD_BYTES', 500000);
define('YOZIGO_GEO_MAX_HEAD_CONTENT', 1000);

add_action('rest_api_init', 'yozigo_geo_register_site_fix_routes');
add_action('parse_request', 'yozigo_geo_serve_site_fixes', 30);
add_action('template_redirect', 'yozigo_geo_serve_redirect', 1);
add_action('wp', 'yozigo_geo_prepare_head_fixes');
add_action('wp_head', 'yozigo_geo_print_head_fixes', 1);

function yozigo_geo_register_site_fix_routes() {
    register_rest_route('yozigo-geo/v1', '/redirects', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => 'yozigo_geo_rest_list_redirects',
            'permission_callback' => 'yozigo_geo_rest_can_manage',
        ],
        [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => 'yozigo_geo_rest_create_redirect',
            'permission_callback' => 'yozigo_geo_rest_can_manage',
            'args'                => [
                'path'   => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'yozigo_geo_normalize_path'],
                'target' => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'yozigo_geo_sanitize_target'],
            ],
        ],
    ]);
    register_rest_route('yozigo-geo/v1', '/redirects/(?P<id>[a-f0-9]{32})', [
        'methods'             => WP_REST_Server::DELETABLE,
        'callback'            => 'yozigo_geo_rest_delete_redirect',
        'permission_callback' => 'yozigo_geo_rest_can_manage',
    ]);
    register_rest_route('yozigo-geo/v1', '/llms-txt', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => 'yozigo_geo_rest_get_llms_txt',
            'permission_callback' => 'yozigo_geo_rest_can_manage',
        ],
        [
            'methods'             => WP_REST_Server::EDITABLE,
            'callback'            => 'yozigo_geo_rest_put_llms_txt',
            'permission_callback' => 'yozigo_geo_rest_can_manage',
            'args'                => [
                'content' => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'yozigo_geo_sanitize_llms_txt'],
            ],
        ],
        [
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => 'yozigo_geo_rest_delete_llms_txt',
            'permission_callback' => 'yozigo_geo_rest_can_manage',
        ],
    ]);
    register_rest_route('yozigo-geo/v1', '/head', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => 'yozigo_geo_rest_list_head',
            'permission_callback' => 'yozigo_geo_rest_can_manage',
        ],
        [
            'methods'             => WP_REST_Server::EDITABLE,
            'callback'            => 'yozigo_geo_rest_put_head',
            'permission_callback' => 'yozigo_geo_rest_can_manage',
            // Not 'required': a missing path is answered with yozigo_geo_head_invalid like a bad one.
            'args'                => [
                'path'      => ['type' => 'string', 'sanitize_callback' => 'yozigo_geo_normalize_head_path'],
                'canonical' => ['type' => 'string', 'sanitize_callback' => 'yozigo_geo_sanitize_canonical'],
                'meta'      => ['type' => 'array', 'sanitize_callback' => 'yozigo_geo_sanitize_head_meta'],
                'jsonld'    => ['type' => 'array', 'sanitize_callback' => 'yozigo_geo_sanitize_head_jsonld'],
            ],
        ],
    ]);
    register_rest_route('yozigo-geo/v1', '/head/(?P<id>[a-f0-9]{32})', [
        'methods'             => WP_REST_Server::DELETABLE,
        'callback'            => 'yozigo_geo_rest_delete_head',
        'permission_callback' => 'yozigo_geo_rest_can_manage',
    ]);
}

function yozigo_geo_rest_can_manage() {
    return current_user_can('manage_options');
}

/**
 * A redirect source as stored and matched: a site path with one leading
 * slash, decoded, no query and no trailing slash. '' = not usable (the home
 * page, another host, control characters).
 */
function yozigo_geo_normalize_path($value) {
    $value = (string) $value;
    if ($value === '' || $value[0] !== '/' || strpos($value, '//') === 0 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        return '';
    }
    $path = wp_parse_url($value, PHP_URL_PATH);
    if (!is_string($path)) {
        return '';
    }
    // Decoded, so /caf%C3%A9 and /café are one path; a decoded %0A is refused.
    $path = untrailingslashit(rawurldecode($path));
    return ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path)) ? '' : $path;
}

/** A redirect target: a path on this site or an http(s) URL on its host; '' otherwise. */
function yozigo_geo_sanitize_target($value) {
    $value = trim((string) $value);
    if ($value === '' || preg_match('/[\x00-\x20\x7f]/', $value)) {
        return '';
    }
    if ($value[0] === '/') {
        return strpos($value, '//') === 0 ? '' : esc_url_raw($value);
    }
    $scheme = wp_parse_url($value, PHP_URL_SCHEME);
    $host   = wp_parse_url($value, PHP_URL_HOST);
    $home   = wp_parse_url(home_url(), PHP_URL_HOST);
    if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || !is_string($home)) {
        return '';
    }
    if (preg_replace('/^www\./', '', strtolower($host)) !== preg_replace('/^www\./', '', strtolower($home))) {
        return '';
    }
    return esc_url_raw($value, ['http', 'https']);
}

/** Plain text, tags stripped, at most YOZIGO_GEO_MAX_LLMS_TXT_BYTES; '' otherwise. */
function yozigo_geo_sanitize_llms_txt($value) {
    $text = wp_check_invalid_utf8(str_replace("\r\n", "\n", (string) $value), true);
    if (strlen($text) > YOZIGO_GEO_MAX_LLMS_TXT_BYTES) {
        return '';
    }
    return wp_strip_all_tags($text);
}

function yozigo_geo_redirects() {
    $redirects = get_option(YOZIGO_GEO_REDIRECTS_OPTION, []);
    return is_array($redirects) ? $redirects : [];
}

function yozigo_geo_redirect_out($id, $redirect) {
    return ['id' => $id, 'path' => $redirect['path'], 'target' => $redirect['target']];
}

function yozigo_geo_rest_list_redirects() {
    $out = [];
    foreach (yozigo_geo_redirects() as $id => $redirect) {
        $out[] = yozigo_geo_redirect_out($id, $redirect);
    }
    return rest_ensure_response($out);
}

function yozigo_geo_rest_create_redirect($request) {
    $path   = (string) $request['path'];
    $target = (string) $request['target'];
    if ($path === '' || $target === '') {
        return new WP_Error('yozigo_geo_invalid_redirect', __('The path must be a page path on this site and the target a page on this site.', 'yozigo-geo'), ['status' => 400]);
    }
    if (yozigo_geo_normalize_path((string) wp_parse_url($target, PHP_URL_PATH)) === $path) {
        return new WP_Error('yozigo_geo_invalid_redirect', __('A page cannot redirect to itself.', 'yozigo-geo'), ['status' => 400]);
    }
    $redirects = yozigo_geo_redirects();
    // Keyed by the path, so a path can redirect only once.
    $id = md5($path);
    if (isset($redirects[$id])) {
        return new WP_Error('yozigo_geo_redirect_exists', __('This path already redirects.', 'yozigo-geo'), ['status' => 409]);
    }
    if (count($redirects) >= YOZIGO_GEO_MAX_REDIRECTS) {
        return new WP_Error('yozigo_geo_too_many_redirects', __('This site has too many redirects.', 'yozigo-geo'), ['status' => 400]);
    }
    $redirects[$id] = ['path' => $path, 'target' => $target];
    update_option(YOZIGO_GEO_REDIRECTS_OPTION, $redirects);
    return new WP_REST_Response(yozigo_geo_redirect_out($id, $redirects[$id]), 201);
}

function yozigo_geo_rest_delete_redirect($request) {
    $id        = (string) $request['id'];
    $redirects = yozigo_geo_redirects();
    if (!isset($redirects[$id])) {
        return new WP_Error('yozigo_geo_redirect_not_found', __('This redirect is not there any more.', 'yozigo-geo'), ['status' => 404]);
    }
    $gone = yozigo_geo_redirect_out($id, $redirects[$id]);
    unset($redirects[$id]);
    update_option(YOZIGO_GEO_REDIRECTS_OPTION, $redirects);
    return rest_ensure_response(['deleted' => true] + $gone);
}

function yozigo_geo_rest_get_llms_txt() {
    return rest_ensure_response(['content' => (string) get_option(YOZIGO_GEO_LLMS_TXT_OPTION, '')]);
}

function yozigo_geo_rest_put_llms_txt($request) {
    $content = (string) $request['content'];
    if (trim($content) === '') {
        return new WP_Error('yozigo_geo_invalid_llms_txt', __('llms.txt must be plain text, not empty and at most 100 KB.', 'yozigo-geo'), ['status' => 400]);
    }
    // Not autoloaded: only a request for /llms.txt reads it.
    update_option(YOZIGO_GEO_LLMS_TXT_OPTION, $content, false);
    return yozigo_geo_rest_get_llms_txt();
}

function yozigo_geo_rest_delete_llms_txt() {
    delete_option(YOZIGO_GEO_LLMS_TXT_OPTION);
    return yozigo_geo_rest_get_llms_txt();
}

/**
 * What to answer for a request path: ['llms_txt', content], ['redirect',
 * target] or null to let WordPress handle the request.
 */
function yozigo_geo_site_fix_response($request_path) {
    if ($request_path === '/llms.txt') {
        $content = (string) get_option(YOZIGO_GEO_LLMS_TXT_OPTION, '');
        return $content === '' ? null : ['llms_txt', $content];
    }
    $path = yozigo_geo_normalize_path($request_path);
    if ($path === '') {
        return null;
    }
    $redirects = yozigo_geo_redirects();
    $id        = md5($path);
    return isset($redirects[$id]['target']) ? ['redirect', $redirects[$id]['target']] : null;
}

function yozigo_geo_request_path() {
    $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    $path        = wp_parse_url($request_uri, PHP_URL_PATH);
    return is_string($path) ? $path : '';
}

function yozigo_geo_request_fix() {
    return yozigo_geo_site_fix_response(yozigo_geo_request_path());
}

function yozigo_geo_serve_redirect() {
    if (!is_404()) {
        return;
    }
    $response = yozigo_geo_request_fix();
    if ($response !== null && $response[0] === 'redirect') {
        // wp_safe_redirect refuses any host but this site's.
        wp_safe_redirect($response[1], 301, 'Yozigo GEO');
        exit;
    }
}

function yozigo_geo_serve_site_fixes() {
    $response = yozigo_geo_request_fix();
    if ($response === null || $response[0] !== 'llms_txt') {
        return;
    }
    status_header(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo $response[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a text/plain file, its tags stripped when saved; HTML escaping would corrupt it.
    exit;
}

/** A head fix path: '/' for the home page, otherwise as a redirect source; '' = not usable. */
function yozigo_geo_normalize_head_path($value) {
    if (!is_string($value)) {
        return '';
    }
    return $value === '/' ? '/' : yozigo_geo_normalize_path($value);
}

/** A canonical URL: an http(s) URL on this site's host; '' otherwise. */
function yozigo_geo_sanitize_canonical($value) {
    $url = is_string($value) ? yozigo_geo_sanitize_target($value) : '';
    return strpos($url, '/') === 0 ? '' : $url;
}

/**
 * Meta tags: a list of {property: og:*|article:*|twitter:*, content} or
 * {name: description|twitter:*, content}, content plain text of at most
 * YOZIGO_GEO_MAX_HEAD_CONTENT characters; false otherwise.
 */
function yozigo_geo_sanitize_head_meta($value) {
    if (!is_array($value) || $value !== array_values($value)) {
        return false;
    }
    $tags = [];
    foreach ($value as $tag) {
        if (!is_array($tag) || count($tag) !== 2 || !isset($tag['content']) || !is_string($tag['content'])) {
            return false;
        }
        if (isset($tag['property']) && is_string($tag['property']) && preg_match('/^(og|article|twitter):[a-z0-9_:.-]+$/', $tag['property'])) {
            $key = 'property';
        } elseif (isset($tag['name']) && is_string($tag['name']) && preg_match('/^(description|twitter:[a-z0-9_:.-]+)$/', $tag['name'])) {
            $key = 'name';
        } else {
            return false;
        }
        $content = wp_strip_all_tags($tag['content'], true);
        if ($content === '' || mb_strlen($content) > YOZIGO_GEO_MAX_HEAD_CONTENT) {
            return false;
        }
        $tags[] = [$key => $tag[$key], 'content' => $content];
    }
    return $tags;
}

/**
 * JSON-LD: a list of JSON objects, each with an @context or @type; false
 * otherwise. Stored as decoded; printing re-encodes it so it cannot close
 * its script tag.
 */
function yozigo_geo_sanitize_head_jsonld($value) {
    if (!is_array($value) || $value !== array_values($value)) {
        return false;
    }
    foreach ($value as $object) {
        if (!is_array($object) || (!isset($object['@context']) && !isset($object['@type']))) {
            return false;
        }
    }
    return $value;
}

function yozigo_geo_head_items() {
    $items = get_option(YOZIGO_GEO_HEAD_OPTION, []);
    return is_array($items) ? $items : [];
}

function yozigo_geo_head_out($id, $item) {
    return ['id' => $id] + $item;
}

function yozigo_geo_rest_list_head() {
    $out = [];
    foreach (yozigo_geo_head_items() as $id => $item) {
        $out[] = yozigo_geo_head_out($id, $item);
    }
    return rest_ensure_response(['items' => $out]);
}

function yozigo_geo_rest_put_head($request) {
    // The sanitize callbacks turn an invalid value into '' (path, canonical) or false (meta, jsonld).
    $path = isset($request['path']) ? (string) $request['path'] : '';
    $fix  = [
        'path'      => $path,
        'canonical' => isset($request['canonical']) ? $request['canonical'] : null,
        'meta'      => isset($request['meta']) ? $request['meta'] : [],
        'jsonld'    => isset($request['jsonld']) ? $request['jsonld'] : [],
    ];
    if ($path === '' || $fix['canonical'] === '' || $fix['meta'] === false || $fix['jsonld'] === false
        || ($fix['canonical'] === null && $fix['meta'] === [] && $fix['jsonld'] === [])) {
        return new WP_Error('yozigo_geo_head_invalid', __('The path must be a page path on this site, with a canonical URL on this site, og:, article:, twitter: or description meta tags, or JSON-LD objects.', 'yozigo-geo'), ['status' => 400]);
    }
    $items = yozigo_geo_head_items();
    // Keyed by the path: saving a path again replaces its fix.
    $id         = md5($path);
    $items[$id] = $fix;
    $json       = wp_json_encode($items);
    if (!is_string($json) || strlen($json) > YOZIGO_GEO_MAX_HEAD_BYTES) {
        return new WP_Error('yozigo_geo_head_invalid', __('This site has too many head tags.', 'yozigo-geo'), ['status' => 400]);
    }
    update_option(YOZIGO_GEO_HEAD_OPTION, $items, false);
    return rest_ensure_response(yozigo_geo_head_out($id, $fix));
}

function yozigo_geo_rest_delete_head($request) {
    $id    = (string) $request['id'];
    $items = yozigo_geo_head_items();
    if (!isset($items[$id])) {
        return new WP_Error('yozigo_geo_head_not_found', __('These head tags are not there any more.', 'yozigo-geo'), ['status' => 404]);
    }
    unset($items[$id]);
    update_option(YOZIGO_GEO_HEAD_OPTION, $items, false);
    return rest_ensure_response(['deleted' => true]);
}

/** The head fix saved for this request's path, or null. */
function yozigo_geo_request_head_fix() {
    $path  = yozigo_geo_normalize_head_path(yozigo_geo_request_path());
    $items = $path === '' ? [] : yozigo_geo_head_items();
    return isset($items[md5($path)]) ? $items[md5($path)] : null;
}

/** On 'wp', before any wp_head output: a saved canonical replaces every other one. */
function yozigo_geo_prepare_head_fixes() {
    $fix = is_admin() ? null : yozigo_geo_request_head_fix();
    if (empty($fix['canonical'])) {
        return;
    }
    remove_action('wp_head', 'rel_canonical');
    add_filter('get_canonical_url', 'yozigo_geo_head_canonical_url');
    add_filter('wpseo_canonical', '__return_false'); // Yoast SEO
    add_filter('rank_math/frontend/canonical', '__return_false'); // Rank Math
}

function yozigo_geo_head_canonical_url($url) {
    $fix = yozigo_geo_request_head_fix();
    return empty($fix['canonical']) ? $url : $fix['canonical'];
}

function yozigo_geo_print_head_fixes() {
    $fix = yozigo_geo_request_head_fix();
    if ($fix === null) {
        return;
    }
    if (!empty($fix['canonical'])) {
        printf('<link rel="canonical" href="%s">' . "\n", esc_url($fix['canonical']));
    }
    foreach ($fix['meta'] as $tag) {
        $attr = isset($tag['property']) ? 'property' : 'name';
        printf('<meta %s="%s" content="%s">' . "\n", esc_attr($attr), esc_attr($tag[$attr]), esc_attr($tag['content']));
    }
    foreach ($fix['jsonld'] as $object) {
        echo '<script type="application/ld+json" data-yozigo-fix="head">' . wp_json_encode($object, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD: JSON_HEX_TAG encodes every < and >, so it cannot close its script tag; HTML escaping would corrupt the JSON.
    }
}
