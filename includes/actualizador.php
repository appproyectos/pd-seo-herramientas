<?php
/**
 * Actualización del propio plugin desde las versiones (Releases) de GitHub.
 *
 * El plugin no está en WordPress.org, así que WordPress no sabe cuándo hay versión nueva.
 * Aquí se lee el manifiesto de la última versión publicada en GitHub y se le dice a WordPress:
 * la actualización aparece en Plugins como la de cualquier otro y se instala sola
 * (actualización automática activada por defecto).
 *
 * Cada versión de GitHub lleva dos archivos, que crea sola la acción .github/workflows/version.yml
 * al subir una etiqueta vX.Y.Z:
 *   pd-seo-herramientas.json          { "version": "1.2.1", "requiere": "6.9", "probado": "7.1", "php": "7.4", "novedades": "…" }
 *   pd-seo-herramientas-1.2.1.zip     con la carpeta «pd-seo-herramientas» dentro.
 *
 * Del manifiesto solo se usa el número de versión: la dirección del zip la construye el plugin
 * y siempre apunta al repositorio de la agencia. El repositorio tiene que ser público.
 *
 * En wp-config.php:
 *   define( 'PD_SEO_SIN_AUTO', true );   // esta web no se actualiza sola (sigue avisando en Plugins).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Repositorio de GitHub (propietario/nombre).
if ( ! defined( 'PD_SEO_GITHUB' ) ) {
	define( 'PD_SEO_GITHUB', 'appproyectos/pd-seo-herramientas' );
}

function pd_seo_act_archivo() {
	return plugin_basename( PD_SEO_DIR . 'pd-seo-herramientas.php' );
}

function pd_seo_act_url_manifiesto() {
	return 'https://github.com/' . PD_SEO_GITHUB . '/releases/latest/download/pd-seo-herramientas.json';
}

/** Lee el manifiesto (con caché de 6 horas). Devuelve array( version, url, … ) o array( error ). */
function pd_seo_act_manifiesto( $forzar = false ) {
	$m = get_site_transient( 'pd_seo_manifiesto' );
	if ( ! $forzar && is_array( $m ) ) {
		return $m;
	}
	$m = array( 'error' => '' );
	$r = wp_remote_get( pd_seo_act_url_manifiesto(), array( 'timeout' => 10 ) );
	if ( is_wp_error( $r ) ) {
		$m['error'] = $r->get_error_message();
	} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
		$m['error'] = 'GitHub responde con código ' . (int) wp_remote_retrieve_response_code( $r ) . ' (¿repositorio privado o sin versiones publicadas?).';
	} else {
		$j   = json_decode( wp_remote_retrieve_body( $r ), true );
		$ver = is_array( $j ) && isset( $j['version'] ) ? (string) $j['version'] : '';
		if ( ! preg_match( '/^\d+(\.\d+){1,3}$/', $ver ) ) {
			$m['error'] = 'El manifiesto no es válido (versión).';
		} else {
			$m = array(
				'version'   => $ver,
				'url'       => 'https://github.com/' . PD_SEO_GITHUB . '/releases/download/v' . $ver . '/pd-seo-herramientas-' . $ver . '.zip',
				'requiere'  => isset( $j['requiere'] ) ? sanitize_text_field( $j['requiere'] ) : '',
				'probado'   => isset( $j['probado'] ) ? sanitize_text_field( $j['probado'] ) : '',
				'php'       => isset( $j['php'] ) ? sanitize_text_field( $j['php'] ) : '',
				'novedades' => isset( $j['novedades'] ) ? sanitize_text_field( $j['novedades'] ) : '',
			);
		}
	}
	$m['leido'] = current_time( 'mysql' );
	set_site_transient( 'pd_seo_manifiesto', $m, empty( $m['error'] ) ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
	return $m;
}

/** ¿Se actualiza sola esta web? */
function pd_seo_act_automatica() {
	return ! ( defined( 'PD_SEO_SIN_AUTO' ) && PD_SEO_SIN_AUTO );
}

