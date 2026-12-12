<?php
/**
 * Actualizaciones de plugins, temas y WordPress desde el MCP o el panel de la flota.
 *
 * Se actualiza de uno en uno y se comprueba la portada antes y después de cada uno:
 * si la portada empeora, se para ahí y se avisa. WordPress no permite volver a la
 * versión anterior, así que no se deshace: si el culpable es un plugin, se desactiva para
 * que la web vuelva a cargar y se deja para que lo vea una persona.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carga lo que WordPress necesita para consultar y aplicar actualizaciones. */
function pd_seo_act_cargar() {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/theme.php';
	require_once ABSPATH . 'wp-admin/includes/update.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
}

/** Actualización de WordPress disponible: array( version, tipo ) o false. Tipo: menor (misma rama) o mayor. */
function pd_seo_act_nucleo() {
	$actual = get_bloginfo( 'version' );
	foreach ( (array) get_core_updates() as $u ) {
		if ( isset( $u->response, $u->current ) && 'upgrade' === $u->response && version_compare( $u->current, $actual, '>' ) ) {
			$rama = function ( $v ) {
				$p = explode( '.', (string) $v );
				return $p[0] . '.' . ( isset( $p[1] ) ? $p[1] : '0' );
			};
			return array( 'version' => (string) $u->current, 'tipo' => $rama( $u->current ) === $rama( $actual ) ? 'menor' : 'mayor', 'oferta' => $u );
		}
	}
	return false;
}

/** Plugins con actualización pendiente: archivo => array( nombre, actual, nueva, activo ). */
function pd_seo_act_plugins_pendientes() {
	$out = array();
	$t   = get_site_transient( 'update_plugins' );
	$ins = get_plugins();
	if ( is_object( $t ) && ! empty( $t->response ) ) {
		foreach ( (array) $t->response as $archivo => $u ) {
			if ( ! isset( $ins[ $archivo ] ) ) {
				continue;
			}
			$out[ $archivo ] = array(
				'plugin' => $archivo,
				'nombre' => $ins[ $archivo ]['Name'],
				'actual' => $ins[ $archivo ]['Version'],
				'nueva'  => is_object( $u ) && isset( $u->new_version ) ? (string) $u->new_version : '',
				'activo' => is_plugin_active( $archivo ),
				'con_paquete' => is_object( $u ) && ! empty( $u->package ),
			);
		}
	}
	return $out;
}

/** Temas con actualización pendiente: carpeta => array( nombre, actual, nueva, activo ). */
function pd_seo_act_temas_pendientes() {
	$out = array();
	$t   = get_site_transient( 'update_themes' );
	if ( is_object( $t ) && ! empty( $t->response ) ) {
		foreach ( (array) $t->response as $carpeta => $u ) {
			$tema = wp_get_theme( $carpeta );
			if ( ! $tema->exists() ) {
				continue;
			}
			$u               = (array) $u;
			$out[ $carpeta ] = array(
				'tema'   => $carpeta,
				'nombre' => $tema->get( 'Name' ),
				'actual' => $tema->get( 'Version' ),
				'nueva'  => isset( $u['new_version'] ) ? (string) $u['new_version'] : '',
				'activo' => in_array( $carpeta, array( get_stylesheet(), get_template() ), true ),
				'con_paquete' => ! empty( $u['package'] ),
			);
		}
	}
	return $out;
}

/** Qué hay pendiente de actualizar en esta web. $in: releer (false). */
function pd_seo_actualizaciones_ver( $in ) {
	pd_seo_act_cargar();
	if ( ! empty( $in['releer'] ) ) {
		wp_version_check();
		wp_update_plugins();
		wp_update_themes();
	}
	$n  = pd_seo_act_nucleo();
	$p  = array_values( pd_seo_act_plugins_pendientes() );
	$t  = array_values( pd_seo_act_temas_pendientes() );
	$tp = get_site_transient( 'update_plugins' );
	return array(
		'wordpress' => array(
			'version' => get_bloginfo( 'version' ),
			'nueva'   => $n ? $n['version'] : '',
			'tipo'    => $n ? $n['tipo'] : '',
		),
		'php'                 => PHP_VERSION,
		'plugins'             => $p,
		'temas'               => $t,
		'total_pendientes'    => count( $p ) + count( $t ) + ( $n ? 1 : 0 ),
		'ultima_comprobacion' => is_object( $tp ) && ! empty( $tp->last_checked ) ? wp_date( 'Y-m-d H:i', (int) $tp->last_checked ) : '',
		'bloqueado'           => ! wp_is_file_mod_allowed( 'pd_seo_actualizar' ),
		'pausa'               => (bool) pd_seo_en_pausa(),
	);
}

