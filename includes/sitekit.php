<?php
/**
 * Search Console y Analytics a través de Site Kit (el plugin oficial de Google).
 *
 * No se guarda ninguna clave: se usa la conexión de Google que ya tiene Site Kit en la web.
 * La conexión con la cuenta de Google hay que hacerla a mano en WordPress (Google exige que
 * una persona inicie sesión y lo autorice); aquí solo se instala Site Kit, se dice qué falta
 * y, una vez conectado, se leen los datos.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Estado de Site Kit en esta web y qué queda por hacer a mano. */
function pd_seo_sitekit_estado() {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$archivo   = 'google-site-kit/google-site-kit.php';
	$instalado = file_exists( WP_PLUGIN_DIR . '/' . $archivo );
	$activo    = defined( 'GOOGLESITEKIT_VERSION' );
	$gsc       = (array) get_option( 'googlesitekit_search-console_settings', array() );
	$ga4       = (array) get_option( 'googlesitekit_analytics-4_settings', array() );
	$token     = $activo ? get_user_option( 'googlesitekit_access_token' ) : '';

	$falta = array();
	if ( ! $instalado ) {
		$falta[] = 'Instalar Site Kit (lo hace «preparar-medicion» con simular=false).';
	} elseif ( ! $activo ) {
		$falta[] = 'Activar Site Kit (lo hace «preparar-medicion» con simular=false).';
	}
	if ( empty( $gsc['propertyID'] ) ) {
		$falta[] = 'A mano: Site Kit > iniciar sesión con Google y conectar Search Console.';
	}
	if ( empty( $ga4['propertyID'] ) ) {
		$falta[] = 'A mano: Site Kit > Ajustes > conectar Analytics y elegir la propiedad.';
	}
	if ( $activo && empty( $token ) ) {
		$falta[] = 'El usuario con el que entra Claude no ha iniciado sesión con Google en Site Kit: los datos solo los puede leer un usuario conectado.';
	}
	return array(
		'instalado'       => $instalado,
		'activo'          => $activo,
		'version'         => $activo ? GOOGLESITEKIT_VERSION : '',
		'search_console'  => ! empty( $gsc['propertyID'] ) ? $gsc['propertyID'] : '',
		'analytics'       => ! empty( $ga4['propertyID'] ) ? $ga4['propertyID'] : '',
		'id_medicion'     => ! empty( $ga4['measurementID'] ) ? $ga4['measurementID'] : '',
		'usuario_conectado' => ! empty( $token ),
		'falta'           => $falta,
	);
}

/** Instala y activa Site Kit si falta. La conexión con Google queda siempre para una persona. */
function pd_seo_preparar_medicion( $in ) {
	$e = pd_seo_sitekit_estado();
	if ( $e['activo'] ) {
		return array( 'hecho' => 'Site Kit ya está activo: no hay nada que instalar.', 'estado' => $e );
	}
	$r = pd_seo_instalar_plugin(
		array(
			'origen'  => 'wordpress',
			'slug'    => 'google-site-kit',
			'activar' => true,
			'simular' => ! isset( $in['simular'] ) || (bool) $in['simular'],
		)
	);
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	return array( 'instalacion' => $r, 'estado' => pd_seo_sitekit_estado() );
}

/** Pide un dato a Site Kit por su API interna, con el usuario actual. */
function pd_seo_sitekit_pedir( $ruta, $params ) {
	if ( ! defined( 'GOOGLESITEKIT_VERSION' ) ) {
		return new WP_Error( 'pd_seo_sitekit', 'Site Kit no está activo en esta web. Usa «preparar-medicion».' );
	}
	$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/' . $ruta );
	$req->set_query_params( $params );
	$res = rest_do_request( $req );
	if ( $res->is_error() ) {
		$err = $res->as_error();
		return new WP_Error( 'pd_seo_sitekit', 'Site Kit no devuelve datos: ' . $err->get_error_message() );
	}
	return $res->get_data();
}

/**
 * Lee datos de Search Console o Analytics.
 * $in: informe (busquedas|paginas|evolucion|visitas|canales), dias (7 a 480), limite (1 a 100).
 */
function pd_seo_medicion_leer( $in ) {
	$informe = isset( $in['informe'] ) ? sanitize_key( $in['informe'] ) : 'busquedas';
	$dias    = isset( $in['dias'] ) ? max( 7, min( 480, (int) $in['dias'] ) ) : 28;
	$limite  = isset( $in['limite'] ) ? max( 1, min( 100, (int) $in['limite'] ) ) : 25;
	// Search Console lleva unos dos días de retraso.
	$fin    = gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS );
	$inicio = gmdate( 'Y-m-d', time() - ( $dias + 1 ) * DAY_IN_SECONDS );
	$base   = array( 'informe' => $informe, 'desde' => $inicio, 'hasta' => $fin );

	$gsc = array( 'busquedas' => 'query', 'paginas' => 'page', 'evolucion' => 'date' );
	if ( isset( $gsc[ $informe ] ) ) {
		$d = pd_seo_sitekit_pedir(
			'search-console/data/searchanalytics',
			array( 'startDate' => $inicio, 'endDate' => $fin, 'dimensions' => $gsc[ $informe ], 'limit' => 'evolucion' === $informe ? $dias : $limite )
		);
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$filas = array();
		foreach ( (array) $d as $f ) {
			$f       = (array) $f;
			$filas[] = array(
				'clave'        => isset( $f['keys'][0] ) ? $f['keys'][0] : '',
				'clics'        => isset( $f['clicks'] ) ? (int) $f['clicks'] : 0,
				'impresiones'  => isset( $f['impressions'] ) ? (int) $f['impressions'] : 0,
				'ctr'          => isset( $f['ctr'] ) ? round( 100 * (float) $f['ctr'], 2 ) : 0,
				'posicion'     => isset( $f['position'] ) ? round( (float) $f['position'], 1 ) : 0,
			);
		}
		return $base + array( 'origen' => 'Search Console', 'filas' => $filas );
	}

	if ( 'visitas' === $informe || 'canales' === $informe ) {
		$d = pd_seo_sitekit_pedir(
			'analytics-4/data/report',
			array(
				'startDate'  => $inicio,
				'endDate'    => $fin,
				'metrics'    => array( array( 'name' => 'sessions' ), array( 'name' => 'totalUsers' ), array( 'name' => 'screenPageViews' ) ),
				'dimensions' => array( 'visitas' === $informe ? 'date' : 'sessionDefaultChannelGroup' ),
				'limit'      => 'visitas' === $informe ? $dias : $limite,
			)
		);
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$d     = json_decode( wp_json_encode( $d ), true );
		$filas = array();
		foreach ( isset( $d['rows'] ) ? (array) $d['rows'] : array() as $f ) {
			$m       = isset( $f['metricValues'] ) ? $f['metricValues'] : array();
			$filas[] = array(
				'clave'    => isset( $f['dimensionValues'][0]['value'] ) ? $f['dimensionValues'][0]['value'] : '',
				'sesiones' => isset( $m[0]['value'] ) ? (int) $m[0]['value'] : 0,
				'usuarios' => isset( $m[1]['value'] ) ? (int) $m[1]['value'] : 0,
				'paginas_vistas' => isset( $m[2]['value'] ) ? (int) $m[2]['value'] : 0,
			);
		}
		return $base + array( 'origen' => 'Analytics', 'filas' => $filas );
	}
	return new WP_Error( 'pd_seo_informe', 'Informe no válido: busquedas, paginas, evolucion (Search Console), visitas o canales (Analytics).' );
}