/** Estado para el MCP. */
function pd_seo_act_estado( $forzar = false ) {
	$m = pd_seo_act_manifiesto( $forzar );
	return array(
		'instalada'         => PD_SEO_VER,
		'disponible'        => isset( $m['version'] ) ? $m['version'] : '',
		'hay_actualizacion' => isset( $m['version'] ) && version_compare( $m['version'], PD_SEO_VER, '>' ),
		'automatica'        => pd_seo_act_automatica(),
		'origen'            => pd_seo_act_url_manifiesto(),
		'ultima_lectura'    => isset( $m['leido'] ) ? $m['leido'] : '',
		'error'             => isset( $m['error'] ) ? $m['error'] : '',
	);
}

// Actualización automática de este plugin (WordPress la deshace solo si tras actualizar la web da error fatal).
add_filter(
	'auto_update_plugin',
	function ( $actualizar, $item ) {
		if ( is_object( $item ) && isset( $item->plugin ) && pd_seo_act_archivo() === $item->plugin ) {
			return pd_seo_act_automatica();
		}
		return $actualizar;
	},
	20,
	2
);

// Decirle a WordPress si hay versión nueva (o que no la hay, para que ofrezca el interruptor de automáticas).
add_filter(
	'pre_set_site_transient_update_plugins',
	function ( $t ) {
		if ( ! is_object( $t ) ) {
			return $t;
		}
		$m = pd_seo_act_manifiesto();
		if ( ! empty( $m['error'] ) || empty( $m['version'] ) ) {
			return $t;
		}
		$archivo = pd_seo_act_archivo();
		$item    = (object) array(
			'id'           => 'github.com/' . PD_SEO_GITHUB,
			'slug'         => 'pd-seo-herramientas',
			'plugin'       => $archivo,
			'new_version'  => $m['version'],
			'url'          => 'https://proyectosdigitales.es/',
			'package'      => $m['url'],
			'requires'     => $m['requiere'],
			'tested'       => $m['probado'],
			'requires_php' => $m['php'],
			'icons'        => array(),
			'banners'      => array(),
		);
		if ( ! isset( $t->response ) || ! is_array( $t->response ) ) {
			$t->response = array();
		}
		if ( ! isset( $t->no_update ) || ! is_array( $t->no_update ) ) {
			$t->no_update = array();
		}
		if ( version_compare( $m['version'], PD_SEO_VER, '>' ) ) {
			$t->response[ $archivo ] = $item;
			unset( $t->no_update[ $archivo ] );
		} else {
			$t->no_update[ $archivo ] = $item;
			unset( $t->response[ $archivo ] );
		}
		return $t;
	}
);

// «Ver detalles» en la pantalla de Plugins.
add_filter(
	'plugins_api',
	function ( $res, $accion, $args ) {
		if ( 'plugin_information' !== $accion || empty( $args->slug ) || 'pd-seo-herramientas' !== $args->slug ) {
			return $res;
		}
		$m = pd_seo_act_manifiesto();
		if ( ! empty( $m['error'] ) || empty( $m['version'] ) ) {
			return $res;
		}
		return (object) array(
			'name'          => 'PD SEO Herramientas',
			'slug'          => 'pd-seo-herramientas',
			'version'       => $m['version'],
			'author'        => 'Proyectos Digitales',
			'homepage'      => 'https://proyectosdigitales.es/',
			'requires'      => $m['requiere'],
			'tested'        => $m['probado'],
			'requires_php'  => $m['php'],
			'download_link' => $m['url'],
			'sections'      => array( 'changelog' => $m['novedades'] ? esc_html( $m['novedades'] ) : 'Sin notas.' ),
		);
	},
	10,
	3
);

// Tras actualizar plugins, volver a leer el manifiesto la próxima vez.
add_action(
	'upgrader_process_complete',
	function () {
		delete_site_transient( 'pd_seo_manifiesto' );
	}
);
