<?php
if (!defined('ABSPATH'))
    exit;

/**
 * Helpers sin namespaces. Prefijo ml_*
 */

function ml_current_url()
{
    $scheme = is_ssl() ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'];
    $uri = $_SERVER['REQUEST_URI'];
    return $scheme . $host . $uri;
}

function ml_normalize_url($url)
{
    $url = trim($url);
    if ($url === '')
        return '';
    // Normalización mínima
    return $url;
}

function ml_detect_request_token()
{
    if (isset($_GET['mltk']))
        return sanitize_text_field($_GET['mltk']);
    if (isset($_COOKIE['mltk']))
        return sanitize_text_field($_COOKIE['mltk']);
    return '';
}

function ml_find_magic_link_by_token($token)
{
    if ($token === '')
        return false;

    $q = new WP_Query(array(
        'post_type' => 'magic_link',
        'post_status' => array('publish', 'draft', 'pending', 'private'),
        'posts_per_page' => 1,
        'meta_query' => array(
            array(
                'key' => '_magic_token',
                'value' => $token,
            )
        ),
        'no_found_rows' => true,
        'fields' => 'all',
    ));

    if ($q->have_posts()) {
        return $q->posts[0];
    }
    return false;
}

function ml_can_access()
{
    if (is_user_logged_in())
        return true;
    $token = ml_detect_request_token();
    if ($token === '')
        return false;
    return (bool) ml_find_magic_link_by_token($token);
}

function ml_require_access($args = array())
{
    $defaults = array(
        'enforce_redirect' => false,
    );
    $args = wp_parse_args($args, $defaults);

    if (is_user_logged_in())
        return true;

    $token = ml_detect_request_token();
    $post = $token ? ml_find_magic_link_by_token($token) : false;

    if (!$post) {
        wp_die(
            'No tienes permiso para acceder a este recurso. (401 Unauthorized)',
            'Acceso No Autorizado',
            array('response' => 401, 'back_link' => true)
        );
        exit;
    }

    // Setea cookie si no existe (para mantener sesión por token)
    if (!isset($_COOKIE['mltk'])) {
        $ttl = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30);
        $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
        setcookie('mltk', $token, time() + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
        if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
            setcookie('mltk', $token, time() + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
        }
    }

    if (!empty($args['enforce_redirect'])) {
        $dest = get_post_meta($post->ID, '_magic_redirect', true);
        if ($dest) {
            $here = ml_current_url();
            // Si quieres obligar a que se navegue por el redirect exacto
            if (trailingslashit(ml_normalize_url($here)) !== trailingslashit(ml_normalize_url($dest))) {
                wp_safe_redirect($dest);
                exit;
            }
        }
    }
    return true;
}

/**
 * Añade query args a una URL sin perder los existentes.
 */
function ml_add_query_arg_preserving($url, $args)
{
    $parts = wp_parse_url($url);
    $query = array();
    if (isset($parts['query'])) {
        parse_str($parts['query'], $query);
    }
    foreach ($args as $k => $v) {
        $query[$k] = $v;
    }
    $base = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '') .
        (isset($parts['host']) ? $parts['host'] : '') .
        (isset($parts['path']) ? $parts['path'] : '');
    $q = http_build_query($query);
    if (!empty($q))
        $base .= '?' . $q;
    if (isset($parts['fragment']))
        $base .= '#' . $parts['fragment'];
    return $base;
}
