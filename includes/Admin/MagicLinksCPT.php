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

        add_action('add_meta_boxes', array($this, 'add_meta_boxes'));
        add_action('save_post_magic_link', array($this, 'save_meta'), 10, 2);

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

        // LÍMITES VIGENCIA (días)
        $min_days = intval(apply_filters('ml_expiration_min_days', 1));
        $max_days = intval(apply_filters('ml_expiration_max_days', 365));
        $def_days = intval(apply_filters('ml_expiration_default_days', 30));

        // ====== TOKEN (con autogeneración + previsualización) ======
        $param_name = function_exists('ml_token_param_name') ? ml_token_param_name() : 'mltk';
        $preview_url = (function_exists('ml_build_token_url') && !empty($token))
            ? ml_build_token_url($token, $post)
            : add_query_arg(array($param_name => ''), (function_exists('ml_preview_base_url') ? ml_preview_base_url($post) : home_url('/')));

        echo '<p><strong>Token</strong></p>';
        echo '<div style="display:flex; gap:8px; align-items:center;">';
        echo '  <input type="text" name="ml_token" id="ml_token" value="' . esc_attr($token) . '" class="regular-text" placeholder="se autogenerará si lo dejas vacío">';
        echo '  <button type="button" class="button" id="ml-generate-token">' . esc_html__('Generar', 'magic-links') . '</button>';
        echo '  <button type="button" class="button" id="ml-copy-token">' . esc_html__('Copiar', 'magic-links') . '</button>';
        echo '</div>';

        echo '<p style="margin-top:8px;"><strong>' . esc_html__('Enlace rápido (página principal + token)', 'magic-links') . '</strong></p>';
        echo '<div style="display:flex; gap:8px; align-items:center;">';
        echo '  <input type="text" id="ml_token_preview" class="widefat" value="' . esc_attr($preview_url) . '" readonly>';
        echo '  <button type="button" class="button" id="ml-copy-link">' . esc_html__('Copiar enlace', 'magic-links') . '</button>';
        echo '  <a href="' . esc_url($preview_url) . '" target="_blank" class="button button-secondary" id="ml-open-link">' . esc_html__('Abrir', 'magic-links') . '</a>';
        echo '</div>';
        echo '<small>' . sprintf(esc_html__('El parámetro del token es "%s". Puedes cambiarlo con el filtro %s.', 'magic-links'), esc_html($param_name), '<code>ml_token_param</code>') . '</small>';

        // ====== SELECTOR DE USUARIO (Admin → todos; Editor → propio) ======
        $current_uid = get_current_user_id();
        $is_admin = current_user_can('manage_options');
        $selected_uid = $user_id ? intval($user_id) : $current_uid;

        echo '<hr><p><label><strong>Usuario asignado</strong><br>';
        if ($is_admin) {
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
            $u = get_user_by('id', $current_uid);
            $label = $u ? ($u->display_name ? $u->display_name : $u->user_login) : ('ID ' . $current_uid);
            echo '<select class="widefat" disabled="disabled"><option>' . esc_html($label) . ' (ID ' . intval($current_uid) . ')</option></select>';
            echo '<input type="hidden" name="ml_user_id" value="' . intval($current_uid) . '">';
            echo '<small>' . esc_html__('Como editor, el enlace se asignará a tu usuario automáticamente.', 'magic-links') . '</small>';
        }
        echo '</label></p>';

        // ====== Redirect URL ======
        echo '<p><label><strong>Redirect URL:</strong><br><input type="text" name="ml_redirect" value="' . esc_attr($redirect) . '" class="widefat" placeholder="https://..."></label></p>';

        // ====== DATOS EXTRAS (clave|valor) ======
        $extras = get_post_meta($post->ID, '_magic_extras', true);
        if (!is_array($extras))
            $extras = array();
        $min_rows = intval(apply_filters('ml_extras_min_rows', 2));
        if ($min_rows < 2)
            $min_rows = 2;

        $norm = array();
        foreach ($extras as $row) {
            $k = (is_array($row) && isset($row['k'])) ? $row['k'] : '';
            $v = (is_array($row) && isset($row['v'])) ? $row['v'] : '';
            $norm[] = array('k' => $k, 'v' => $v);
        }
        while (count($norm) < $min_rows)
            $norm[] = array('k' => '', 'v' => '');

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

        // ====== VENCIMIENTO (días) ======
        $current_days = '';
        if ($exp_ts) {
            $now_calc = function_exists('ml_now') ? ml_now() : time();
            $current_days = ceil(max(0, ($exp_ts - $now_calc) / DAY_IN_SECONDS));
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

        // ====== JS (generar token, copiar, actualizar preview, CRUD filas) ======
        ?>
                <script>
                (function(){
                    function buildPreview(baseUrl, paramName, token) {
                        try {
                            var url = new URL(baseUrl, window.location.origin);
                            if (token) { url.searchParams.set(paramName, token); } else { url.searchParams.delete(paramName); }
                            return url.toString();
                        } catch(e) {
                            // Fallback simple
                            if (!baseUrl) return '';
                            var sep = (baseUrl.indexOf('?') === -1) ? '?' : '&';
                            return token ? (baseUrl + sep + encodeURIComponent(paramName) + '=' + encodeURIComponent(token)) : baseUrl;
                        }
                    }

                    var tokenInput = document.getElementById('ml_token');
                    var genBtn     = document.getElementById('ml-generate-token');
                    var copyBtn    = document.getElementById('ml-copy-token');
                    var linkInput  = document.getElementById('ml_token_preview');
                    var copyLink   = document.getElementById('ml-copy-link');
                    var openLink   = document.getElementById('ml-open-link');

                    var paramName  = <?php echo json_encode($param_name); ?>;
                    var baseUrl    = <?php echo json_encode(function_exists('ml_preview_base_url') ? ml_preview_base_url($post) : home_url('/')); ?>;

                    function updatePreview() {
                        var t = tokenInput.value.trim();
                        var u = buildPreview(baseUrl, paramName, t);
                        linkInput.value = u;
                        if (openLink) openLink.href = u;
                    }

                    if (tokenInput) {
                        tokenInput.addEventListener('input', updatePreview);
                    }

                    if (genBtn) {
                        genBtn.addEventListener('click', function(e){
                            e.preventDefault();
                            // Generar 16 bytes -> 32 chars hex
                            var token = '';
                            if (window.crypto && window.crypto.getRandomValues) {
                                var arr = new Uint8Array(16);
                                window.crypto.getRandomValues(arr);
                                token = Array.from(arr).map(function(b){ return b.toString(16).padStart(2, '0'); }).join('');
                            } else {
                                // Fallback simple: timestamp + random
                                token = (Date.now().toString(16) + Math.random().toString(16).slice(2)).slice(0,32);
                            }
                            tokenInput.value = token;
                            updatePreview();
                        });
                    }

                    function copyText(txt) {
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(txt);
                        } else {
                            var ta = document.createElement('textarea');
                            ta.value = txt; document.body.appendChild(ta);
                            ta.select(); try { document.execCommand('copy'); } catch(e){}
                            document.body.removeChild(ta);
                        }
                    }

                    if (copyBtn && tokenInput) {
                        copyBtn.addEventListener('click', function(e){
                            e.preventDefault();
                            copyText(tokenInput.value || '');
                        });
                    }
                    if (copyLink && linkInput) {
                        copyLink.addEventListener('click', function(e){
                            e.preventDefault();
                            copyText(linkInput.value || '');
                        });
                    }

                    // CRUD de filas (extras)
                    var addBtn = document.getElementById('ml-add-row');
                    var tbody = document.getElementById('ml-extras-body');
                    var minRows = <?php echo (int) $min_rows; ?>;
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
                                if(tr && tbody.children.length > minRows){
                                    tr.parentNode.removeChild(tr);
                                }
                            }
                        });
                    }

                    // Inicializa preview
                    updatePreview();
                })();
                </script>
                <style>
                    #ml-extras-body td { vertical-align: middle; }
                    .ml-remove-row { color:#b32d2e; }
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

        // === Token: autogenera si está vacío; asegura unicidad si no lo está
        $posted_token = isset($_POST['ml_token']) ? sanitize_text_field($_POST['ml_token']) : '';
        if ($posted_token === '') {
            $token = ml_generate_unique_token(32, 8, $post_id);
            update_post_meta($post_id, '_magic_token', $token);
            do_action('ml_token_generated', $post_id, $token);
        } else {
            if (!ml_is_token_unique($posted_token, $post_id)) {
                $new_token = ml_generate_unique_token(32, 8, $post_id);
                update_post_meta($post_id, '_magic_token', $new_token);
                do_action('ml_token_collision', $post_id, $posted_token, $new_token);
            } else {
                update_post_meta($post_id, '_magic_token', $posted_token);
                do_action('ml_token_saved', $post_id, $posted_token);
            }
        }

        // Redirect
        $redirect = isset($_POST['ml_redirect']) ? esc_url_raw($_POST['ml_redirect']) : '';
        update_post_meta($post_id, '_magic_redirect', $redirect);

        // Usuario asignado
        $is_admin = current_user_can('manage_options');
        $posted_uid = isset($_POST['ml_user_id']) ? intval($_POST['ml_user_id']) : 0;
        $chosen_uid = $is_admin ? $posted_uid : get_current_user_id();
        $chosen_uid = apply_filters('ml_force_user_id', $chosen_uid, $post_id, $is_admin, $posted_uid);
        update_post_meta($post_id, '_magic_user_id', intval($chosen_uid));

        // Datos extras
        $keys = isset($_POST['ml_extra_key']) ? (array) $_POST['ml_extra_key'] : array();
        $vals = isset($_POST['ml_extra_value']) ? (array) $_POST['ml_extra_value'] : array();
        $extras_clean = array();
        $total = max(count($keys), count($vals));
        for ($i = 0; $i < $total; $i++) {
            $k = isset($keys[$i]) ? sanitize_text_field($keys[$i]) : '';
            $v = isset($vals[$i]) ? sanitize_text_field($vals[$i]) : '';
            if ($k === '' && $v === '')
                continue;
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
