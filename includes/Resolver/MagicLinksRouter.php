<?php
if (!defined('ABSPATH'))
    exit;

class ML_MagicLinksRouter
{

    public function hook()
    {
        // Ejecuta temprano en front. Evitamos admin y cron.
        add_action('template_redirect', array($this, 'maybe_route'), 1);
    }

    public function maybe_route()
    {
        if (is_admin())
            return;

        // Detecta token y su fuente (query o cookie)
        list($token, $source) = function_exists('ml_detect_token_and_source')
            ? ml_detect_token_and_source()
            : array('', '');

        if ($token === '')
            return;

        $post = ml_find_magic_link_by_token($token);
        if (!$post) {
            do_action('ml_on_unauthorized', $token);
            return;
        }

        // Expiración
        $now = function_exists('ml_now') ? ml_now() : time();
        $exp = ml_get_expiration($post->ID);
        $is_valid = true;
        if ($exp && $now >= $exp)
            $is_valid = false;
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

        // ¿Setear cookie? (por defecto sí)
        if (apply_filters('ml_should_set_cookie', true, $post, $token)) {
            $ttl = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30, $post, $token);
            $param = ml_token_param_name();
            $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
            setcookie($param, $token, $now + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
            if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
                setcookie($param, $token, $now + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
            }
            do_action('ml_after_cookie_set', $post, $token, $ttl);
        }

        // Destino configurado
        $redirect = get_post_meta($post->ID, '_magic_redirect', true);
        $redirect = apply_filters('ml_redirect_url', $redirect, $post, $token);
        if (empty($redirect)) {
            do_action('ml_no_redirect_defined', $post, $token);
            return;
        }

        // ⚠️ Anti-bucle 1: si ya estoy en el destino, NO redirijo.
        $here = ml_current_url();
        if (ml_urls_equal($here, $redirect)) {
            return;
        }

        // ⚠️ Anti-bucle 2: por defecto SOLO redirigimos cuando el token viene en QUERY
        // (primer clic). Si el token sólo está en COOKIE, no redirigimos (evita bucles).
        $allow_cookie_redirect = apply_filters('ml_router_trigger_on_cookie', false, $post, $token, $here, $redirect);
        if ($source === 'cookie' && !$allow_cookie_redirect) {
            return;
        }

        // ¿Agregar token al destino?
        $append_default = (isset($_GET['ml_append']) && $_GET['ml_append'] === '1');
        $append = apply_filters('ml_append_token_to_destination', $append_default, $post, $token, $redirect);
        if ($append) {
            $redirect = ml_add_query_arg_preserving($redirect, array(ml_token_param_name() => $token));
        } else {
            // Si no se añade, quitamos el token de la URL actual para romper cadenas de redirección
            // (opcional, vía filtro podrías decidir limpiar con wp_redirect al mismo "here" sin token).
        }

        // Permitir host externo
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
}
