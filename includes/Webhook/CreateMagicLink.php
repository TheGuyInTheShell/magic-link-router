<?php
if (!defined('ABSPATH'))
    exit;

class ML_Webhook_CreateMagicLink
{
    private $namespace = 'magic-links/v1';
    private $route = '/create';

    public function register()
    {
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    public function register_routes()
    {
        register_rest_route($this->namespace, $this->route, array(
            'methods' => 'POST',
            'callback' => array($this, 'handle_request'),
            'permission_callback' => array($this, 'validate_api_key'),
            'args' => array()
        ));
    }

    public function validate_api_key($request)
    {
        $enabled = get_option('ml_webhook_enabled', true);
        if (!$enabled) {
            return new WP_Error(
                'webhook_disabled',
                'El endpoint webhook está deshabilitado.',
                array('status' => 403)
            );
        }

        $api_key = $request->get_header('X-ML-Webhook-Key');
        if (empty($api_key)) {
            return new WP_Error(
                'missing_api_key',
                'Header X-ML-Webhook-Key requerido.',
                array('status' => 401)
            );
        }

        $stored_key = get_option('ml_webhook_api_key', '');
        if (empty($stored_key)) {
            return new WP_Error(
                'api_key_not_configured',
                'API Key no configurada. Configúrala en Magic Links → Configuración Webhook.',
                array('status' => 500)
            );
        }

        if (!hash_equals($stored_key, $api_key)) {
            return new WP_Error(
                'invalid_api_key',
                'API Key inválida.',
                array('status' => 401)
            );
        }

        $valid = apply_filters('ml_webhook_api_key_valid', true, $api_key, $request);
        if (!$valid) {
            return new WP_Error(
                'api_key_rejected',
                'API Key rechazada por filtro custom.',
                array('status' => 401)
            );
        }

        return true;
    }

    public function handle_request($request)
    {
        $params = $request->get_json_params();

        if (empty($params)) {
            return new WP_Error(
                'invalid_json',
                'Payload JSON inválido o vacío.',
                array('status' => 400)
            );
        }

        $validation = $this->validate_payload($params);
        if (is_wp_error($validation)) {
            return $validation;
        }

        do_action('ml_webhook_before_create', $params, $request);

        $post_id = $this->create_magic_link($params);
        if (is_wp_error($post_id)) {
            return $post_id;
        }

        do_action('ml_webhook_magic_link_created', $post_id, $params, $request);

        $post = get_post($post_id);
        $response = $this->build_response($post);

        return new WP_REST_Response($response, 201);
    }

    private function validate_payload($data)
    {
        if (!isset($data['redirect_url']) || empty($data['redirect_url'])) {
            return new WP_Error(
                'missing_redirect_url',
                'Campo redirect_url requerido.',
                array('status' => 400)
            );
        }

        $redirect_url = isset($data['redirect_url']) ? $data['redirect_url'] : '';
        if (!filter_var($redirect_url, FILTER_VALIDATE_URL)) {
            return new WP_Error(
                'invalid_redirect_url',
                'URL de redirect inválida.',
                array('status' => 400)
            );
        }
        $redirect_url = esc_url_raw($redirect_url);

        if (isset($data['user_id']) && !empty($data['user_id'])) {
            $user_id = intval($data['user_id']);
            $user = get_user_by('id', $user_id);
            if (!$user) {
                return new WP_Error(
                    'invalid_user_id',
                    'Usuario con ID ' . $user_id . ' no existe.',
                    array('status' => 400)
                );
            }
        }

        if (isset($data['extras'])) {
            if (!is_array($data['extras'])) {
                return new WP_Error(
                    'invalid_extras',
                    'Campo extras debe ser un array.',
                    array('status' => 400)
                );
            }

            foreach ($data['extras'] as $index => $extra) {
                if (!is_array($extra) || !isset($extra['k']) || !isset($extra['v'])) {
                    return new WP_Error(
                        'invalid_extra_format',
                        'Extra en índice ' . $index . ' debe tener formato {"k": "clave", "v": "valor"}.',
                        array('status' => 400)
                    );
                }
            }
        }

        if (isset($data['valid_days']) && !empty($data['valid_days'])) {
            $days = intval($data['valid_days']);
            $min_days = intval(apply_filters('ml_expiration_min_days', 1));
            $max_days = intval(apply_filters('ml_expiration_max_days', 365));

            if ($days < $min_days || $days > $max_days) {
                return new WP_Error(
                    'invalid_valid_days',
                    'Campo valid_days debe estar entre ' . $min_days . ' y ' . $max_days . ' días.',
                    array('status' => 400)
                );
            }
        }

        return true;
    }

    private function create_magic_link($data)
    {
        $title = isset($data['title']) && !empty($data['title'])
            ? sanitize_text_field($data['title'])
            : 'Magic Link Webhook ' . current_time('Y-m-d H:i:s');

        $post_data = array(
            'post_title' => $title,
            'post_type' => 'magic_link',
            'post_status' => 'publish',
            'post_author' => isset($data['user_id']) ? intval($data['user_id']) : get_current_user_id()
        );

        $post_id = wp_insert_post($post_data, true);
        if (is_wp_error($post_id)) {
            return new WP_Error(
                'post_creation_failed',
                'Error al crear magic link: ' . $post_id->get_error_message(),
                array('status' => 500)
            );
        }

        if (isset($data['token']) && !empty($data['token'])) {
            $token = sanitize_text_field($data['token']);
            if (!ml_is_token_unique($token, $post_id)) {
                $token = ml_generate_unique_token(32, 8, $post_id);
            }
        } else {
            $token = ml_generate_unique_token(32, 8, $post_id);
        }
        update_post_meta($post_id, '_magic_token', $token);

        $redirect_url = esc_url_raw($data['redirect_url']);
        update_post_meta($post_id, '_magic_redirect', $redirect_url);

        $user_id = isset($data['user_id']) ? intval($data['user_id']) : get_current_user_id();
        update_post_meta($post_id, '_magic_user_id', $user_id);

        if (isset($data['extras']) && is_array($data['extras'])) {
            $extras_clean = array();
            foreach ($data['extras'] as $extra) {
                $k = sanitize_text_field($extra['k']);
                $v = sanitize_text_field($extra['v']);
                if ($k !== '' || $v !== '') {
                    $extras_clean[] = array('k' => $k, 'v' => $v);
                }
            }
            update_post_meta($post_id, '_magic_extras', $extras_clean);
        }

        $valid_days = isset($data['valid_days']) ? intval($data['valid_days']) : 0;
        if ($valid_days > 0) {
            $now = function_exists('ml_now') ? ml_now() : time();
            $exp_ts = $now + ($valid_days * DAY_IN_SECONDS);
            $exp_ts = apply_filters('ml_expiration_timestamp', $exp_ts, $post_id, $valid_days, $now);
            update_post_meta($post_id, '_magic_expires_at', intval($exp_ts));
        }

        return $post_id;
    }

    private function build_response($post)
    {
        $token = get_post_meta($post->ID, '_magic_token', true);
        $magic_url = function_exists('ml_build_token_url')
            ? ml_build_token_url($token, $post)
            : add_query_arg(array(ml_token_param_name() => $token), home_url('/'));

        $expires_at = get_post_meta($post->ID, '_magic_expires_at', true);
        $extras = get_post_meta($post->ID, '_magic_extras', true);
        $redirect = get_post_meta($post->ID, '_magic_redirect', true);

        return array(
            'success' => true,
            'data' => array(
                'post_id' => $post->ID,
                'token' => $token,
                'magic_url' => $magic_url,
                'redirect_url' => $redirect,
                'expires_at' => $expires_at ? intval($expires_at) : 0,
                'extras' => is_array($extras) ? $extras : array()
            )
        );
    }
}
