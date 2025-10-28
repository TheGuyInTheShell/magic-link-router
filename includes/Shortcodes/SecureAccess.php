<?php
// Sin namespace para exponer el shortcode y reutilizar helpers globales
if (!defined('ABSPATH'))
    exit;

/**
 * Shortcode: [magic_valid_semipublic enforce_redirect="false"]Contenido protegido[/magic_valid_semipublic]
 * - Acceso si está logueado o si existe token válido (cookie o request).
 * - enforce_redirect="true" obliga a venir desde la URL de redirección o estar en ella.
 */
add_shortcode('magic_valid_semipublic', function ($atts, $content = '') {
    $atts = shortcode_atts(['enforce_redirect' => 'false'], $atts, 'magic_valid_semipublic');
    $enforce = filter_var($atts['enforce_redirect'], FILTER_VALIDATE_BOOLEAN);

    if (!function_exists('magic_require_access')) {
        // Fallback mínimo
        if (!is_user_logged_in()) {
            wp_die('No tienes permiso para acceder a este recurso. (401 Unauthorized)', 'Acceso No Autorizado', ['response' => 401, 'back_link' => true]);
            exit;
        }
        return do_shortcode($content);
    }

    magic_require_access(['enforce_redirect' => $enforce]);

    return do_shortcode($content);
});
