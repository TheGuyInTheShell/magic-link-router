<?php
if (!defined('ABSPATH')) exit;

/**
 * Router + Bypass global de redirecciones + Fallback JSON para Fluent Forms en admin-ajax.
 *
 * BYPASS (todas las peticiones):
 *  - Si hay TOKEN (query o cookie) asociado a un Magic Link
 *  - Y el header HTTP_REFERER coincide con la URL objetivo (_magic_redirect)
 *  => NO realizar redirecciones.
 *
 * EXTRA (admin-ajax + FluentForms):
 *  - Si a pesar del BYPASS algún plugin intenta redirigir (wp_redirect),
 *    devolvemos directamente el JSON de éxito esperado por Fluent Forms
 *    para no romper el frontend (hide_form), aunque otro plugin haya cortado el flujo.
 */

class ML_MagicLinksRouter {

    public function hook() {
        // Bloqueadores globales (últimos en la cadena)
        add_filter('wp_redirect',         array($this, 'maybe_block_redirect'), PHP_INT_MAX, 2);
        add_filter('redirect_canonical',  array($this, 'maybe_block_canonical'), PHP_INT_MAX, 1);

        // Router normal sólo para front
        add_action('template_redirect', array($this, 'maybe_route'), 1);
    }

    /* ==============================
     *  BLOQUEO GLOBAL DE REDIRECTS
     * ============================== */

    public function maybe_block_redirect($location, $status) {
        $ctx = $this->bypass_context();

        // Fallback especial: si es admin-ajax + FluentForms y aplica bypass,
        // devolvemos el JSON esperado por FF y cortamos.
        if ($ctx['ok'] && $this->is_admin_ajax() && $this->is_fluentforms_ajax()) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=UTF-8');
                header('X-ML-Bypass: 1; block=wp_redirect; ff=json-fallback');
                nocache_headers();
                status_header(200);
            }

            // JSON mínimo compatible con FF front-end
            $payload = array(
                'insert_id' => 0, // si FF no alcanzó a insertar, devolvemos 0
                'result'    => array(
                    'message' => '<p><span style="color: #000000">Cotización realizada con éxito.</span></p>',
                    'action'  => 'hide_form'
                ),
                'error'     => ''
            );

