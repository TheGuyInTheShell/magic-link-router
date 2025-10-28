<?php
if (!defined('ABSPATH'))
    exit;

class ML_MagicLinksRouter
{

    public function hook()
    {
        // Captura token desde query o cookie y redirige si el Magic Link lo define
        add_action('template_redirect', array($this, 'maybe_route'), 1);
    }

    public function maybe_route()
    {
        $token = '';
        if (isset($_GET['mltk'])) {
            $token = sanitize_text_field($_GET['mltk']);
        } elseif (isset($_COOKIE['mltk'])) {
            $token = sanitize_text_field($_COOKIE['mltk']);
        }

        if ($token === '')
            return;

        $post = ml_find_magic_link_by_token($token);
        if (!$post) {
            do_action('ml_on_unauthorized', $token);
            return;
        }

        $now = ml_now();
        $exp = ml_get_expiration($post->ID);
        $is_valid = true;

        if ($exp && $now >= $exp) {
            $is_valid = false;
        }

        // Permite anular/forzar la validez
        $is_valid = apply_filters('ml_route_is_valid', $is_valid, $post, $token, $now, $exp);

        if (!$is_valid) {
            do_action('ml_on_expired', $post, $token, $now, $exp);

            if (apply_filters('ml_clear_cookie_on_expired', true, $post, $token)) {
                ml_delete_token_cookie();
            }

            $expired_redirect = apply_filters('ml_redirect_when_expired', '', $post, $token, $now, $exp);
            if (!empty($expired_redirect)) {
                wp_safe_redirect($expired_redirect);
                exit;
            }
            return;
        }

        // Setear cookie si procede
        if (apply_filters('ml_should_set_cookie', true, $post, $token)) {
            $ttl = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30, $post, $token);
            $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
            setcookie('mltk', $token, $now + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
            if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
                setcookie('mltk', $token, $now + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
            }
            do_action('ml_after_cookie_set', $post, $token, $ttl);
        }

        $redirect = get_post_meta($post->ID, '_magic_redirect', true);
        $redirect = apply_filters('ml_redirect_url', $redirect, $post, $token);

        if ($redirect) {
            // ¿Agregar el token al destino?
            $append_default = (isset($_GET['ml_append']) && $_GET['ml_append'] === '1');
            $append = apply_filters('ml_append_token_to_destination', $append_default, $post, $token, $redirect);
            if ($append) {
                $param = apply_filters('ml_token_param', 'mltk', $post);
                $redirect = ml_add_query_arg_preserving($redirect, array($param => $token));
            }

            // Permitir host en redirecciones externas
            $dest_host = parse_url($redirect, PHP_URL_HOST);
            if ($dest_host) {
                add_filter('allowed_redirect_hosts', function ($hosts) use ($dest_host) {
                    $hosts[] = $dest_host;
                    return array_unique($hosts);
                });
            }

            do_action('ml_before_route', $post, $token, $redirect);

            wp_safe_redirect($redirect);
            exit;
        }

        // Si no hay redirect definido, no hacemos nada más.
        do_action('ml_no_redirect_defined', $post, $token);
    }
}
