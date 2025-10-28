<?php
if (!defined('ABSPATH'))
    exit;

/**
 * Helpers sin namespaces. Prefijo ml_*
 * (sección previa intacta… aquí van las funciones nuevas y utilidades relacionadas a token/url)
 */

/** Nombre del parámetro de token (coherente con el router y el shortcode) */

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


function ml_token_param_name()
{
    return apply_filters('ml_token_param', 'mltk');
}

/** Genera un token aleatorio (hex) y permite ajustarlo por filtro */
function ml_generate_token($length = 32)
{
    // Asegura al menos 16 bytes para entropía
    $bytes_len = max(16, (int) ceil($length / 2));
    try {
        $bytes = random_bytes($bytes_len);
    } catch (Exception $e) {
        // Fallback
        $bytes = openssl_random_pseudo_bytes($bytes_len);
        if (!$bytes) {
            $bytes = wp_generate_password($bytes_len, true, true);
        }
    }
    $token = bin2hex($bytes);         // 2 chars por byte
    if (strlen($token) > $length) {
        $token = substr($token, 0, $length);
    }
    return apply_filters('ml_generated_token', $token, $length);
}

/** Verifica si un token es único (entre los posts de tipo magic_link) */
function ml_is_token_unique($token, $exclude_post_id = 0)
{
    global $wpdb;
    $meta_key = '_magic_token';

    $sql = $wpdb->prepare(
        "SELECT pm.post_id
         FROM {$wpdb->postmeta} pm
         INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         WHERE pm.meta_key = %s
           AND pm.meta_value = %s
           AND p.post_type = %s
           AND p.post_status IN ('publish','draft','pending','private')",
        $meta_key,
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

/** Genera un token único intentando varias veces si hay colisión */
function ml_generate_unique_token($length = 32, $max_tries = 8, $exclude_post_id = 0)
{
    $tries = max(1, (int) $max_tries);
    for ($i = 0; $i < $tries; $i++) {
        $t = ml_generate_token($length);
        if (ml_is_token_unique($t, $exclude_post_id))
            return $t;
    }
    // Último recurso: añade sufijo aleatorio corto
    $t = ml_generate_token($length - 4) . wp_generate_password(4, false, false);
    return $t;
}

/** URL base para previsualización (home por defecto, filtrable) */
function ml_preview_base_url($post = null)
{
    $base = home_url('/');
    return apply_filters('ml_preview_base_url', $base, $post);
}

/** Construye la URL pública con el token como query */
function ml_build_token_url($token, $post = null)
{
    $base = ml_preview_base_url($post);
    $param = ml_token_param_name();
    // Usa add_query_arg para respetar enlaces ya con query
    return add_query_arg(array($param => $token), $base);
}

/** El resto de helpers previos… (ml_now, ml_current_url, ml_detect_request_token, etc.) */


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


// ⬇️ Pega estas funciones al final de este archivo (o donde tengas los helpers).
// Usan comprobaciones para no redeclarar si ya existen en tu copia.

if (!function_exists('ml_strip_query_params')) {
    /**
     * Quita parámetros específicos de una URL y la reconstruye (para comparar).
     */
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

        if (!empty($query)) {
            // Mantén el orden estable de los parámetros
            $base .= '?' . http_build_query($query);
        }

        if (!empty($p['fragment'])) {
            $base .= '#' . $p['fragment'];
        }

        return $base;
    }
}

if (!function_exists('ml_parse_url_parts')) {
    /**
     * Normaliza partes esenciales de una URL (para comparar).
     */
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
    /**
     * Compara dos URLs ignorando ciertos parámetros (por defecto el del token).
     * Devuelve true si host+path son iguales (scheme-insensitive).
     *
     * @param string      $a
     * @param string      $b
     * @param array|null  $ignore_params  Parámetros a ignorar; null = usa el de token.
     * @return bool
     */
    function ml_urls_equal($a, $b, $ignore_params = null)
    {
        if ($ignore_params === null) {
            $ignore_params = array(
                function_exists('ml_token_param_name') ? ml_token_param_name() : 'mltk'
            );
        }

        $a2 = ml_strip_query_params($a, $ignore_params);
        $b2 = ml_strip_query_params($b, $ignore_params);

        $pa = ml_parse_url_parts($a2);
        $pb = ml_parse_url_parts($b2);

        return ($pa['host'] === $pb['host']) && ($pa['path'] === $pb['path']);
    }
}

if (!function_exists('ml_detect_token_and_source')) {
    /**
     * Detecta el token y su origen.
     * @return array [string $token, string $source]  $source = 'query' | 'cookie' | ''
     */
    function ml_detect_token_and_source()
    {
        $param = function_exists('ml_token_param_name') ? ml_token_param_name() : 'mltk';

        if (isset($_GET[$param])) {
            return array(sanitize_text_field($_GET[$param]), 'query');
        }
        if (isset($_COOKIE[$param])) {
            return array(sanitize_text_field($_COOKIE[$param]), 'cookie');
        }
        return array('', '');
    }
}





