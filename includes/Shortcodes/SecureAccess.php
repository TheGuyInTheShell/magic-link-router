<?php
if (!defined('ABSPATH'))
    exit;

/**
 * Shortcode:
 *   [magic_valid_semipublic enforce_redirect="false"]Contenido[/magic_valid_semipublic]
 */
add_shortcode('magic_valid_semipublic', 'ml_shortcode_magic_valid_semipublic');

function ml_shortcode_magic_valid_semipublic($atts, $content = '')
{
    $atts = shortcode_atts(array('enforce_redirect' => 'false'), $atts, 'magic_valid_semipublic');
    $enforce = filter_var($atts['enforce_redirect'], FILTER_VALIDATE_BOOLEAN);

    if (!function_exists('ml_require_access')) {
        // Fallback mínimo: sólo usuarios logueados
        if (!is_user_logged_in()) {
            wp_die(
                'No tienes permiso para acceder a este recurso. (401 Unauthorized)',
                'Acceso No Autorizado',
                array('response' => 401, 'back_link' => true)
            );
            exit;
        }
        return do_shortcode($content);
    }

    ml_require_access(array('enforce_redirect' => $enforce));
    return do_shortcode($content);
}
