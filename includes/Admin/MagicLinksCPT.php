<?php
if (!defined('ABSPATH'))
    exit;

class ML_Admin_MagicLinksCPT
{

    public function register()
    {
        $labels = array(
            'name' => _x('Magic Links', 'post type general name', 'magic-links'),
            'singular_name' => _x('Magic Link', 'post type singular name', 'magic-links'),
            'menu_name' => _x('Magic Links', 'admin menu', 'magic-links'),
            'name_admin_bar' => _x('Magic Link', 'add new on admin bar', 'magic-links'),
            'add_new' => _x('Añadir nuevo', 'magic_link', 'magic-links'),
            'add_new_item' => __('Añadir Magic Link', 'magic-links'),
            'new_item' => __('Nuevo Magic Link', 'magic-links'),
            'edit_item' => __('Editar Magic Link', 'magic-links'),
            'view_item' => __('Ver Magic Link', 'magic-links'),
            'all_items' => __('Todos los Magic Links', 'magic-links'),
            'search_items' => __('Buscar Magic Links', 'magic-links'),
            'not_found' => __('No encontrado.', 'magic-links'),
            'not_found_in_trash' => __('No encontrado en la papelera.', 'magic-links'),
        );

        $args = array(
            'labels' => $labels,
            'public' => false,
            'exclude_from_search' => true,
            'publicly_queryable' => false,
            'show_ui' => true,
            'show_in_menu' => true,
            'show_in_admin_bar' => true,
            'show_in_nav_menus' => false,
            'show_in_rest' => true,      // déjalo en true si usas Gutenberg/REST
            'menu_position' => 25,
            'menu_icon' => 'dashicons-admin-links',
            'hierarchical' => false,
            'supports' => array('title'),
            'has_archive' => false,
            'map_meta_cap' => true,
            'capability_type' => 'post'
        );

        register_post_type('magic_link', $args);

        // Metaboxes simples (token, usuario, redirect, payload)
        add_action('add_meta_boxes', array($this, 'add_meta_boxes'));
        add_action('save_post_magic_link', array($this, 'save_meta'), 10, 2);

        // Columnas personalizadas en listado
        add_filter('manage_magic_link_posts_columns', array($this, 'columns'));
        add_action('manage_magic_link_posts_custom_column', array($this, 'column_content'), 10, 2);
    }

    public function add_meta_boxes()
    {
        add_meta_box('ml_meta', __('Datos del Magic Link', 'magic-links'), array($this, 'render_meta'), 'magic_link', 'normal', 'default');
    }

    public function render_meta($post)
    {
        wp_nonce_field('ml_meta_nonce', 'ml_meta_nonce');
        $token = get_post_meta($post->ID, '_magic_token', true);
        $user_id = get_post_meta($post->ID, '_magic_user_id', true);
        $redirect = get_post_meta($post->ID, '_magic_redirect', true);
        $payload = get_post_meta($post->ID, '_magic_payload', true);

        echo '<p><label><strong>Token:</strong><br><input type="text" name="ml_token" value="' . esc_attr($token) . '" class="widefat"></label></p>';
        echo '<p><label><strong>User ID (opcional):</strong><br><input type="number" name="ml_user_id" value="' . esc_attr($user_id) . '" class="widefat"></label></p>';
        echo '<p><label><strong>Redirect URL:</strong><br><input type="text" name="ml_redirect" value="' . esc_attr($redirect) . '" class="widefat" placeholder="https://..."></label></p>';
        echo '<p><label><strong>Payload (JSON opcional):</strong><br><textarea name="ml_payload" class="widefat" rows="5">' . esc_textarea($payload) . '</textarea></label></p>';
    }

    public function save_meta($post_id, $post)
    {
        if (!isset($_POST['ml_meta_nonce']) || !wp_verify_nonce($_POST['ml_meta_nonce'], 'ml_meta_nonce'))
            return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            return;
        if (!current_user_can('edit_post', $post_id))
            return;

        $token = isset($_POST['ml_token']) ? sanitize_text_field($_POST['ml_token']) : '';
        $user_id = isset($_POST['ml_user_id']) ? intval($_POST['ml_user_id']) : '';
        $redirect = isset($_POST['ml_redirect']) ? esc_url_raw($_POST['ml_redirect']) : '';
        $payload = isset($_POST['ml_payload']) ? wp_kses_post($_POST['ml_payload']) : '';

        update_post_meta($post_id, '_magic_token', $token);
        update_post_meta($post_id, '_magic_user_id', $user_id);
        update_post_meta($post_id, '_magic_redirect', $redirect);
        update_post_meta($post_id, '_magic_payload', $payload);
    }

    public function columns($cols)
    {
        $cols['ml_token'] = __('Token', 'magic-links');
        $cols['ml_redirect'] = __('Redirect', 'magic-links');
        $cols['ml_user'] = __('User ID', 'magic-links');
        return $cols;
    }

    public function column_content($col, $post_id)
    {
        if ($col === 'ml_token') {
            echo esc_html(get_post_meta($post_id, '_magic_token', true));
        } elseif ($col === 'ml_redirect') {
            $u = get_post_meta($post_id, '_magic_redirect', true);
            echo $u ? '<a href="' . esc_url($u) . '" target="_blank" rel="noopener">' . esc_html($u) . '</a>' : '—';
        } elseif ($col === 'ml_user') {
            $uid = get_post_meta($post_id, '_magic_user_id', true);
            echo $uid ? intval($uid) : '—';
        }
    }
}
