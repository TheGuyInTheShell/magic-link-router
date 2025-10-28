<?php
namespace MagicLinks\Admin;

if (!defined('ABSPATH'))
    exit;

final class MagicLinksCPT
{
    public const TYPE = 'magic_link';
    public const META_TOKEN = '_magic_token';
    public const META_USER = '_magic_user_id';
    public const META_REDIRECT = '_magic_redirect_url';
    public const META_PAYLOAD = '_magic_payload_kv'; // JSON: [{k:"",v:""}]

    public function register(): void
    {
        $cap = apply_filters('magic/admin/capability', 'edit_pages');

        register_post_type(self::TYPE, [
            'label' => __('Magic Links', 'magic-links'),
            'labels' => [
                'name' => __('Magic Links', 'magic-links'),
                'singular_name' => __('Magic Link', 'magic-links'),
                'add_new_item' => __('Crear Magic Link', 'magic-links'),
                'edit_item' => __('Editar Magic Link', 'magic-links'),
            ],
            'public' => false,
            'show_ui' => true,
            'menu_icon' => 'dashicons-admin-links',
            'supports' => ['title'],
            'map_meta_cap' => true,
            'show_in_menu' => true,
            'capability_type' => 'page',
        ]);

        add_action('add_meta_boxes', function () {
            add_meta_box('magic_link_fields', __('Datos del Magic Link', 'magic-links'), [$this, 'metabox'], self::TYPE, 'normal');
        });

        add_action('save_post_' . self::TYPE, [$this, 'save'], 10, 2);

        add_filter('manage_' . self::TYPE . '_posts_columns', function ($cols) {
            $cols['magic_token'] = __('Token', 'magic-links');
            $cols['magic_redirect'] = __('Redirección', 'magic-links');
            $cols['magic_user'] = __('Usuario', 'magic-links');
            return $cols;
        });
        add_action('manage_' . self::TYPE . '_posts_custom_column', function ($col, $post_id) {
            if ($col === 'magic_token') {
                echo esc_html(get_post_meta($post_id, self::META_TOKEN, true));
            } elseif ($col === 'magic_redirect') {
                $url = get_post_meta($post_id, self::META_REDIRECT, true);
                echo $url ? '<code>' . esc_html($url) . '</code>' : '—';
            } elseif ($col === 'magic_user') {
                $uid = (int) get_post_meta($post_id, self::META_USER, true);
                if ($uid) {
                    $u = get_user_by('id', $uid);
                    echo $u ? esc_html($u->display_name . " (#{$u->ID})") : $uid;
                } else {
                    echo '—';
                }
            }
        }, 10, 2);
    }

