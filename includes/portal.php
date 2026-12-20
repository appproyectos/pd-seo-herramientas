<?php
/**
 * Enlace con la app de clientes (PD Portal Clientes), desde 1.4.0.
 *
 * Dos cosas, ninguna exige que el portal sea administrador de esta web:
 *
 * 1. Rank Math en las entradas del blog: el título SEO, la descripción y la palabra clave se
 *    pueden escribir por la REST estándar de WordPress (wp/v2/posts, campo «meta») con un usuario
 *    que pueda editar esa entrada (Editor). Solo para entradas («post»), no para páginas.
 *
 * 2. Resumen de solo lectura para la app (GET pd-seo/v1/portal-resumen), para un usuario Editor:
 *    - historial: los cambios aplicados (número, fecha, acción, detalle, URL), sin copias ni datos internos;
 *    - medición: totales de Search Console y las búsquedas principales, leídos de Site Kit.
 *      Site Kit solo entrega datos a un usuario conectado con Google; por eso esa lectura (y solo esa,
 *      con informes fijos) se hace como el administrador que conectó Site Kit. No se puede pedir otra cosa.
 *
 * Se apaga entero con define( 'PD_SEO_SIN_PORTAL', true ); en wp-config.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'PD_SEO_SIN_PORTAL' ) && PD_SEO_SIN_PORTAL ) {
	return;
}

/** Campos de Rank Math que se pueden escribir en las entradas por la REST. */
function pd_seo_portal_campos_rm() {
	return array(
		'rank_math_title'         => 120,
		'rank_math_description'   => 320,
		'rank_math_focus_keyword' => 120,
	);
}

add_action(
	'init',
	function () {
		foreach ( pd_seo_portal_campos_rm() as $clave => $max ) {
			if ( registered_meta_key_exists( 'post', $clave, 'post' ) ) {
				continue;
			}
			register_post_meta(
				'post',
				$clave,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => function ( $v ) use ( $max ) {
						return mb_substr( sanitize_text_field( (string) $v ), 0, $max );
					},
					'auth_callback'     => function ( $permitido, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', (int) $post_id );
					},
				)
			);
		}
	},
	20
);

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'pd-seo/v1',
			'/portal-resumen',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					// El usuario «pd-portal» (1.5) no tiene edit_others_posts: se le deja leer el resumen igual.
					return current_user_can( 'edit_others_posts' ) || ( defined( 'PD_SEO_PORTAL_USUARIO' ) && PD_SEO_PORTAL_USUARIO === wp_get_current_user()->user_login && current_user_can( 'edit_posts' ) );
				},
				'args'                => array(
					'desde'    => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0 ),
					'dias'     => array( 'type' => 'integer', 'default' => 28, 'minimum' => 7, 'maximum' => 90 ),
					'medicion' => array( 'type' => 'boolean', 'default' => true ),
					'vigilar'  => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'default' => array(), 'maxItems' => 30 ),
				),
				'callback'            => 'pd_seo_portal_resumen',
			)
		);
	}
);

/** Respuesta del resumen: versión, historial aplicado desde un número y, si se pide, medición. */
function pd_seo_portal_resumen( WP_REST_Request $req ) {
	$desde = (int) $req['desde'];
	$hist  = array();
	foreach ( pd_seo_log() as $e ) {
		if ( (int) $e['n'] <= $desde || 'aplicado' !== $e['estado'] ) {
			continue;
		}
		$hist[] = array(
			'n'       => (int) $e['n'],
			'fecha'   => (string) $e['fecha'],
			'accion'  => (string) $e['accion'],
			'detalle' => wp_strip_all_tags( (string) $e['detalle'] ),
			'url'     => ! empty( $e['urls'][0] ) ? esc_url_raw( (string) $e['urls'][0] ) : '',
		);
	}
	$out = array(
		'version'   => PD_SEO_VER,
		'historial' => array_slice( $hist, -100 ),
	);
	if ( $req['medicion'] ) {
		$out['medicion'] = pd_seo_portal_medicion( (int) $req['dias'], (array) $req['vigilar'] );
	}
	return rest_ensure_response( $out );
}

