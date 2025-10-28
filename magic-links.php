<?php
/**
 * Plugin Name: Magic Links
 * Description: Magic Links (CPT + router + utils + shortcode) para compartir accesos semipúblicos con token y cookie.
 * Version:     1.0.0
 * Author:      Your Name
 * Text Domain: magic-links
 */

if (!defined('ABSPATH'))
    exit;

define('MAGIC_LINKS_DIR', plugin_dir_path(__FILE__));
define('MAGIC_LINKS_URL', plugin_dir_url(__FILE__));

add_action('plugins_loaded', function () {
    load_plugin_textdomain('magic-links', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

// Autocarga simple (PSR-4 light)
spl_autoload_register(function ($class) {
    if (strpos($class, 'MagicLinks\\') !== 0)
        return;
    $rel = str_replace(['MagicLinks\\', '\\'], ['', '/'], $class) . '.php';
    $path = MAGIC_LINKS_DIR . 'includes/' . $rel;
    if (is_file($path))
        require_once $path;
});

// Cargar archivos con funciones globales / shortcode
require_once MAGIC_LINKS_DIR . 'includes/Utils/Utils.php';
require_once MAGIC_LINKS_DIR . 'includes/Shortcodes/SecureAccess.php';

// Inicializar CPT + Router
add_action('init', function () {
    (new \MagicLinks\Admin\MagicLinksCPT())->register();
}, 5);

add_action('init', function () {
    (new \MagicLinks\Resolver\MagicLinksRouter())->hook();
}, 8);
