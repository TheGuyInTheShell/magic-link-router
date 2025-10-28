<?php
if (!defined('ABSPATH'))
    exit;

/**
 * Helpers sin namespaces. Prefijo ml_*
 */

function ml_now()
{
    // Permite sobreescribir "ahora" (testing, cron) vía filter
    $now = time();
    return apply_filters('ml_now', $now);
}

function ml_current_url()
{
    $scheme = is_ssl() ? 'https://' : 'http://';
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    return $scheme . $host . $uri;
}

function ml_normalize_url($url)
{
    $url = trim($url);
    if ($url === '')
        return '';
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

function ml_get_expiration($post_id)
{
    $exp = get_post_meta($post_id, '_magic_expires_at', true);
    return $exp ? intval($exp) : 0; // timestamp (segundos UNIX) o 0 si no se definió
}

function ml_is_magic_link_expired($post_id)
{
    $exp = ml_get_expiration($post_id);
    if (!$exp)
        return false; // si no hay exp guardada, se considera sin vencimiento
    return (ml_now() >= $exp);
}

function ml_delete_token_cookie()
{
    $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
    $past = time() - DAY_IN_SECONDS;
    setcookie('mltk', '', $past, $path, COOKIE_DOMAIN, is_ssl(), true);
    if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
        setcookie('mltk', '', $past, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
    }
}

function ml_can_access()
{
    if (is_user_logged_in())
        return true;
    $token = ml_detect_request_token();
    if ($token === '')
        return false;
    $post = ml_find_magic_link_by_token($token);
    if (!$post)
        return false;
    if (ml_is_magic_link_expired($post->ID))
        return false;
    return true;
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
        do_action('ml_on_unauthorized', $token);
        wp_die(
            'No tienes permiso para acceder a este recurso. (401 Unauthorized)',
            'Acceso No Autorizado',
            array('response' => 401, 'back_link' => true)
        );
        exit;
    }

    if (ml_is_magic_link_expired($post->ID)) {
        do_action('ml_on_expired', $post, $token, ml_now(), ml_get_expiration($post->ID));
        if (apply_filters('ml_clear_cookie_on_expired', true, $post, $token)) {
            ml_delete_token_cookie();
        }
        $expired_redirect = apply_filters('ml_redirect_when_expired', '', $post, $token);
        if (!empty($expired_redirect)) {
            wp_safe_redirect($expired_redirect);
            exit;
        }
        wp_die(
            'Este enlace ha vencido. (410 Gone)',
            'Enlace vencido',
            array('response' => 410, 'back_link' => true)
        );
        exit;
    }

    // Setear cookie si procede
    if (apply_filters('ml_should_set_cookie', true, $post, $token)) {
        $ttl = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30);
        $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
        setcookie('mltk', $token, ml_now() + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
        if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
            setcookie('mltk', $token, ml_now() + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
        }
    }

    if (!empty($args['enforce_redirect'])) {
        $dest = get_post_meta($post->ID, '_magic_redirect', true);
        if ($dest) {
            $here = ml_current_url();
            if (trailingslashit(ml_normalize_url($here)) !== trailingslashit(ml_normalize_url($dest))) {
                $dest = apply_filters('ml_redirect_url', $dest, $post, $token);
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
