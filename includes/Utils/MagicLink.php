<?php
if (!defined('ABSPATH'))
    exit;

/**
 * Helpers sin namespaces. Prefijo ml_*
 * Archivo ordenado y sin duplicados.
 *
 * Secciones:
 *  1) Tiempo
 *  2) Token: nombre de parámetro y generación
 *  3) URL helpers
 *  4) Detección de token (query/cookie) + cookies
 *  5) Previsualización (link público)
 *  6) Búsqueda CPT / Expiración
 *  7) Accesos (can_access / require_access)
 *  8) AJAX util
 */

/*======================================
=            1) TIEMPO (now)           =
======================================*/

if (!function_exists('ml_now')) {
    function ml_now()
    {
        $now = time();
        return apply_filters('ml_now', $now);
    }
}


/*===========================================================
= 2) TOKEN: nombre de parámetro y utilidades de generación  =
===========================================================*/

if (!function_exists('ml_token_param_name')) {
    /** Nombre del parámetro del token en la URL/cookie (por defecto: mltk) */
    function ml_token_param_name()
    {
        return apply_filters('ml_token_param', 'mltk');
    }
}

if (!function_exists('ml_generate_token')) {
    /** Genera un token aleatorio HEX (32 chars por defecto) */
    function ml_generate_token($length = 32)
    {
        $bytes_len = max(16, (int) ceil($length / 2));
        try {
            $bytes = random_bytes($bytes_len);
        } catch (Exception $e) {
            $bytes = function_exists('openssl_random_pseudo_bytes')
                ? openssl_random_pseudo_bytes($bytes_len)
                : wp_generate_password($bytes_len, true, true);
        }
        $token = bin2hex($bytes);
        if (strlen($token) > $length)
            $token = substr($token, 0, $length);
        return apply_filters('ml_generated_token', $token, $length);
    }
}

if (!function_exists('ml_is_token_unique')) {
    /** Verifica si un token es único dentro de los posts magic_link */
    function ml_is_token_unique($token, $exclude_post_id = 0)
    {
        global $wpdb;
        $sql = $wpdb->prepare(
            "SELECT pm.post_id
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s
               AND pm.meta_value = %s
               AND p.post_type = %s
               AND p.post_status IN ('publish','draft','pending','private')",
            '_magic_token',
            $token,
            'magic_link'
        );
        $found = $wpdb->get_col($sql);
        if (empty($found))
            return true;
        if ($exclude_post_id && count($found) === 1 && (int) $found[0] === (int) $exclude_post_id)
            return true;
        return false;
    }
}

if (!function_exists('ml_generate_unique_token')) {
    /** Genera un token único reintentando hasta $max_tries */
    function ml_generate_unique_token($length = 32, $max_tries = 8, $exclude_post_id = 0)
    {
        $tries = max(1, (int) $max_tries);
        for ($i = 0; $i < $tries; $i++) {
            $t = ml_generate_token($length);
            if (ml_is_token_unique($t, $exclude_post_id))
                return $t;
        }
        // Último recurso
        return ml_generate_token($length - 4) . wp_generate_password(4, false, false);
    }
}


/*=============================
=         3) URL HELPERS      =
=============================*/

if (!function_exists('ml_current_url')) {
    /** URL actual (incluye query) */
    function ml_current_url()
    {
        $scheme = is_ssl() ? 'https://' : 'http://';
        $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
        $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        return $scheme . $host . $uri;
    }
}

if (!function_exists('ml_normalize_url')) {
    function ml_normalize_url($url)
    {
        $url = trim($url);
        if ($url === '')
            return '';
        return $url;
    }
}

if (!function_exists('ml_strip_query_params')) {
    /** Quita parámetros específicos de una URL y la reconstruye */
    function ml_strip_query_params($url, $params = array())
    {
        if (!is_array($params))
            $params = array($params);
        $p = wp_parse_url($url);
        $query = array();

        if (!empty($p['query'])) {
            parse_str($p['query'], $query);
            foreach ($params as $rm) {
                if (isset($query[$rm]))
                    unset($query[$rm]);
            }
        }

        $base = '';
        if (!empty($p['scheme']))
            $base .= $p['scheme'] . '://';
        if (!empty($p['host']))
            $base .= $p['host'];
        if (!empty($p['path']))
            $base .= rtrim($p['path'], '/');
        if (!empty($query))
            $base .= '?' . http_build_query($query);
        if (!empty($p['fragment']))
            $base .= '#' . $p['fragment'];

        return $base;
    }
}

if (!function_exists('ml_parse_url_parts')) {
    /** Partes normalizadas para comparar URLs */
    function ml_parse_url_parts($url)
    {
        $p = wp_parse_url($url);
        return array(
            'scheme' => isset($p['scheme']) ? strtolower($p['scheme']) : '',
            'host' => isset($p['host']) ? strtolower($p['host']) : '',
            'path' => isset($p['path']) ? rtrim($p['path'], '/') : '',
        );
    }
}

