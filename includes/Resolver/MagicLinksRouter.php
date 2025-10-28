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
        if (!$post)
            return;

        // Guarda cookie para mantener acceso
        $ttl = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30); // 30 días
        $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
        setcookie('mltk', $token, time() + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
        if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
            setcookie('mltk', $token, time() + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
        }

        // Si este request vino apuntando al Magic Link "público", envía a su redirect.
        $redirect = get_post_meta($post->ID, '_magic_redirect', true);
        if ($redirect) {
            $append = isset($_GET['ml_append']) && $_GET['ml_append'] === '1';
            if ($append) {
                $redirect = ml_add_query_arg_preserving($redirect, array('mltk' => $token));
            }
            // Si es externo, wp_safe_redirect necesitaría permitir el host.
            $dest_host = parse_url($redirect, PHP_URL_HOST);
            if ($dest_host) {
                add_filter('allowed_redirect_hosts', 'ml_allow_host_' . md5($dest_host));
                if (!function_exists('ml_allow_host_' . md5($dest_host))) {
                    eval ('function ml_allow_host_' . md5($dest_host) . '($hosts){ $hosts[] = "' . esc_js($dest_host) . '"; return array_unique($hosts); }');
                }
            }
            wp_safe_redirect($redirect);
            exit;
        }
    }
}
