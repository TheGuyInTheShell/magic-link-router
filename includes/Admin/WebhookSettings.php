<?php
if (!defined('ABSPATH'))
    exit;

class ML_Admin_WebhookSettings
{
    public function register()
    {
        add_action('admin_menu', array($this, 'add_settings_page'), 101);
        add_action('admin_init', array($this, 'handle_actions'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
    }

    public function add_settings_page()
    {
        add_submenu_page(
            'edit.php?post_type=magic_link',
            __('Configuración Webhook', 'magic-links'),
            __('Configuración Webhook', 'magic-links'),
            'manage_options',
            'ml-webhook-settings',
            array($this, 'render_settings_page')
        );
    }

    public function handle_actions()
    {
        if (!isset($_POST['ml_webhook_action'])) {
            return;
        }

        if (!isset($_POST['ml_webhook_nonce']) || !wp_verify_nonce($_POST['ml_webhook_nonce'], 'ml_webhook_settings')) {
            wp_die('Nonce verification failed', 'Error de seguridad', array('response' => 403));
        }

        if (!current_user_can('manage_options')) {
            wp_die('Permisos insuficientes', 'Error de permisos', array('response' => 403));
        }

        $action = sanitize_text_field($_POST['ml_webhook_action']);

        if ($action === 'generate_key') {
            $new_key = $this->generate_api_key();
            update_option('ml_webhook_api_key', $new_key);
            add_settings_error('ml_webhook_messages', 'key_generated', 'API Key generada correctamente.', 'updated');
        } elseif ($action === 'toggle_enabled') {
            $current = get_option('ml_webhook_enabled', true);
            update_option('ml_webhook_enabled', !$current);
            $status = !$current ? 'habilitado' : 'deshabilitado';
            add_settings_error('ml_webhook_messages', 'key_toggled', 'Endpoint webhook ' . $status . '.', 'updated');
        }

        set_transient('ml_webhook_settings_messages', get_settings_errors(), 30);
        wp_safe_redirect(add_query_arg('settings-updated', 'true', wp_get_referer()));
        exit;
    }

    public function enqueue_scripts($hook)
    {
        if (strpos($hook, 'ml-webhook-settings') === false) {
            return;
        }

        add_action('admin_footer', array($this, 'inline_scripts'));
    }

    public function inline_scripts()
    {
        ?>
        <script>
        (function() {
            function copyText(txt) {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(txt);
                } else {
                    var ta = document.createElement('textarea');
                    ta.value = txt;
                    document.body.appendChild(ta);
                    ta.select();
                    try { document.execCommand('copy'); } catch(e) {}
                    document.body.removeChild(ta);
                }
            }

            var copyBtn = document.getElementById('ml-copy-api-key');
            var keyInput = document.getElementById('ml-api-key-display');

            if (copyBtn && keyInput) {
                copyBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    copyText(keyInput.value || '');
                    var originalText = copyBtn.textContent;
                    copyBtn.textContent = '¡Copiado!';
                    setTimeout(function() {
                        copyBtn.textContent = originalText;
                    }, 2000);
                });
            }
        })();
        </script>
        <?php
    }

    public function render_settings_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $api_key = get_option('ml_webhook_api_key', '');
        $enabled = get_option('ml_webhook_enabled', true);
        $endpoint_url = rest_url('magic-links/v1/create');
        ?>
        <div class="wrap">
            <h1><?php echo esc_html__('Configuración Webhook', 'magic-links'); ?></h1>

            <?php
            $errors = get_transient('ml_webhook_settings_messages');
            if (!empty($errors)) {
                settings_errors('ml_webhook_messages');
                delete_transient('ml_webhook_settings_messages');
            }
            ?>

            <div class="card" style="max-width: 800px;">
                <h2><?php echo esc_html__('Endpoint', 'magic-links'); ?></h2>
                <p><?php echo esc_html__('URL del webhook para crear Magic Links:', 'magic-links'); ?></p>
                <p><code style="font-size: 14px; padding: 8px 12px; background: #f0f0f1; display: inline-block;"><?php echo esc_html($endpoint_url); ?></code></p>
                <p><strong><?php echo esc_html__('Método:', 'magic-links'); ?></strong> POST</p>
                <p><strong><?php echo esc_html__('Header de autenticación:', 'magic-links'); ?></strong> <code>X-ML-Webhook-Key: &lt;tu-api-key&gt;</code></p>

                <h3><?php echo esc_html__('Estado del endpoint:', 'magic-links'); ?></h3>
                <p>
                    <?php if ($enabled): ?>
                        <span style="color: #00a32a; font-weight: bold;">✓ Habilitado</span>
                    <?php else: ?>
                        <span style="color: #d63638; font-weight: bold;">✗ Deshabilitado</span>
                    <?php endif; ?>
                </p>
                <form method="post" action="">
                    <?php wp_nonce_field('ml_webhook_settings', 'ml_webhook_nonce'); ?>
                    <input type="hidden" name="ml_webhook_action" value="toggle_enabled">
                    <button type="submit" class="button">
                        <?php echo $enabled ? esc_html__('Deshabilitar endpoint', 'magic-links') : esc_html__('Habilitar endpoint', 'magic-links'); ?>
                    </button>
                </form>
            </div>

            <div class="card" style="max-width: 800px; margin-top: 20px;">
                <h2><?php echo esc_html__('API Key', 'magic-links'); ?></h2>

                <?php if (empty($api_key)): ?>
                    <p style="color: #d63638;"><strong><?php echo esc_html__('No hay API Key configurada.', 'magic-links'); ?></strong></p>
                    <p><?php echo esc_html__('Genera una API Key para comenzar a usar el webhook.', 'magic-links'); ?></p>
                <?php else: ?>
                    <p><strong><?php echo esc_html__('API Key actual:', 'magic-links'); ?></strong></p>
                    <div style="display: flex; gap: 8px; align-items: center; margin: 10px 0;">
                        <input type="text" id="ml-api-key-display" value="<?php echo esc_attr($api_key); ?>" class="regular-text" readonly style="font-family: monospace; background: #f0f0f1;">
                        <button type="button" class="button" id="ml-copy-api-key"><?php echo esc_html__('Copiar', 'magic-links'); ?></button>
                    </div>
                    <p style="color: #666;"><small><?php echo esc_html__('Guarda esta clave de forma segura. No se mostrará de nuevo en texto plano después de regenerarla.', 'magic-links'); ?></small></p>
                <?php endif; ?>

                <form method="post" action="" style="margin-top: 15px;" onsubmit="return confirm('<?php echo esc_js($api_key ? '¿Estás seguro? La API Key actual dejará de funcionar inmediatamente.' : '¿Generar una nueva API Key?'); ?>');">
                    <?php wp_nonce_field('ml_webhook_settings', 'ml_webhook_nonce'); ?>
                    <input type="hidden" name="ml_webhook_action" value="generate_key">
                    <button type="submit" class="button button-primary">
                        <?php echo empty($api_key) ? esc_html__('Generar API Key', 'magic-links') : esc_html__('Regenerar API Key', 'magic-links'); ?>
                    </button>
                </form>
            </div>

            <div class="card" style="max-width: 800px; margin-top: 20px;">
                <h2><?php echo esc_html__('Ejemplo de uso', 'magic-links'); ?></h2>
                <p><?php echo esc_html__('Envía un POST con el siguiente formato:', 'magic-links'); ?></p>
                <pre style="background: #f0f0f1; padding: 15px; overflow-x: auto; font-size: 13px;">