if (!function_exists('ml_urls_equal')) {
    /** Compara dos URLs ignorando parámetros (por defecto, el del token) */
    function ml_urls_equal($a, $b, $ignore_params = null)
    {
        if ($ignore_params === null) {
            $ignore_params = array(ml_token_param_name());
        }
        $a2 = ml_strip_query_params($a, $ignore_params);
        $b2 = ml_strip_query_params($b, $ignore_params);
        $pa = ml_parse_url_parts($a2);
        $pb = ml_parse_url_parts($b2);
        return ($pa['host'] === $pb['host']) && ($pa['path'] === $pb['path']);
    }
}

if (!function_exists('ml_add_query_arg_preserving')) {
    /** Añade query args a una URL sin perder los existentes */
    function ml_add_query_arg_preserving($url, $args)
    {
        $parts = wp_parse_url($url);
        $query = array();

        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        foreach ((array) $args as $k => $v) {
            $query[$k] = $v;
        }

        $base = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '')
            . (isset($parts['host']) ? $parts['host'] : '')
            . (isset($parts['path']) ? $parts['path'] : '');

        $q = http_build_query($query);
        if (!empty($q))
            $base .= '?' . $q;
        if (isset($parts['fragment']))
            $base .= '#' . $parts['fragment'];

        return $base;
    }
}


/*===================================================================
= 4) DETECCIÓN DE TOKEN (query/cookie) Y MANEJO DE COOKIES DEL TOKEN =
===================================================================*/

if (!function_exists('ml_detect_token_and_source')) {
    /**
     * Devuelve [token, source]; source = 'query' | 'cookie' | ''
     */
    function ml_detect_token_and_source()
    {
        $param = ml_token_param_name();
        if (isset($_GET[$param]))
            return array(sanitize_text_field($_GET[$param]), 'query');
        if (isset($_COOKIE[$param]))
            return array(sanitize_text_field($_COOKIE[$param]), 'cookie');
        return array('', '');
    }
}

if (!function_exists('ml_detect_request_token')) {
    /** Sólo el token (de query o cookie) */
    function ml_detect_request_token()
    {
        list($t, ) = ml_detect_token_and_source();
        return $t;
    }
}

if (!function_exists('ml_delete_token_cookie')) {
    /** Borra la cookie del token */
    function ml_delete_token_cookie()
    {
        $param = ml_token_param_name();
        $path = defined('COOKIEPATH') ? COOKIEPATH : '/';
        $past = time() - DAY_IN_SECONDS;

        setcookie($param, '', $past, $path, COOKIE_DOMAIN, is_ssl(), true);
        if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
            setcookie($param, '', $past, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
        }
    }
}


/*==================================================
= 5) PREVISUALIZACIÓN (link público con el token)  =
==================================================*/

if (!function_exists('ml_preview_base_url')) {
    /** Base para construir el link público (por defecto home_url('/')) */
    function ml_preview_base_url($post = null)
    {
        return apply_filters('ml_preview_base_url', home_url('/'), $post);
    }
}

if (!function_exists('ml_build_token_url')) {
    /** Construye la URL pública con ?{param}=TOKEN sobre la base */
    function ml_build_token_url($token, $post = null)
    {
        return add_query_arg(array(ml_token_param_name() => $token), ml_preview_base_url($post));
    }
}


/*==============================================
= 6) BÚSQUEDA CPT MAGIC LINK / EXPIRACIÓN       =
==============================================*/

if (!function_exists('ml_find_magic_link_by_token')) {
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

        if ($q->have_posts())
            return $q->posts[0];
        return false;
    }
}

if (!function_exists('ml_get_expiration')) {
    function ml_get_expiration($post_id)
    {
        $exp = get_post_meta($post_id, '_magic_expires_at', true);
        return $exp ? intval($exp) : 0; // 0 = sin vencimiento
    }
}

if (!function_exists('ml_is_magic_link_expired')) {
    function ml_is_magic_link_expired($post_id)
    {
        $exp = ml_get_expiration($post_id);
        if (!$exp)
            return false;
        return (ml_now() >= $exp);
    }
}


/*=============================================
= 7) ACCESOS (can_access / require_access)    =
=============================================*/

if (!function_exists('ml_can_access')) {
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
}

if (!function_exists('ml_require_access')) {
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

        // Cookie del token (si procede)
        if (apply_filters('ml_should_set_cookie', true, $post, $token)) {
            $ttl = apply_filters('ml_token_cookie_ttl', 60 * 60 * 24 * 30 /*30 días*/);
            $param = ml_token_param_name();
            $path = defined('COOKIEPATH') ? COOKIEPATH : '/';

            setcookie($param, $token, ml_now() + $ttl, $path, COOKIE_DOMAIN, is_ssl(), true);
            if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $path) {
                setcookie($param, $token, ml_now() + $ttl, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
            }
        }

        // Forzar estar en la URL de destino (si se pide)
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
}


/*==========================
=      8) AJAX UTIL        =
==========================*/

if (!function_exists('ml_is_ajax_request')) {
    /** True si es una request AJAX (admin-ajax o X-Requested-With) */
    function ml_is_ajax_request()
    {
        if (defined('DOING_AJAX') && DOING_AJAX)
            return true;
        if (
            !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
        ) {
            return true;
        }
        return false;
    }
}
