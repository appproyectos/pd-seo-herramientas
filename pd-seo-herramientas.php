<?php
/**
 * Plugin Name:       PD SEO Herramientas
 * Plugin URI:        https://proyectosdigitales.es
 * Description:       Corrección del SEO página a página por MCP (Rank Math, textos alternativos, textos y bloques de Elementor, imágenes externas, categorías, redirecciones y robots.txt) con red de seguridad: comprueba la página antes y después de cada cambio y, si algo falla o la página se cae, vuelve sola a la situación anterior.
 * Version:           1.6.1
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            Proyectos Digitales
 * Author URI:        https://proyectosdigitales.es
 * License:           GPL-2.0-or-later
 * Text Domain:       pd-seo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PD_SEO_VER', '1.6.1' );
define( 'PD_SEO_DIR', plugin_dir_path( __FILE__ ) );
define( 'PD_SEO_LOG', 'pd_seo_historial' );   // Historial de cambios.
define( 'PD_SEO_PAUSA', 'pd_seo_pausa' );     // Pausa de seguridad (bloquea toda escritura).
define( 'PD_SEO_MAX_LOG', 300 );              // Cambios que se guardan con su copia.

// Las peticiones de comprobación del propio plugin no lanzan el cron de WordPress:
// así no arrancan otras tareas (revisiones, precarga de cachés) mientras se comprueba un cambio.
if ( isset( $_GET['pd_seo_chk'] ) || ( isset( $_SERVER['HTTP_USER_AGENT'] ) && 0 === strpos( (string) $_SERVER['HTTP_USER_AGENT'], 'PD-SEO-Comprobacion' ) ) ) { // phpcs:ignore WordPress.Security
	add_action(
		'init',
		function () {
			remove_action( 'init', 'wp_cron' );
		},
		1
	);
}

require_once PD_SEO_DIR . 'includes/nucleo.php';
require_once PD_SEO_DIR . 'includes/seguridad.php';
require_once PD_SEO_DIR . 'includes/operaciones.php';
require_once PD_SEO_DIR . 'includes/imagenes.php';
require_once PD_SEO_DIR . 'includes/paquete.php';
require_once PD_SEO_DIR . 'includes/abilities.php';
require_once PD_SEO_DIR . 'includes/admin.php';
require_once PD_SEO_DIR . 'includes/tema.php';
require_once PD_SEO_DIR . 'includes/medicion.php';
require_once PD_SEO_DIR . 'includes/cookies.php';
require_once PD_SEO_DIR . 'includes/lssi.php';
require_once PD_SEO_DIR . 'includes/schema.php';
require_once PD_SEO_DIR . 'includes/bloques.php';
require_once PD_SEO_DIR . 'includes/plugins.php';
require_once PD_SEO_DIR . 'includes/actualizador.php';
require_once PD_SEO_DIR . 'includes/sitekit.php';
require_once PD_SEO_DIR . 'includes/actualizaciones.php';
require_once PD_SEO_DIR . 'includes/portal.php';
require_once PD_SEO_DIR . 'includes/portal-conexion.php';

// Al desactivar se quitan las revisiones programadas (el historial y las copias se conservan).
register_deactivation_hook(
	__FILE__,
	function () {
		wp_unschedule_hook( 'pd_seo_vigilar' );
		wp_unschedule_hook( 'pd_seo_vigilar_todo' );
	}
);