            // Salida consistente con FF: {"success":true,"data":{...}}
            echo wp_json_encode(array(
                'success' => true,
                'data'    => $payload
            ));
            exit;
        }

        if ($ctx['ok']) {
            if (!headers_sent()) header('X-ML-Bypass: 1; block=wp_redirect');
            return false; // corta la redirección
        }

        return $location;
    }

    public function maybe_block_canonical($redirect_url) {
        $ctx = $this->bypass_context();
        if ($ctx['ok']) {
            if (!headers_sent()) header('X-ML-Bypass: 1; block=redirect_canonical');
            return false;
        }
        return $redirect_url;
    }

    /**
     * Determina si aplica BYPASS en ESTA request.
     *  - token presente (query o cookie)
     *  - post magic_link existe
     *  - redirect definido
     *  - REFERER coincide con redirect (host+path)
     *
     * @return array{ok:bool, token:string, post:WP_Post|false, redirect:string, referer:string}
     */
    private function bypass_context() {
        $out = array('ok' => false, 'token' => '', 'post' => false, 'redirect' => '', 'referer' => '');

        $param = has_filter('ml_token_param') ? apply_filters('ml_token_param', 'mltk') : 'mltk';

        // Token (query o cookie)
        $token = '';
        if (isset($_GET[$param]) && $_GET[$param] !== '') {
            $token = sanitize_text_field($_GET[$param]);
        } elseif (isset($_COOKIE[$param]) && $_COOKIE[$param] !== '') {
            $token = sanitize_text_field($_COOKIE[$param]);
        }
        if ($token === '') return $out;
        $out['token'] = $token;

        // Post magic_link
        $post = $this->find_magic_link_by_token($token);
        if (!$post) return $out;
        $out['post'] = $post;

        // Redirect del magic_link
        $redirect = get_post_meta($post->ID, '_magic_redirect', true);
        if (empty($redirect)) return $out;
        $out['redirect'] = $redirect;

        // Referer
        $referer = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '';
        if (empty($referer)) return $out;
        $out['referer'] = $referer;

        // Coincidencia (host+path), ignorando query
        if (!$this->urls_equal_ignore_query($referer, $redirect)) return $out;

        // (Opcional) permiso final
        $allow = apply_filters('ml_bypass_allow_on_referer_match', true, $post, $token, $referer, $redirect);
        if (!$allow) return $out;

        // (Opcional) setear cookie del token al detectar bypass
        if (apply_filters('ml_should_set_cookie_on_bypass', true, $post, $token)) {
            $ttl   = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30, $post, $token);
            $path  = defined('COOKIEPATH') ? COOKIEPATH : '/';
            $now   = function_exists('ml_now') ? ml_now() : time();
            setcookie($param, $token, $now + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
            if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
                setcookie($param, $token, $now + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
            }
            do_action('ml_after_cookie_set', $post, $token, $ttl);
        }

        $out['ok'] = true;
        return $out;
    }

    /* ==============
     *  ROUTER FRONT
     * ============== */

    public function maybe_route() {
        if (is_admin()) return; // admin-ajax cubierto por filtros

        $ctx = $this->bypass_context();
        if ($ctx['ok']) {
            if (!headers_sent()) header('X-ML-Bypass: 1; router=skip');
            return;
        }

        $param = has_filter('ml_token_param') ? apply_filters('ml_token_param', 'mltk') : 'mltk';
        $token = '';
        if (isset($_GET[$param]) && $_GET[$param] !== '') {
            $token = sanitize_text_field($_GET[$param]);
        } elseif (isset($_COOKIE[$param]) && $_COOKIE[$param] !== '') {
            $token = sanitize_text_field($_COOKIE[$param]);
        }
        if ($token === '') return;

        $post = $this->find_magic_link_by_token($token);
        if (!$post) {
            do_action('ml_on_unauthorized', $token);
            return;
        }

        $now = function_exists('ml_now') ? ml_now() : time();
        $exp = get_post_meta($post->ID, '_magic_expires_at', true);
        $exp = $exp ? (int)$exp : 0;
        $is_valid = $exp ? ($now < $exp) : true;
        $is_valid = apply_filters('ml_route_is_valid', $is_valid, $post, $token, $now, $exp);

        if (!$is_valid) {
            do_action('ml_on_expired', $post, $token, $now, $exp);
            if (apply_filters('ml_clear_cookie_on_expired', true, $post, $token)) {
                $this->delete_token_cookie($param);
                $this->delete_token_cookie($param);
            }
            $expired_redirect = apply_filters('ml_redirect_when_expired', '', $post, $token, $now, $exp);
            if (!empty($expired_redirect)) {
                wp_safe_redirect($expired_redirect);
                exit;
            }
            return;
        }

        // Set cookie si procede
        // Set cookie si procede
        if (apply_filters('ml_should_set_cookie', true, $post, $token)) {
            $ttl  = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30, $post, $token);
            $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
            setcookie($param, $token, $now + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
            if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
                setcookie($param, $token, $now + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
            }
            do_action('ml_after_cookie_set', $post, $token, $ttl);
        }

        // Destino
        // Destino
        $redirect = get_post_meta($post->ID, '_magic_redirect', true);
        $redirect = apply_filters('ml_redirect_url', $redirect, $post, $token);
        if (empty($redirect)) {
            do_action('ml_no_redirect_defined', $post, $token);
            return;
        }

        // Anti-bucle: si ya estoy en el destino, no redirijo
        $here = $this->current_url();
        if ($this->urls_equal_ignore_query($here, $redirect)) {
        // Anti-bucle: si ya estoy en el destino, no redirijo
        $here = $this->current_url();
        if ($this->urls_equal_ignore_query($here, $redirect)) {
            return;
        }

        // Por defecto, sólo redirige si el token vino por QUERY (primer clic)
        $source = (isset($_GET[$param]) && $_GET[$param] !== '') ? 'query' : 'cookie';
        // Por defecto, sólo redirige si el token vino por QUERY (primer clic)
        $source = (isset($_GET[$param]) && $_GET[$param] !== '') ? 'query' : 'cookie';
        $allow_cookie_redirect = apply_filters('ml_router_trigger_on_cookie', false, $post, $token, $here, $redirect);
        if ($source === 'cookie' && !$allow_cookie_redirect) {
            return;
        }

        // ¿Añadir token al destino?
        // ¿Añadir token al destino?
        $append_default = (isset($_GET['ml_append']) && $_GET['ml_append'] === '1');
        $append = apply_filters('ml_append_token_to_destination', $append_default, $post, $token, $redirect);
        if ($append) {
            $redirect = $this->add_query_arg_preserving($redirect, array($param => $token));
            $redirect = $this->add_query_arg_preserving($redirect, array($param => $token));
        }

        // Permitir host externo
        $dest_host = parse_url($this->abs_url($redirect), PHP_URL_HOST);
        $dest_host = parse_url($this->abs_url($redirect), PHP_URL_HOST);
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

    /* ============
     *  HELPERS
     * ============ */

    private function is_admin_ajax() {
        // admin-ajax.php o DOING_AJAX
        if (defined('DOING_AJAX') && DOING_AJAX) return true;
        $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        return (strpos($uri, '/wp-admin/admin-ajax.php') !== false);
    }

    private function is_fluentforms_ajax() {
        $action = isset($_REQUEST['action']) ? sanitize_key($_REQUEST['action']) : '';
        if ($action === '') return false;
        // Acciones típicas de FF (ajusta si usas otras)
        $ff_actions = array(
            'fluentform_submit',
            'fluentform_upload_file',
            'fluentform_delete_file',
            'fluentform_async_validation',
            'fluentform_public_api',
        );
        if (in_array($action, $ff_actions, true)) return true;
        // o cualquier acción que empiece con 'fluentform_'
        return (strpos($action, 'fluentform_') === 0);
    }

    private function find_magic_link_by_token($token) {
        $posts = get_posts(array(
            'post_type'        => 'magic_link',
            'post_status'      => array('publish','draft','pending','private'),
            'meta_key'         => '_magic_token',
            'meta_value'       => $token,
            'numberposts'      => 1,
            'fields'           => 'all',
            'no_found_rows'    => true,
            'suppress_filters' => true,
        ));
        return $posts ? $posts[0] : false;
    }

    private function current_url() {
        $scheme = is_ssl() ? 'https://' : 'http://';
        $host   = isset($_SERVER['HTTP_HOST'])   ? $_SERVER['HTTP_HOST']   : '';
        $uri    = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        return $scheme . $host . $uri;
    }

    private function abs_url($url) {
        $p = wp_parse_url($url);
        if (empty($p['scheme']) && !empty($p['path'])) {
            if (substr($p['path'], 0, 1) === '/') {
                return home_url($p['path']);
            }
            return trailingslashit(home_url('/')) . ltrim($p['path'], '/');
        }
        return $url;
    }

    private function urls_equal_ignore_query($a, $b) {
        $a = $this->abs_url($a);
        $b = $this->abs_url($b);

        $pa = wp_parse_url($a);
        $pb = wp_parse_url($b);

        $ha = isset($pa['host']) ? strtolower($pa['host']) : '';
        $hb = isset($pb['host']) ? strtolower($pb['host']) : '';

        $pa_path = isset($pa['path']) ? rtrim($pa['path'], '/') : '';
        $pb_path = isset($pb['path']) ? rtrim($pb['path'], '/') : '';

        return ($ha === $hb) && ($pa_path === $pb_path);
    }

    private function add_query_arg_preserving($url, $args) {
        $parts = wp_parse_url($url);
        $query = array();
        if (isset($parts['query'])) parse_str($parts['query'], $query);
        foreach ((array) $args as $k => $v) $query[$k] = $v;

        $base = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '')
              . (isset($parts['host'])   ? $parts['host']           : '')
              . (isset($parts['path'])   ? $parts['path']           : '');
        $q = http_build_query($query);
        if (!empty($q)) $base .= '?' . $q;
        if (isset($parts['fragment'])) $base .= '#' . $parts['fragment'];
        return $base;
    }

    private function delete_token_cookie($param) {
        $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
        $past = time() - DAY_IN_SECONDS;
        setcookie($param, '', $past, $path, COOKIE_DOMAIN, is_ssl(), true);
        if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
            setcookie($param, '', $past, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
        }
    }
}

/* Auto-hook seguro */
if ( ! isset($GLOBALS['ml_magiclinks_router']) || ! ($GLOBALS['ml_magiclinks_router'] instanceof ML_MagicLinksRouter) ) {
    $GLOBALS['ml_magiclinks_router'] = new ML_MagicLinksRouter();
    $GLOBALS['ml_magiclinks_router']->hook();
}