/** Administrador que conectó Site Kit con Google (el que puede leer los datos), o 0. */
function pd_seo_portal_lector() {
	$fijo = (int) get_option( 'pd_seo_lector_sitekit', 0 );
	if ( $fijo && user_can( $fijo, 'manage_options' ) && get_user_option( 'googlesitekit_access_token', $fijo ) ) {
		return $fijo;
	}
	foreach ( get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 20 ) ) as $id ) {
		if ( get_user_option( 'googlesitekit_access_token', (int) $id ) ) {
			update_option( 'pd_seo_lector_sitekit', (int) $id, false );
			return (int) $id;
		}
	}
	return 0;
}

/**
 * Totales de Search Console y búsquedas de los últimos $dias (6 horas en caché): las 100 con más
 * clics y, además, las de $vigilar que aparezcan entre las 1.000 primeras (para saber su posición).
 * Devuelve array( ok, motivo | desde, hasta, clics, impresiones, posicion, busquedas[] ).
 */
function pd_seo_portal_medicion( $dias, $vigilar = array() ) {
	$norm    = function ( $q ) {
		return trim( preg_replace( '/\s+/', ' ', mb_strtolower( (string) $q ) ) );
	};
	$vigilar = array_slice( array_filter( array_map( $norm, (array) $vigilar ) ), 0, 30 );
	$k       = 'pd_seo_portal_med_' . (int) $dias . '_' . md5( implode( '|', $vigilar ) );
	$c = get_transient( $k );
	if ( is_array( $c ) ) {
		return $c;
	}
	if ( ! defined( 'GOOGLESITEKIT_VERSION' ) ) {
		return array( 'ok' => false, 'motivo' => 'Site Kit no está activo en esta web.' );
	}
	$lector = pd_seo_portal_lector();
	if ( ! $lector ) {
		return array( 'ok' => false, 'motivo' => 'Ningún administrador ha conectado Site Kit con Google.' );
	}
	$antes = get_current_user_id();
	wp_set_current_user( $lector );
	try {
		$evol = pd_seo_medicion_leer( array( 'informe' => 'evolucion', 'dias' => $dias ) );
		$busq = is_wp_error( $evol ) ? $evol : pd_seo_sitekit_pedir(
			'search-console/data/searchanalytics',
			array( 'startDate' => $evol['desde'], 'endDate' => $evol['hasta'], 'dimensions' => 'query', 'limit' => 1000 )
		);
	} finally {
		wp_set_current_user( $antes );
	}
	if ( is_wp_error( $busq ) ) {
		$r = array( 'ok' => false, 'motivo' => $busq->get_error_message() );
		set_transient( $k, $r, HOUR_IN_SECONDS );
		return $r;
	}
	$clics = 0;
	$impr  = 0;
	$pos   = 0;
	foreach ( $evol['filas'] as $f ) {
		$clics += $f['clics'];
		$impr  += $f['impresiones'];
		$pos   += $f['posicion'] * $f['impresiones'];
	}
	$filas = array();
	foreach ( (array) $busq as $i => $f ) {
		$f = (array) $f;
		$q = isset( $f['keys'][0] ) ? (string) $f['keys'][0] : '';
		if ( '' === $q || ( $i >= 100 && ! in_array( $norm( $q ), $vigilar, true ) ) ) {
			continue;
		}
		$filas[] = array(
			'consulta'    => $q,
			'clics'       => isset( $f['clicks'] ) ? (int) $f['clicks'] : 0,
			'impresiones' => isset( $f['impressions'] ) ? (int) $f['impressions'] : 0,
			'posicion'    => isset( $f['position'] ) ? round( (float) $f['position'], 1 ) : 0,
		);
	}
	$r = array(
		'ok'          => true,
		'desde'       => $evol['desde'],
		'hasta'       => $evol['hasta'],
		'clics'       => $clics,
		'impresiones' => $impr,
		'posicion'    => $impr ? round( $pos / $impr, 1 ) : 0,
		'busquedas'   => $filas,
	);
	set_transient( $k, $r, 6 * HOUR_IN_SECONDS );
	return $r;
}
