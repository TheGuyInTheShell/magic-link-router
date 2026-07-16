<?php
// namespace MagicLinks;

// use MagicLinks\Admin\MagicLinksCPT;
// use MagicLinks\Resolver\MagicLinksRouter;

// if (!defined('ABSPATH'))
//     exit;

// final class Plugin
// {
//     public function init(): void
//     {
//         add_action('init', [$this, 'i18n']);
//         add_action('init', [$this, 'register_assets']);
//         add_action('admin_enqueue_scripts', [$this, 'enqueue_admin']);

//         // Cargar helpers y (si hace falta) el shortcode muy temprano
//         add_action('init', function () {
//             // Helpers: siempre (tienen funciones no autoloadables)
//             if (!function_exists('\\MagicLinks\\Utils\\magic_require_access')) {
//                 @require_once MAGIC_LINKS_DIR . 'includes/Utils/MagicLink.php';
//             }
//             // Shortcode: si Composer no lo cargó
//             if (!function_exists('shortcode_exists') || !shortcode_exists('magic_valid_semipublic')) {
//                 @require_once MAGIC_LINKS_DIR . 'includes/Shortcodes/SecureAccess.php';
//             }
//         }, 1);

//         // CPTs antes del router
//         add_action('init', [$this, 'register_cpts'], 9);

//         // Router (gestiona token en request/cookie y redirección)
//         add_action('init', function () {
//             (new MagicLinksRouter())->hook();
//         }, 10);

//         // REST (placeholder)
//         add_action('rest_api_init', [$this, 'register_rest']);
//     }

//     public function i18n(): void
//     {
//         load_plugin_textdomain('magic-links', false, dirname(plugin_basename(MAGIC_LINKS_FILE)) . '/languages');
//     }

//     public function register_assets(): void
//     {
//         // Registrar estilos/JS si fuese necesario
//     }

//     public function enqueue_admin($hook): void
//     {
//         // Encolar assets de admin de forma selectiva si hiciera falta
//     }

//     public function register_cpts(): void
//     {
//         (new MagicLinksCPT())->register();
//     }

//     public function register_rest(): void
//     {
//         // Registrar endpoints REST en el futuro
//     }
// }
