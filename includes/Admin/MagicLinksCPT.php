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
            'show_in_rest' => true,
            'menu_position' => 25,
            'menu_icon' => 'dashicons-admin-links',
            'hierarchical' => false,
            'supports' => array('title'),
            'has_archive' => false,
            'map_meta_cap' => true,
            'capability_type' => 'post'
        );

        register_post_type('magic_link', $args);

        // Metaboxes y guardado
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
        $exp_ts = function_exists('ml_get_expiration') ? ml_get_expiration($post->ID) : 0;

        // === LÍMITES VIGENCIA (días) ===
        $min_days = intval(apply_filters('ml_expiration_min_days', 1));
        $max_days = intval(apply_filters('ml_expiration_max_days', 365));
        $def_days = intval(apply_filters('ml_expiration_default_days', 30));

        // === SELECTOR DE USUARIO (Editor -> su usuario; Admin -> todos) ===
        $current_uid = get_current_user_id();
        $is_admin = current_user_can('manage_options'); // admins típicamente tienen esta cap
        $selected_uid = $user_id ? intval($user_id) : $current_uid;

        echo '<p><label><strong>Token:</strong><br><input type="text" name="ml_token" value="' . esc_attr($token) . '" class="widefat"></label></p>';

        echo '<p><label><strong>Usuario asignado</strong><br>';
        if ($is_admin) {
            // Admin: lista de todos los usuarios (puedes filtrar los args)
            $user_args = apply_filters('ml_user_selector_args', array(
                'orderby' => 'display_name',
                'order' => 'ASC',
                'fields' => array('ID', 'display_name', 'user_login')
            ));
            $users = get_users($user_args);
            echo '<select name="ml_user_id" class="widefat">';
            foreach ($users as $u) {
                $sel = selected($selected_uid, $u->ID, false);
                $label = $u->display_name ? $u->display_name : $u->user_login;
                echo '<option value="' . intval($u->ID) . '" ' . $sel . '>' . esc_html($label) . ' (ID ' . $u->ID . ')</option>';
            }
            echo '</select>';
            echo '<small>' . esc_html__('Como administrador, puedes asignar cualquier usuario.', 'magic-links') . '</small>';
        } else {
            // Editor (o rol no admin): sólo su usuario, y se envía oculto para guardado
            $u = get_user_by('id', $current_uid);
            $label = $u ? ($u->display_name ? $u->display_name : $u->user_login) : ('ID ' . $current_uid);
            echo '<select class="widefat" disabled="disabled"><option>' . esc_html($label) . ' (ID ' . intval($current_uid) . ')</option></select>';
            echo '<input type="hidden" name="ml_user_id" value="' . intval($current_uid) . '">';
            echo '<small>' . esc_html__('Como editor, el enlace se asignará a tu usuario automáticamente.', 'magic-links') . '</small>';
        }
        echo '</label></p>';

        echo '<p><label><strong>Redirect URL:</strong><br><input type="text" name="ml_redirect" value="' . esc_attr($redirect) . '" class="widefat" placeholder="https://..."></label></p>';

        // === DATOS EXTRAS (clave|valor) en tabla, mínimo 2 filas ===
        $extras = get_post_meta($post->ID, '_magic_extras', true);
        if (!is_array($extras))
            $extras = array();
        $min_rows = intval(apply_filters('ml_extras_min_rows', 2));
        if ($min_rows < 2)
            $min_rows = 2;

        // Normaliza estructura a array de arrays con keys 'k' y 'v'
        $norm = array();
        foreach ($extras as $row) {
            if (is_array($row)) {
                $k = isset($row['k']) ? $row['k'] : '';
                $v = isset($row['v']) ? $row['v'] : '';
            } elseif (is_string($row)) {
                // compat: si alguien guardó como string, ignora
                $k = '';
                $v = '';
            } else {
                $k = '';
                $v = '';
            }
            $norm[] = array('k' => $k, 'v' => $v);
        }
        while (count($norm) < $min_rows) {
            $norm[] = array('k' => '', 'v' => '');
        }

        echo '<hr>';
        echo '<p><strong>' . esc_html__('Datos extras', 'magic-links') . '</strong></p>';
        echo '<p>' . esc_html__('Añade pares clave/valor para asociar metadatos al Magic Link.', 'magic-links') . '</p>';

        echo '<table class="widefat striped" style="max-width:800px">';
        echo '<thead><tr><th style="width:35%">' . esc_html__('Clave', 'magic-links') . '</th><th>' . esc_html__('Valor', 'magic-links') . '</th><th style="width:80px">' . esc_html__('Acciones', 'magic-links') . '</th></tr></thead>';
        echo '<tbody id="ml-extras-body">';
        foreach ($norm as $row) {
            echo '<tr>';
            echo '<td><input type="text" name="ml_extra_key[]" value="' . esc_attr($row['k']) . '" class="widefat" placeholder="ej: plan, curso, nivel"></td>';
            echo '<td><input type="text" name="ml_extra_value[]" value="' . esc_attr($row['v']) . '" class="widefat" placeholder="ej: premium, API 653, avanzado"></td>';
            echo '<td><button type="button" class="button ml-remove-row">&times;</button></td>';
            echo '</tr>';
        }
        echo '</tbody>';
        echo '<tfoot><tr><td colspan="3"><button type="button" class="button button-secondary" id="ml-add-row">+ ' . esc_html__('Añadir fila', 'magic-links') . '</button></td></tr></tfoot>';
        echo '</table>';

        // === VENCIMIENTO (días) ===
        $current_days = '';
        if ($exp_ts) {
            $current_days = ceil(max(0, ($exp_ts - (function_exists('ml_now') ? ml_now() : time())) / DAY_IN_SECONDS));
        }
        echo '<hr>';
        echo '<p><strong>Vencimiento</strong></p>';
        echo '<p>Define la vigencia en días. <em>Mínimo ' . intval($min_days) . ' día(s), máximo ' . intval($max_days) . ' día(s)</em>.</p>';
        echo '<p><label><strong>Días de vigencia:</strong><br><input type="number" name="ml_valid_days" min="' . intval($min_days) . '" max="' . intval($max_days) . '" step="1" value="' . esc_attr($current_days ? $current_days : $def_days) . '" class="small-text"> <span>día(s)</span></label></p>';
        if ($exp_ts) {
            echo '<p>Vence el: <code>' . esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $exp_ts)) . '</code></p>';
        } else {
            echo '<p><em>No hay vencimiento establecido aún; se calculará al guardar.</em></p>';
        }

        // === JS mínimo para añadir/eliminar filas ===
        ?>
                <script>
                (function(){
                    var addBtn = document.getElementById('ml-add-row');
                    var tbody = document.getElementById('ml-extras-body');
                    if(addBtn && tbody){
                        addBtn.addEventListener('click', function(e){
                            e.preventDefault();
                            var tr = document.createElement('tr');
                            tr.innerHTML =
                                '<td><input type="text" name="ml_extra_key[]" value="" class="widefat" placeholder="ej: plan, curso, nivel"></td>' +
                                '<td><input type="text" name="ml_extra_value[]" value="" class="widefat" placeholder="ej: premium, API 653, avanzado"></td>' +
                                '<td><button type="button" class="button ml-remove-row">&times;</button></td>';
                            tbody.appendChild(tr);
                        });
                        tbody.addEventListener('click', function(e){
                            if(e.target && e.target.classList.contains('ml-remove-row')){
                                e.preventDefault();
                                var tr = e.target.closest('tr');
                                if(tr && tbody.children.length > <?php echo (int) $min_rows; ?>){
        tr.parentNode.removeChild(tr);
        }
        }
        });
        }
        })();
        </script>
        <style>
            #ml-extras-body td {
                vertical-align: middle;
            }

            .ml-remove-row {
                color: #b32d2e;
            }
        </style>
        <?php
    }

    public function save_meta($post_id, $post)
    {
        if (!isset($_POST['ml_meta_nonce']) || !wp_verify_nonce($_POST['ml_meta_nonce'], 'ml_meta_nonce'))
            return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            return;
        if (!current_user_can('edit_post', $post_id))
            return;

        // Token
        $token = isset($_POST['ml_token']) ? sanitize_text_field($_POST['ml_token']) : '';
        update_post_meta($post_id, '_magic_token', $token);

        // Redirect
        $redirect = isset($_POST['ml_redirect']) ? esc_url_raw($_POST['ml_redirect']) : '';
        update_post_meta($post_id, '_magic_redirect', $redirect);

        // Usuario asignado (si no es admin, forzar al actual)
        $is_admin = current_user_can('manage_options');
        $posted_uid = isset($_POST['ml_user_id']) ? intval($_POST['ml_user_id']) : 0;
        $chosen_uid = $is_admin ? $posted_uid : get_current_user_id();
        $chosen_uid = apply_filters('ml_force_user_id', $chosen_uid, $post_id, $is_admin, $posted_uid);
        update_post_meta($post_id, '_magic_user_id', intval($chosen_uid));

        // Datos extras (clave|valor)
        $keys = isset($_POST['ml_extra_key']) ? (array) $_POST['ml_extra_key'] : array();
        $vals = isset($_POST['ml_extra_value']) ? (array) $_POST['ml_extra_value'] : array();
        $extras_clean = array();
        $total = max(count($keys), count($vals));
        for ($i = 0; $i < $total; $i++) {
            $k = isset($keys[$i]) ? sanitize_text_field($keys[$i]) : '';
            $v = isset($vals[$i]) ? sanitize_text_field($vals[$i]) : '';
            if ($k === '' && $v === '')
                continue; // omitir filas vacías
            $extras_clean[] = array('k' => $k, 'v' => $v);
        }
        update_post_meta($post_id, '_magic_extras', $extras_clean);
        do_action('ml_extras_saved', $post_id, $extras_clean);

        // Vencimiento (días -> timestamp)
        $min_days = intval(apply_filters('ml_expiration_min_days', 1));
        $max_days = intval(apply_filters('ml_expiration_max_days', 365));
        $def_days = intval(apply_filters('ml_expiration_default_days', 30));

        $days = isset($_POST['ml_valid_days']) ? intval($_POST['ml_valid_days']) : $def_days;
        if ($days < $min_days)
            $days = $min_days;
        if ($days > $max_days)
            $days = $max_days;

        $now = function_exists('ml_now') ? ml_now() : time();
        $exp_ts = $now + ($days * DAY_IN_SECONDS);
        $exp_ts = apply_filters('ml_expiration_timestamp', $exp_ts, $post_id, $days, $now);
        update_post_meta($post_id, '_magic_expires_at', intval($exp_ts));
        do_action('ml_expiration_saved', $post_id, $exp_ts, $days);
    }

    public function columns($cols)
    {
        $cols['ml_token'] = __('Token', 'magic-links');
        $cols['ml_redirect'] = __('Redirect', 'magic-links');
        $cols['ml_user'] = __('Usuario', 'magic-links');
        $cols['ml_expires'] = __('Vence', 'magic-links');
        $cols['ml_status'] = __('Estado', 'magic-links');
        $cols['ml_extras'] = __('Extras', 'magic-links');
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
            $uid = intval(get_post_meta($post_id, '_magic_user_id', true));
            if ($uid) {
                $u = get_user_by('id', $uid);
                echo $u ? esc_html($u->display_name ? $u->display_name : $u->user_login) . ' (ID ' . $uid . ')' : $uid;
            } else {
                echo '—';
            }
        } elseif ($col === 'ml_expires') {
            if (function_exists('ml_get_expiration')) {
                $ts = ml_get_expiration($post_id);
                echo $ts ? esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $ts)) : '—';
            } else {
                echo '—';
            }
        } elseif ($col === 'ml_status') {
            if (function_exists('ml_is_magic_link_expired') && ml_is_magic_link_expired($post_id)) {
                echo '<span style="color:#b32d2e;font-weight:bold;">Vencido</span>';
            } else {
                echo '<span style="color:#2271b1;font-weight:bold;">Vigente</span>';
            }
        } elseif ($col === 'ml_extras') {
            $extras = get_post_meta($post_id, '_magic_extras', true);
            if (is_array($extras) && !empty($extras)) {
                $show = array_slice($extras, 0, 2);
                $out = array();
                foreach ($show as $row) {
                    $k = isset($row['k']) ? $row['k'] : '';
                    $v = isset($row['v']) ? $row['v'] : '';
                    if ($k === '' && $v === '')
                        continue;
                    $out[] = '<code>' . esc_html($k) . '</code>: ' . esc_html($v);
                }
                echo implode('<br>', $out);
                if (count($extras) > 2)
                    echo '<br><em>…</em>';
            } else {
                echo '—';
            }
        }
    }
}
