<?php
namespace MagicLinks\Resolver;

use MagicLinks\Admin\MagicLinksCPT;

if (!defined('ABSPATH'))
    exit;

final class MagicLinksRouter
{
    public function hook(): void
    {
        add_action('template_redirect', [$this, 'maybe_redirect']);
    }

    public function maybe_redirect(): void
    {
        // Acepta ffq_tk (nuevo) o ffq_token (compat)
        $raw_token = $_GET['ffq_tk'] ?? $_GET['ffq_token'] ?? null;
        if ($raw_token === null)
            return;

        $token = sanitize_text_field(wp_unslash((string) $raw_token));
        if ($token === '')
            return;

        $q = new \WP_Query([
            'post_type' => MagicLinksCPT::TYPE,
            'post_status' => 'publish',
            'meta_key' => MagicLinksCPT::META_TOKEN,
            'meta_value' => $token,
            'posts_per_page' => 1,
            'no_found_rows' => true,
            'fields' => 'ids',
        ]);
        $post_id = (int) ($q->posts[0] ?? 0);
        if (!$post_id)
            return;

        $base_url = (string) get_post_meta($post_id, MagicLinksCPT::META_REDIRECT, true);
        if ($base_url === '')
            return;

        // Cookie del token
        $cookie_name = apply_filters('magic/token_cookie_name', 'magic_tk');
        $cookie_life = (int) apply_filters('magic/token_cookie_lifetime', DAY_IN_SECONDS * 7);
        $cookie_path = apply_filters('magic/token_cookie_path', '/');
        $cookie_domain = apply_filters('magic/token_cookie_domain', '');
        $cookie_secure = is_ssl();
        $cookie_http = (bool) apply_filters('magic/token_cookie_httponly', false);
        $cookie_same = apply_filters('magic/token_cookie_samesite', 'Lax');

        if (!isset($_COOKIE[$cookie_name]) || $_COOKIE[$cookie_name] !== $token) {
            @setcookie($cookie_name, $token, [
                'expires' => time() + max(0, $cookie_life),
                'path' => (string) $cookie_path,
                'domain' => $cookie_domain ?: '',
                'secure' => (bool) $cookie_secure,
                'httponly' => (bool) $cookie_http,
                'samesite' => (string) $cookie_same
            ]);
            $_COOKIE[$cookie_name] = $token;
        }

        // Construcción destino (por defecto NO expone tk)
        $append_tk = (bool) apply_filters('magic/append_tk_to_destination', false);
        $destination_url = $append_tk ? add_query_arg('tk', rawurlencode($token), $base_url) : $base_url;

        $host = wp_parse_url($destination_url, PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', function ($hosts) use ($host) {
            if ($host && !in_array($host, (array) $hosts, true))
                $hosts[] = $host;
            return $hosts;
        });

        do_action('magic/redirect', $base_url, $token, $destination_url);

        wp_safe_redirect($destination_url, 302);
        exit;
    }
}