    public function metabox(\WP_Post $post): void
    {
        $token = get_post_meta($post->ID, self::META_TOKEN, true) ?: $this->maybe_generate_token($post->ID);
        $redirect = get_post_meta($post->ID, self::META_REDIRECT, true) ?: '';
        $user_id = (int) get_post_meta($post->ID, self::META_USER, true) ?: 0;

        $payload_raw = get_post_meta($post->ID, self::META_PAYLOAD, true);
        $pairs = [];
        if ($payload_raw) {
            $dec = json_decode((string) $payload_raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($dec)) {
                $pairs = array_values(array_filter(array_map(function ($row) {
                    $k = isset($row['k']) ? (string) $row['k'] : '';
                    $v = isset($row['v']) ? (string) $row['v'] : '';
                    return ($k !== '' || $v !== '') ? ['k' => $k, 'v' => $v] : null;
                }, $dec)));
            }
        }
        if (!$pairs)
            $pairs = [['k' => '', 'v' => '']];

        wp_nonce_field('magic_link_save', '_magic_link_nonce');

        // URL pública (home + ?ffq_tk=)
        $share_url = add_query_arg('ffq_tk', rawurlencode($token), home_url('/'));
        $preview = $redirect ? $redirect : '';

        $is_admin = current_user_can('manage_options');
        $current = wp_get_current_user();
        if (!$is_admin && $user_id <= 0 && $current && $current->ID) {
            $user_id = (int) $current->ID; // autoselección para editores
        }
        ?>
        <style>
            .magic-kv-grid {
                display: grid;
                grid-template-columns: 1fr 1fr auto;
                gap: .5rem;
                align-items: center;
            }

            .magic-kv-grid .col-head {
                font-weight: 600;
            }
        </style>

        <p>
            <label><strong><?php _e('Token único', 'magic-links'); ?></strong></label><br>
            <input type="text" class="regular-text" readonly value="<?php echo esc_attr($token); ?>">
        </p>

        <p>
            <label><strong><?php _e('URL pública del Magic Link', 'magic-links'); ?></strong></label><br>
            <input type="url" class="large-text code" readonly value="<?php echo esc_attr($share_url); ?>">
            <small><?php _e('Comparte esta URL. Guardaremos el token en una cookie y redirigiremos al destino.', 'magic-links'); ?></small>
        </p>

        <hr>

        <p>
            <label
                for="magic_redirect_url"><strong><?php _e('URL de redirección (destino)', 'magic-links'); ?></strong></label><br>
            <input type="url" id="magic_redirect_url" name="magic_redirect_url" class="large-text"
                placeholder="https://example.com/modulo-cotizaciones" value="<?php echo esc_attr($redirect); ?>">
        </p>

        <?php if ($preview): ?>
            <p>
                <label><strong><?php _e('Vista previa de destino', 'magic-links'); ?></strong></label><br>
                <input type="url" class="large-text code" readonly value="<?php echo esc_attr($preview); ?>">
            </p>
        <?php endif; ?>

        <hr>

        <p>
            <label for="magic_user_id"><strong><?php _e('Usuario asociado', 'magic-links'); ?></strong></label><br>
            <?php if ($is_admin): ?>
                <?php
                wp_dropdown_users([
                    'name' => 'magic_user_id',
                    'selected' => $user_id,
                    'show_option_none' => __('— Sin usuario —', 'magic-links'),
                    'orderby' => 'display_name',
                    'who' => '',
                    'class' => 'regular-text',
                ]);
                ?>
                <small><?php _e('Como administrador puedes seleccionar cualquier usuario.', 'magic-links'); ?></small>
            <?php else: ?>
                <input type="hidden" name="magic_user_id" value="<?php echo (int) $user_id; ?>">
                <input type="text" class="regular-text" readonly
                    value="<?php echo $user_id ? esc_attr(get_userdata($user_id)->display_name . " (#{$user_id})") : __('— Sin usuario —', 'magic-links'); ?>">
                <small><?php _e('Como editor se asignará automáticamente tu usuario.', 'magic-links'); ?></small>
            <?php endif; ?>
        </p>

        <hr>

        <p><strong><?php _e('Payload (pares clave/valor)', 'magic-links'); ?></strong></p>
        <div class="magic-kv-grid">
            <div class="col-head"><?php _e('Clave', 'magic-links'); ?></div>
            <div class="col-head"><?php _e('Valor', 'magic-links'); ?></div>
            <div></div>

            <div id="magic_kv_rows">
                <?php foreach ($pairs as $i => $row): ?>
                    <div class="magic-kv-grid__row" style="display:contents">
                        <input type="text" name="magic_kv_k[]" value="<?php echo esc_attr($row['k']); ?>">
                        <input type="text" name="magic_kv_v[]" value="<?php echo esc_attr($row['v']); ?>">
                        <button class="button-link delete-kv" type="button">✕</button>
                    </div>
                <?php endforeach; ?>
            </div>

            <div style="grid-column:1/-1">
                <button class="button" type="button" id="add_magic_kv"><?php _e('Añadir fila', 'magic-links'); ?></button>
            </div>
        </div>

        <script>
            (function () {
                const wrap = document.getElementById('magic_kv_rows');
                const add = document.getElementById('add_magic_kv');
                if (!wrap || !add) return;

                function rowTemplate(k = '', v = '') {
                    const tpl = document.createElement('template');
                    tpl.innerHTML = `
                        <div class="magic-kv-grid__row" style="display:contents">
                            <input type="text" name="magic_kv_k[]" value="${k.replace(/"/g, '&quot;')}">
                            <input type="text" name="magic_kv_v[]" value="${v.replace(/"/g, '&quot;')}">
                            <button class="button-link delete-kv" type="button">✕</button>
                        </div>`;
                    return tpl.content.firstElementChild;
                }

                add.addEventListener('click', () => {
                    wrap.appendChild(rowTemplate());
                });
                wrap.addEventListener('click', (e) => {
                    const btn = e.target.closest('.delete-kv');
                    if (!btn) return;
                    const row = btn.parentElement;
                    if (row) row.remove();
                });
            })();
        </script>
        <?php
    }

    public function save(int $post_id, \WP_Post $post): void
    {
        if (!isset($_POST['_magic_link_nonce']) || !wp_verify_nonce($_POST['_magic_link_nonce'], 'magic_link_save'))
            return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            return;
        if (!current_user_can('edit_post', $post_id))
            return;

        // Token ensure
        $token = get_post_meta($post_id, self::META_TOKEN, true);
        if (!$token) {
            $token = $this->generate_token();
            update_post_meta($post_id, self::META_TOKEN, $token);
        }

        // Redirect
        $redirect_url = isset($_POST['magic_redirect_url']) ? esc_url_raw(wp_unslash($_POST['magic_redirect_url'])) : '';
        update_post_meta($post_id, self::META_REDIRECT, $redirect_url);

        // User (admin selector; editor auto)
        $is_admin = current_user_can('manage_options');
        $user_id = 0;
        if ($is_admin) {
            $user_id = isset($_POST['magic_user_id']) ? (int) $_POST['magic_user_id'] : 0;
        } else {
            $current = wp_get_current_user();
            $user_id = $current && $current->ID ? (int) $current->ID : 0;
        }
        update_post_meta($post_id, self::META_USER, $user_id);

        // Payload KV
        $keys = isset($_POST['magic_kv_k']) && is_array($_POST['magic_kv_k']) ? array_map('sanitize_text_field', wp_unslash($_POST['magic_kv_k'])) : [];
        $vals = isset($_POST['magic_kv_v']) && is_array($_POST['magic_kv_v']) ? array_map('sanitize_text_field', wp_unslash($_POST['magic_kv_v'])) : [];
        $pairs = [];
        $n = max(count($keys), count($vals));
        for ($i = 0; $i < $n; $i++) {
            $k = $keys[$i] ?? '';
            $v = $vals[$i] ?? '';
            if ($k === '' && $v === '')
                continue;
            $pairs[] = ['k' => (string) $k, 'v' => (string) $v];
        }
        update_post_meta($post_id, self::META_PAYLOAD, wp_json_encode($pairs));

        do_action('magic/link/saved', $post_id, ['user_id' => $user_id, 'redirect' => $redirect_url, 'pairs' => $pairs]);
    }

    private function maybe_generate_token(int $post_id): string
    {
        $t = get_post_meta($post_id, self::META_TOKEN, true);
        if (!$t) {
            $t = $this->generate_token();
            update_post_meta($post_id, self::META_TOKEN, $t);
        }
        return $t;
    }

    private function generate_token(): string
    {
        return wp_generate_password(20, false, false);
    }
}