/** Mensaje de error de una actualización, o '' si fue bien. */
function pd_seo_act_error( $r, $skin ) {
	if ( is_wp_error( $r ) ) {
		return $r->get_error_message();
	}
	if ( is_wp_error( $skin->result ) ) {
		return $skin->result->get_error_message();
	}
	if ( $skin->get_errors()->has_errors() ) {
		return $skin->get_error_messages();
	}
	if ( false === $r || null === $r ) {
		return 'WordPress no ha podido aplicar la actualización (permisos de archivos o descarga).';
	}
	return '';
}

/**
 * Aplica actualizaciones. $in:
 *   tipo     plugins (por defecto) | temas | nucleo
 *   plugins  lista de archivos de plugin (carpeta/archivo.php); vacío = todos los pendientes
 *   temas    lista de carpetas de tema; vacío = todos los pendientes
 *   excluir  lista de plugins o temas que no se tocan
 *   permitir_mayor  false: en «nucleo» solo versiones menores de la misma rama
 *   simular  true por defecto
 */
/** Versión instalada de verdad de un plugin, un tema o WordPress, leída del disco. */
function pd_seo_act_version_real( $tipo, $clave ) {
	if ( 'plugins' === $tipo ) {
		$f = WP_PLUGIN_DIR . '/' . $clave;
		if ( ! is_readable( $f ) ) {
			return '';
		}
		$d = get_file_data( $f, array( 'v' => 'Version' ), 'plugin' );
		return isset( $d['v'] ) ? (string) $d['v'] : '';
	}
	if ( 'temas' === $tipo ) {
		$f = get_theme_root( $clave ) . '/' . $clave . '/style.css';
		if ( ! is_readable( $f ) ) {
			return '';
		}
		$d = get_file_data( $f, array( 'v' => 'Version' ), 'theme' );
		return isset( $d['v'] ) ? (string) $d['v'] : '';
	}
	$f = ABSPATH . WPINC . '/version.php';
	if ( is_readable( $f ) && preg_match( '/\$wp_version\s*=\s*\'([^\']+)\'/', (string) file_get_contents( $f ), $m ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $m[1];
	}
	return '';
}

function pd_seo_actualizar( $in ) {
	pd_seo_act_cargar();
	$simular = ! isset( $in['simular'] ) || (bool) $in['simular'];
	$tipo    = isset( $in['tipo'] ) ? sanitize_key( $in['tipo'] ) : 'plugins';
	$excluir = isset( $in['excluir'] ) && is_array( $in['excluir'] ) ? array_map( 'strval', $in['excluir'] ) : array();

	$caps = array( 'plugins' => 'update_plugins', 'temas' => 'update_themes', 'nucleo' => 'update_core' );
	if ( ! isset( $caps[ $tipo ] ) ) {
		return new WP_Error( 'pd_seo_tipo', 'Tipo no válido: plugins, temas o nucleo.' );
	}
	if ( ! current_user_can( $caps[ $tipo ] ) ) {
		return new WP_Error( 'pd_seo_permiso', 'Este usuario no puede aplicar esas actualizaciones en esta web.' );
	}
	if ( ! wp_is_file_mod_allowed( 'pd_seo_actualizar' ) ) {
		return new WP_Error( 'pd_seo_bloqueado', 'Esta web tiene bloqueadas las actualizaciones desde WordPress (DISALLOW_FILE_MODS).' );
	}
	$pausa = pd_seo_en_pausa();
	if ( $pausa && ! $simular ) {
		return new WP_Error( 'pd_seo_pausa', 'Las herramientas están en pausa de seguridad: ' . $pausa['motivo'] );
	}

	// Qué se va a actualizar.
	$cola = array();
	if ( 'plugins' === $tipo ) {
		$pend  = pd_seo_act_plugins_pendientes();
		$pedir = isset( $in['plugins'] ) && is_array( $in['plugins'] ) && $in['plugins'] ? array_map( 'strval', $in['plugins'] ) : array_keys( $pend );
		foreach ( $pedir as $a ) {
			if ( isset( $pend[ $a ] ) && ! in_array( $a, $excluir, true ) ) {
				$cola[ $a ] = $pend[ $a ];
			}
		}
		// Este plugin, el último: así el resto se actualiza con el código que está en memoria.
		$yo = plugin_basename( PD_SEO_DIR . 'pd-seo-herramientas.php' );
		if ( isset( $cola[ $yo ] ) ) {
			$mio = $cola[ $yo ];
			unset( $cola[ $yo ] );
			$cola[ $yo ] = $mio;
		}
	} elseif ( 'temas' === $tipo ) {
		$pend  = pd_seo_act_temas_pendientes();
		$pedir = isset( $in['temas'] ) && is_array( $in['temas'] ) && $in['temas'] ? array_map( 'strval', $in['temas'] ) : array_keys( $pend );
		foreach ( $pedir as $a ) {
			if ( isset( $pend[ $a ] ) && ! in_array( $a, $excluir, true ) ) {
				$cola[ $a ] = $pend[ $a ];
			}
		}
	} else {
		$n = pd_seo_act_nucleo();
		if ( $n && ( 'menor' === $n['tipo'] || ! empty( $in['permitir_mayor'] ) ) ) {
			$cola['wordpress'] = array( 'nombre' => 'WordPress', 'actual' => get_bloginfo( 'version' ), 'nueva' => $n['version'], 'tipo' => $n['tipo'] );
		} elseif ( $n ) {
			return array( 'simulado' => $simular, 'tipo' => $tipo, 'hechas' => array(), 'nota' => 'Hay una versión mayor de WordPress (' . $n['version'] . '). No la aplico salvo que se pida con permitir_mayor=true.' );
		}
	}

	if ( $simular ) {
		return array(
			'simulado' => true,
			'tipo'     => $tipo,
			'se_actualizarian' => array_values( $cola ),
			'nota'     => $cola ? 'No se ha actualizado nada. Repite con simular=false para aplicarlo.' : 'No hay nada pendiente de ese tipo.',
		);
	}
	if ( ! $cola ) {
		return array( 'simulado' => false, 'tipo' => $tipo, 'hechas' => array(), 'nota' => 'No hay nada pendiente de ese tipo.' );
	}

	if ( get_transient( 'pd_seo_instalando' ) ) {
		return new WP_Error( 'pd_seo_en_curso', 'Hay otra instalación o actualización en curso en esta web; espera unos minutos.' );
	}
	set_transient( 'pd_seo_instalando', 1, 10 * MINUTE_IN_SECONDS );
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	$inicio = home_url( '/' );
	$antes  = pd_seo_resumen( pd_seo_comprobar( $inicio ) );
	if ( ! empty( $antes['error'] ) && ! defined( 'PD_SEO_SIN_COMPROBACION' ) ) {
		delete_transient( 'pd_seo_instalando' );
		return new WP_Error( 'pd_seo_sin_comprobacion', 'El servidor no puede comprobar su propia web (' . $antes['error'] . '). Sin comprobación no actualizo nada.' );
	}

	$hechas   = array();
	$parada   = '';
	$despues  = $antes;
	$ultima   = $antes;
	foreach ( $cola as $clave => $item ) {
		// Tras cada actualización WordPress borra su lista de pendientes: si este elemento ya no está en ella,
		// se vuelve a pedir. Sin esto WordPress lo da por «al día» sin tocarlo.
		if ( 'plugins' === $tipo ) {
			$t = get_site_transient( 'update_plugins' );
			if ( ! is_object( $t ) || empty( $t->response[ $clave ] ) ) {
				wp_update_plugins();
			}
		} elseif ( 'temas' === $tipo ) {
			$t = get_site_transient( 'update_themes' );
			if ( ! is_object( $t ) || empty( $t->response[ $clave ] ) ) {
				wp_update_themes();
			}
		}
		$skin = new WP_Ajax_Upgrader_Skin();
		ob_start();
		if ( 'plugins' === $tipo ) {
			$up  = new Plugin_Upgrader( $skin );
			$res = $up->bulk_upgrade( array( $clave ) );
			$r   = is_array( $res ) && array_key_exists( $clave, $res ) ? $res[ $clave ] : $res;
		} elseif ( 'temas' === $tipo ) {
			$up  = new Theme_Upgrader( $skin );
			$res = $up->bulk_upgrade( array( $clave ) );
			$r   = is_array( $res ) && array_key_exists( $clave, $res ) ? $res[ $clave ] : $res;
		} else {
			$n  = pd_seo_act_nucleo();
			$up = new Core_Upgrader( $skin );
			$r  = $n ? $up->upgrade( $n['oferta'] ) : false;
		}
		ob_end_clean();

		$error = pd_seo_act_error( $r, $skin );
		$fila  = array( 'elemento' => $clave, 'nombre' => $item['nombre'], 'de' => $item['actual'], 'a' => $item['nueva'], 'estado' => $error ? 'error' : 'actualizado', 'motivo' => $error );

		// No se da por hecho: se lee la versión que queda instalada de verdad.
		$real = pd_seo_act_version_real( $tipo, $clave );
		if ( '' !== $real ) {
			$fila['instalada'] = $real;
			if ( ! $error && version_compare( $real, (string) $item['actual'], '<=' ) ) {
				$fila['estado'] = 'sin-cambios';
				$fila['motivo'] = 'WordPress no ha aplicado la actualización: la versión instalada sigue siendo la ' . $real . '.';
			}
		}

		// La portada tras cada actualización: si empeora, se para aquí.
		$despues = pd_seo_resumen( pd_seo_comprobar( $inicio ) );
		$peor    = pd_seo_empeora( $ultima, $despues );
		if ( $peor ) {
			$fila['estado'] = 'portada-peor';
			$fila['motivo'] = trim( $fila['motivo'] . ' La portada empeoró después de este elemento: ' . $peor );
			$parada         = 'Me he parado en «' . $item['nombre'] . '» porque la portada empeoró: ' . $peor . '.';
			// Un plugin recién actualizado que rompe la portada se desactiva (no se borra) para que la web vuelva a cargar.
			if ( 'plugins' === $tipo && is_plugin_active( $clave ) ) {
				deactivate_plugins( $clave );
				$despues             = pd_seo_resumen( pd_seo_comprobar( $inicio ) );
				$fila['desactivado'] = true;
				$fila['portada_tras_desactivar'] = pd_seo_ok( $despues ) && empty( $despues['fatal'] ) ? 'bien' : 'sigue mal';
				$parada             .= ' He desactivado ese plugin (sigue instalado, en la versión nueva); la portada ahora: ' . $fila['portada_tras_desactivar'] . '.';
			} else {
				$parada .= ' No se ha deshecho nada: hay que revisarlo a mano.';
			}
		}
		$hechas[] = $fila;
		pd_seo_plugins_apuntar( array( 'origen' => 'actualizacion-' . $tipo, 'descarga' => '', 'plugin' => $clave, 'version' => $item['nueva'], 'estado' => $fila['estado'], 'motivo' => $fila['motivo'] ) );
		if ( $parada ) {
			pd_seo_avisar( 'Actualización detenida', $parada );
			break;
		}
		$ultima = $despues;
	}
	delete_transient( 'pd_seo_instalando' );

	return array(
		'simulado'        => false,
		'tipo'            => $tipo,
		'hechas'          => $hechas,
		'sin_hacer'       => array_values( array_diff( array_keys( $cola ), array_column( $hechas, 'elemento' ) ) ),
		'detenido'        => $parada,
		'portada_antes'   => $antes,
		'portada_despues' => $despues,
	);
}
