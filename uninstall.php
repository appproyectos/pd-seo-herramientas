<?php
/**
 * Al BORRAR el plugin (no al desactivarlo) se eliminan su historial, sus copias y sus ajustes.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'pd\\_seo\\_copia\\_%'" ); // phpcs:ignore WordPress.DB
foreach ( array( 'pd_seo_historial', 'pd_seo_pausa', 'pd_seo_fallos', 'pd_seo_aviso', 'pd_seo_ultimo_n', 'pd_seo_cerrojo', 'pd_seo_lssi' ) as $o ) {
	delete_option( $o );
}
delete_post_meta_by_key( '_pd_seo_schema' );
wp_unschedule_hook( 'pd_seo_vigilar' );
wp_unschedule_hook( 'pd_seo_vigilar_todo' );
