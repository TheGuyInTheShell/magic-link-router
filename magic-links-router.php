<?php
/**
 * Plugin Name: Magic Links Router
 * Description: CPT + Router + Helpers + Shortcode para enlaces mágicos con token/cookie.
 * Version:     1.1.0
 * Author:      Elieser Alvarez
 * Text Domain: magic-links
 */

if (!defined('ABSPATH'))
    exit;

define('MAGIC_LINKS_FILE', __FILE__);
define('MAGIC_LINKS_DIR', plugin_dir_path(__FILE__));
define('MAGIC_LINKS_URL', plugin_dir_url(__FILE__));

/**
 * Carga directa de archivos (sin Composer, sin namespaces).
 * El orden importa: Utils -> Admin(CPT) -> Resolver(Router) -> Shortcode -> Webhook
 */
require_once MAGIC_LINKS_DIR . 'includes/Utils/MagicLink.php';
require_once MAGIC_LINKS_DIR . 'includes/Admin/MagicLinksCPT.php';
require_once MAGIC_LINKS_DIR . 'includes/Admin/WebhookSettings.php';
require_once MAGIC_LINKS_DIR . 'includes/Resolver/MagicLinksRouter.php';
require_once MAGIC_LINKS_DIR . 'includes/Shortcodes/SecureAccess.php';
require_once MAGIC_LINKS_DIR . 'includes/Webhook/CreateMagicLink.php';

/** Hooks base */
add_action('init', 'ml_i18n', 0);
add_action('init', 'ml_register_cpts', 0);
add_action('init', 'ml_setup_router', 10);
add_action('admin_menu', 'ml_ensure_cpt_menu', 99);
add_action('rest_api_init', 'ml_setup_webhook');
add_action('admin_menu', 'ml_setup_webhook_settings', 100);

register_activation_hook(MAGIC_LINKS_FILE, 'ml_on_activate');
register_deactivation_hook(MAGIC_LINKS_FILE, 'ml_on_deactivate');

/** i18n */
function ml_i18n()
{
    load_plugin_textdomain('magic-links', false, dirname(plugin_basename(MAGIC_LINKS_FILE)) . '/languages');
}

/** Registro del CPT */
function ml_register_cpts()
{
    if (class_exists('ML_Admin_MagicLinksCPT')) {
        $cpt = new ML_Admin_MagicLinksCPT();
        $cpt->register();
    }
}

/** Router */
function ml_setup_router()
{
    if (class_exists('ML_MagicLinksRouter')) {
        $r = new ML_MagicLinksRouter();
        $r->hook();
    }
}

/** Webhook */
function ml_setup_webhook()
{
    if (class_exists('ML_Webhook_CreateMagicLink')) {
        $w = new ML_Webhook_CreateMagicLink();
        $w->register();
    }
}

/** Webhook Settings */
function ml_setup_webhook_settings()
{
    if (class_exists('ML_Admin_WebhookSettings')) {
        $s = new ML_Admin_WebhookSettings();
        $s->register();
    }
}

/** Forzar que el menú aparezca en el admin (por si algo lo pisa) */
function ml_ensure_cpt_menu()
{
    global $menu;
    $slug = 'edit.php?post_type=magic_link';

    if (!post_type_exists('magic_link'))
        return;

    if (is_array($menu)) {
        foreach ($menu as $m) {
            if (isset($m[2]) && $m[2] === $slug)
                return; // ya existe
        }
    }
    add_menu_page(
        __('Magic Links', 'magic-links'),
        __('Magic Links', 'magic-links'),
        'edit_posts',
        $slug,
        '',
        'dashicons-admin-links',
        25
    );
}

/** Activación / Desactivación */
function ml_on_activate()
{
    ml_register_cpts();
    flush_rewrite_rules();
}
function ml_on_deactivate()
{
    flush_rewrite_rules();
}
