<?php
if (!defined('ABSPATH'))
    exit;

class ML_MagicLinksRouter
{

    public function hook()
    {
        // 1) BYPASS PARA AJAX: se engancha muy temprano en init
        add_action('init', array($this, 'ajax_allow_if_referer_matches'), 0);

        // 2) Router normal (front templates)
        add_action('template_redirect', array($this, 'maybe_route'), 1);
    }

    /**
     * BYPASS de redirecciones en AJAX si hay token y el Referer == Redirect configurado.
     * - No redirige NADA.
     * - Opcionalmente setea cookie del token (filtrable).
     * - Evita canónicas y wp_redirect en esta request.
     */
    public function ajax_allow_if_referer_matches()
    {
        // Solo si habilitado
        $enabled = apply_filters('ml_ajax_bypass_enabled', true);
        if (!$enabled)
            return;

        if (!function_exists('ml_is_ajax_request') || !ml_is_ajax_request())
            return;

        // Detecta token y post de Magic Link
        if (!function_exists('ml_detect_token_and_source'))
            return;
        list($token, $source) = ml_detect_token_and_source();
        if ($token === '')
            return;

        if (!function_exists('ml_find_magic_link_by_token'))
            return;
        $post = ml_find_magic_link_by_token($token);
        if (!$post)
            return;

        $redirect = get_post_meta($post->ID, '_magic_redirect', true);
        if (empty($redirect))
            return;

        // Referer del AJAX (debe venir desde la página objetivo)
        $referer = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '';
        if (empty($referer))
            return;

        if (!function_exists('ml_urls_equal') || !ml_urls_equal($referer, $redirect)) {
            return; // si no coincide, no intervenimos
        }

        // (Opcional) setear cookie del token en AJAX
        $should_cookie = apply_filters('ml_should_set_cookie_on_ajax', true, $post, $token);
        if ($should_cookie) {
            $ttl = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30, $post, $token);
            $param = function_exists('ml_token_param_name') ? ml_token_param_name() : 'mltk';
            $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
            $now = function_exists('ml_now') ? ml_now() : time();

            setcookie($param, $token, $now + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
            if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
                setcookie($param, $token, $now + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
            }
            do_action('ml_after_cookie_set', $post, $token, $ttl);
        }

        // Bloquear redirecciones en esta request AJAX (para cortar el 302)
        if (apply_filters('ml_ajax_bypass_redirects', true, $post, $token, $referer, $redirect)) {
            add_filter('wp_redirect', array($this, 'ml_block_ajax_redirect'), 99, 2);
            add_filter('redirect_canonical', array($this, 'ml_disable_ajax_canonical'), 99, 1);
            // Señal útil para debug
            header('X-ML-Ajax-Bypass: 1');
        }
    }

    public function ml_block_ajax_redirect($location, $status)
    {
        // Devolver false cancela la redirección en WordPress
        return false;
    }

    public function ml_disable_ajax_canonical($redirect_url)
    {
        // Cancela redirección canónica
        return false;
    }

    public function maybe_route()
    {
        // Evita admin y AJAX
        if (is_admin())
            return;
        if (function_exists('ml_is_ajax_request') && ml_is_ajax_request())
            return;

        // Detecta token y fuente
        if (!function_exists('ml_detect_token_and_source'))
            return;
        list($token, $source) = ml_detect_token_and_source();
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
                if (function_exists('ml_delete_token_cookie'))
                    ml_delete_token_cookie();
            }
            $expired_redirect = apply_filters('ml_redirect_when_expired', '', $post, $token, $now, $exp);
            if (!empty($expired_redirect)) {
                wp_safe_redirect($expired_redirect);
                exit;
            }
            return;
        }

        // Cookie si procede
        if (apply_filters('ml_should_set_cookie', true, $post, $token)) {
            $ttl = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30, $post, $token);
            $param = function_exists('ml_token_param_name') ? ml_token_param_name() : 'mltk';
            $path = defined('COOKIEPATH') ? COOKIEPATH : '/';

            setcookie($param, $token, $now + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
            if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
                setcookie($param, $token, $now + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
            }
            do_action('ml_after_cookie_set', $post, $token, $ttl);
        }

        // Destino
        $redirect = get_post_meta($post->ID, '_magic_redirect', true);
        $redirect = apply_filters('ml_redirect_url', $redirect, $post, $token);
        if (empty($redirect)) {
            do_action('ml_no_redirect_defined', $post, $token);
            return;
        }

        // Anti-bucle: si ya estoy en el destino, no redirijo
        $here = function_exists('ml_current_url') ? ml_current_url() : '';
        if ($here && function_exists('ml_urls_equal') && ml_urls_equal($here, $redirect)) {
            return;
        }

        // Por defecto, sólo redirige si vino por QUERY (primer clic)
        $allow_cookie_redirect = apply_filters('ml_router_trigger_on_cookie', false, $post, $token, $here, $redirect);
        if ($source === 'cookie' && !$allow_cookie_redirect) {
            return;
        }

        // ¿Añadir token al destino?
        $append_default = (isset($_GET['ml_append']) && $_GET['ml_append'] === '1');
        $append = apply_filters('ml_append_token_to_destination', $append_default, $post, $token, $redirect);
        if ($append && function_exists('ml_add_query_arg_preserving')) {
            $redirect = ml_add_query_arg_preserving($redirect, array(ml_token_param_name() => $token));
        }

        // Host externo permitido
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
