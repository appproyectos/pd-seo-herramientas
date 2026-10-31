<?php
/**
 * Ajustes de compatibilidad con el tema.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hello Elementor publica el extracto de la entrada como una segunda
 * <meta name="description">, además de la de Rank Math. Dos descripciones
 * distintas confunden a Google, así que se apaga la del tema y queda solo la
 * de Rank Math. No toca el tema ni los extractos.
 * Se puede volver a activar con: add_filter( 'pd_seo_quitar_descripcion_tema', '__return_false' );
 */
add_action(
	'after_setup_theme',
	function () {
		if ( ! apply_filters( 'pd_seo_quitar_descripcion_tema', true ) || ! defined( 'RANK_MATH_VERSION' ) ) {
			return;
		}
		add_filter( 'hello_elementor_description_meta_tag', '__return_false' );
		remove_action( 'wp_head', 'hello_elementor_add_description_meta_tag' );
	},
	20
);