curl -X POST <?php echo esc_html($endpoint_url); ?> \
  -H "Content-Type: application/json" \
  -H "X-ML-Webhook-Key: <?php echo !empty($api_key) ? esc_html($api_key) : 'tu-api-key'; ?>" \
  -d '{
    "redirect_url": "https://ejemplo.com/pagina-protegida",
    "valid_days": 30,
    "user_id": 1,
    "title": "Magic Link desde webhook",
    "extras": [
      {"k": "plan", "v": "premium"},
      {"k": "curso", "v": "avanzado"}
    ]
  }'</pre>

                <h3><?php echo esc_html__('Respuesta exitosa (201):', 'magic-links'); ?></h3>
                <pre style="background: #f0f0f1; padding: 15px; overflow-x: auto; font-size: 13px;">
{
  "success": true,
  "data": {
    "post_id": 456,
    "token": "abc123def456...",
    "magic_url": "https://tusitio.com/?mltk=abc123def456...",
    "redirect_url": "https://ejemplo.com/pagina-protegida",
    "expires_at": 1234567890,
    "extras": [
      {"k": "plan", "v": "premium"},
      {"k": "curso", "v": "avanzado"}
    ]
  }
}</pre>
            </div>
        </div>
        <?php
    }

    private function generate_api_key()
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (Exception $e) {
            return wp_generate_password(32, false, false);
        }
    }
}
