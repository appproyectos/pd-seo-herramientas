<?php
/**
 * Red de seguridad.
 *
 * Cada cambio pasa por pd_seo_transaccion():
 *   1. Comprueba la portada y las páginas afectadas ANTES del cambio (línea base).
 *   2. Guarda una copia de todo lo que va a tocar.
 *   3. Aplica el cambio protegido: si PHP da un error fatal a mitad, se restaura la copia.
 *   4. Limpia cachés y vuelve a comprobar las páginas.
 *   5. Si alguna empeora (error 500, error crítico, 404 donde antes había página,
 *      página casi vacía…), restaura la copia en el acto y lo apunta como «revertido-auto».
 *   6. Si todo va bien, programa dos revisiones más (a los 5 y a los 60 minutos).
 *      Si en esas revisiones la página falla, se deshace solo y se avisa por correo.
 *   7. Si una visita real provoca un error fatal en las 24 h siguientes a un cambio,
 *      se lanza una revisión inmediata.
 *   8. Tres reversiones automáticas en una hora ponen las herramientas en pausa.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * Pausa de seguridad
 * ---------------------------------------------------------------------- */

function pd_seo_en_pausa() {
	$p = get_option( PD_SEO_PAUSA );
	return is_array( $p ) && ! empty( $p['activa'] ) ? $p : false;
}

function pd_seo_poner_pausa( $activa, $motivo = '' ) {
	update_option( PD_SEO_PAUSA, array( 'activa' => (bool) $activa, 'motivo' => sanitize_text_field( $motivo ), 'fecha' => current_time( 'mysql' ) ), false );
	if ( ! $activa ) {
		delete_option( 'pd_seo_fallos' );
	}
}

/** Cuenta una reversión automática; con 3 en una hora, pausa. */
function pd_seo_contar_fallo() {
	$f   = (array) get_option( 'pd_seo_fallos', array() );
	$f[] = time();
	$f   = array_values( array_filter( $f, function ( $t ) { return $t > time() - HOUR_IN_SECONDS; } ) );
	update_option( 'pd_seo_fallos', $f, false );
	if ( count( $f ) >= 3 ) {
		pd_seo_poner_pausa( true, 'Tres cambios deshechos automáticamente en una hora. Revisa la web antes de seguir.' );
		pd_seo_avisar( 'Herramientas SEO en pausa', "Se han deshecho automáticamente tres cambios en una hora y las herramientas se han puesto en pausa.\nNo se aplicará ningún cambio más hasta quitar la pausa en Herramientas > PD SEO." );
	}
}

/** Aviso por correo al administrador de la web. */
function pd_seo_avisar( $asunto, $texto ) {
	$texto .= "\n\nWeb: " . home_url( '/' ) . "\nHistorial: " . admin_url( 'tools.php?page=pd-seo' ) . "\n\nPD SEO Herramientas · Proyectos Digitales";
	wp_mail( get_option( 'admin_email' ), '[' . wp_parse_url( home_url(), PHP_URL_HOST ) . '] ' . $asunto, $texto );
	update_option( 'pd_seo_aviso', array( 'asunto' => $asunto, 'texto' => $texto, 'fecha' => current_time( 'mysql' ) ), false );
}

/* -------------------------------------------------------------------------
 * Comprobación de páginas
 * ---------------------------------------------------------------------- */

/**
 * Pide una página al propio servidor sin seguir redirecciones.
 * $con_param añade un parámetro para saltarse la caché.
 */
function pd_seo_comprobar( $url, $con_param = true ) {
	static $ultima = 0;
	// Peticiones de una en una y con pausa, para no disparar el cortafuegos del servidor.
	$espera = 0.4 - ( microtime( true ) - $ultima );
	if ( $espera > 0 ) {
		usleep( (int) ( $espera * 1000000 ) );
	}
	$pedir = $con_param ? add_query_arg( 'pd_seo_chk', wp_rand( 100000, 999999 ), $url ) : $url;
	$r     = wp_remote_get(
		$pedir,
		array(
			'timeout'     => 25,
			'redirection' => 0,
			'sslverify'   => false,
			'user-agent'  => 'PD-SEO-Comprobacion/' . PD_SEO_VER . '; ' . home_url( '/' ),
			'headers'     => array( 'Cache-Control' => 'no-cache' ),
		)
	);
	$ultima = microtime( true );
	if ( is_wp_error( $r ) ) {
		return array( 'url' => $url, 'codigo' => 0, 'bytes' => 0, 'fatal' => false, 'error' => $r->get_error_message(), 'destino' => '' );
	}
	$cuerpo = (string) wp_remote_retrieve_body( $r );
	return array(
		'url'     => $url,
		'codigo'  => (int) wp_remote_retrieve_response_code( $r ),
		'bytes'   => strlen( $cuerpo ),
		'fatal'   => pd_seo_tiene_error( $cuerpo ),
		'error'   => '',
		'destino' => (string) wp_remote_retrieve_header( $r, 'location' ),
		'cuerpo'  => $cuerpo,
	);
}

/** ¿El HTML muestra un error de PHP o de WordPress? */
function pd_seo_tiene_error( $html ) {
	$marcas = array( 'There has been a critical error', 'Ha habido un error crítico', 'Error establishing a database connection', 'Error al establecer una conexión con la base de datos', '<b>Fatal error</b>', 'Fatal error: ', '<b>Parse error</b>', 'Parse error: syntax error', 'Uncaught Error', 'Uncaught Exception' );
	foreach ( $marcas as $m ) {
		if ( false !== stripos( $html, $m ) ) {
			return true;
		}
	}
	return false;
}

/** Resumen sin el cuerpo, para guardar y devolver. */
function pd_seo_resumen( $c ) {
	unset( $c['cuerpo'] );
	return $c;
}

/** ¿Está bien la página? */
function pd_seo_ok( $c ) {
	return empty( $c['error'] ) && empty( $c['fatal'] ) && $c['codigo'] >= 200 && $c['codigo'] < 400;
}

/**
 * Compara antes y después. Devuelve el motivo si la página ha empeorado o '' si no.
 * Solo cuenta como fallo lo que estaba bien y ha dejado de estarlo.
 */
function pd_seo_empeora( $antes, $despues ) {
	if ( ! pd_seo_ok( $antes ) ) {
		return '';
	}
	if ( ! empty( $despues['error'] ) ) {
		return 'no responde (' . $despues['error'] . ')';
	}
	if ( ! empty( $despues['fatal'] ) ) {
		return 'muestra un error de PHP o de WordPress';
	}
	if ( $despues['codigo'] >= 500 ) {
		return 'devuelve error ' . $despues['codigo'];
	}
	if ( 200 === (int) $antes['codigo'] && in_array( (int) $despues['codigo'], array( 404, 410, 403, 401 ), true ) ) {
		return 'antes cargaba y ahora devuelve ' . $despues['codigo'];
	}
	if ( 200 === (int) $antes['codigo'] && 200 === (int) $despues['codigo'] && $antes['bytes'] > 5000 && $despues['bytes'] < $antes['bytes'] * 0.4 ) {
		return sprintf( 'ha quedado casi vacía (%d bytes antes, %d después)', $antes['bytes'], $despues['bytes'] );
	}
	return '';
}

/* -------------------------------------------------------------------------
 * Copias de seguridad por tipo de objeto
 * ---------------------------------------------------------------------- */

/** Foto del estado actual de un objeto: post, adjunto, redirección o robots. */
function pd_seo_foto_objeto( $o ) {
	$id = isset( $o['id'] ) ? (int) $o['id'] : 0;
	switch ( $o['tipo'] ) {
		case 'post':
			$p = get_post( $id );
			if ( ! $p ) {
				return null;
			}
			return array(
				'post_title'   => $p->post_title,
				'post_content' => $p->post_content,
				'post_excerpt' => $p->post_excerpt,
				'post_status'  => $p->post_status,
				'elementor'    => (string) get_post_meta( $id, '_elementor_data', true ),
				'categorias'   => 'post' === $p->post_type ? wp_get_post_categories( $id ) : null,
				'rank_math'    => pd_seo_rank_math( $id ),
			);
		case 'adjunto':
			return array( 'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		case 'redireccion':
			return $id ? pd_seo_redir_fila( $id ) : null;
		case 'robots':
			$f = ABSPATH . 'robots.txt';
			return array( 'existe' => file_exists( $f ), 'contenido' => file_exists( $f ) ? (string) file_get_contents( $f ) : '' );
	}
	return null;
}

/** Huella del estado de un objeto para saber si alguien lo ha cambiado después. */
function pd_seo_huella( $o ) {
	return md5( maybe_serialize( pd_seo_foto_objeto( $o ) ) );
}

/** Devuelve un objeto a la foto guardada. */
function pd_seo_restaurar_objeto( $o, $foto ) {
	global $wpdb;
	$id = isset( $o['id'] ) ? (int) $o['id'] : 0;
	switch ( $o['tipo'] ) {
		case 'post':
			if ( ! is_array( $foto ) || ! get_post( $id ) ) {
				return;
			}
			// Sin filtros kses: la restauración puede ejecutarse sin usuario (cron) y no debe recortar el contenido.
			kses_remove_filters();
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $id,
						'post_title'   => $foto['post_title'],
						'post_content' => $foto['post_content'],
						'post_excerpt' => $foto['post_excerpt'],
						'post_status'  => $foto['post_status'],
					)
				)
			);
			kses_init_filters();
			if ( '' === $foto['elementor'] ) {
				delete_post_meta( $id, '_elementor_data' );
			} elseif ( (string) get_post_meta( $id, '_elementor_data', true ) !== $foto['elementor'] ) {
				update_post_meta( $id, '_elementor_data', wp_slash( $foto['elementor'] ) );
			}
			if ( is_array( $foto['categorias'] ) ) {
				wp_set_post_categories( $id, $foto['categorias'], false );
			}
			foreach ( (array) $foto['rank_math'] as $k => $v ) {
				if ( '' === $v || null === $v || array() === $v ) {
					delete_post_meta( $id, $k );
				} else {
					update_post_meta( $id, $k, $v );
				}
			}
			pd_seo_limpiar_cache( $id );
			return;
		case 'adjunto':
			if ( '' === $foto['alt'] ) {
				delete_post_meta( $id, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $id, '_wp_attachment_image_alt', $foto['alt'] );
			}
			return;
		case 'redireccion':
			$tabla = pd_seo_redir_tabla();
			if ( ! $tabla || ! $id ) {
				return;
			}
			if ( null === $foto ) {
				$wpdb->delete( $tabla, array( 'id' => $id ) ); // No existía antes del cambio.
			} else {
				$fila = $foto;
				unset( $fila['id'] );
				$wpdb->update( $tabla, $fila, array( 'id' => $id ) );
			}
			pd_seo_redir_limpiar_cache( $id );
			return;
		case 'robots':
			$f = ABSPATH . 'robots.txt';
			if ( $foto['existe'] ) {
				file_put_contents( $f, $foto['contenido'] );
			} elseif ( file_exists( $f ) ) {
				unlink( $f );
			}
			return;
	}
}

/** Restaura todos los objetos de una transacción (en orden inverso). */
function pd_seo_restaurar_tx( $tx ) {
	foreach ( array_reverse( array_keys( $tx->objetos ), true ) as $i ) {
		pd_seo_restaurar_objeto( $tx->objetos[ $i ], $tx->fotos[ $i ] );
	}
}

/** Si PHP muere a mitad de un cambio, restaura la copia. */
function pd_seo_guardia_fatal() {
	static $puesta = false;
	if ( $puesta ) {
		return;
	}
	$puesta = true;
	register_shutdown_function(
		function () {
			$tx = isset( $GLOBALS['pd_seo_tx'] ) ? $GLOBALS['pd_seo_tx'] : null;
			if ( ! $tx ) {
				return;
			}
			$e = error_get_last();
			if ( ! $e || ! in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
				return;
			}
			pd_seo_restaurar_tx( $tx );
			pd_seo_apuntar( $tx, 'revertido-auto', 'Error fatal durante el cambio: ' . $e['message'] );
			pd_seo_contar_fallo();
		}
	);
}

/* -------------------------------------------------------------------------
 * Transacción
 * ---------------------------------------------------------------------- */

/**
 * Aplica un cambio con comprobación previa y posterior y reversión automática.
 *
 * $args:
 *   accion, detalle       Para el historial.
 *   objetos               Lista de array( 'tipo' => post|adjunto|redireccion|robots, 'id' => int ).
 *   urls                  Páginas a comprobar (la portada se añade sola salvo comprobar_inicio=false).
 *   aplicar               function( $tx ) que hace el cambio. Puede añadir ids a $tx->objetos.
 *   verificar             Opcional: function( $tx, $resultado ) que devuelve '' o el motivo del fallo.
 *   no_comprobar_despues  URLs que dejan de existir a propósito (p. ej. al pasar a borrador).
 *   linea_base            Comprobaciones previas ya hechas (url => resultado) para no repetirlas.
 *   comprobar_inicio      true por defecto.
 */
function pd_seo_transaccion( $args ) {
	$args = wp_parse_args(
		$args,
		array(
			'accion'               => '',
			'detalle'              => '',
			'objetos'              => array(),
			'urls'                 => array(),
			'aplicar'              => null,
			'verificar'            => null,
			'no_comprobar_despues' => array(),
			'linea_base'           => array(),
			'comprobar_inicio'     => true,
		)
	);
	$pausa = pd_seo_en_pausa();
	if ( $pausa ) {
		return new WP_Error( 'pd_seo_pausa', 'Las herramientas están en pausa de seguridad: ' . $pausa['motivo'] );
	}

	$inicio = home_url( '/' );
	$urls   = $args['urls'];
	if ( $args['comprobar_inicio'] ) {
		array_unshift( $urls, $inicio );
	}
	$urls = array_values( array_unique( array_filter( $urls ) ) );

	// 1. Línea base.
	$antes = array();
	foreach ( $urls as $u ) {
		$antes[ $u ] = isset( $args['linea_base'][ $u ] ) ? $args['linea_base'][ $u ] : pd_seo_resumen( pd_seo_comprobar( $u ) );
	}
	$ref = $args['comprobar_inicio'] ? $antes[ $inicio ] : ( $urls ? $antes[ $urls[0] ] : pd_seo_resumen( pd_seo_comprobar( $inicio ) ) );
	if ( ! empty( $ref['error'] ) && ! defined( 'PD_SEO_SIN_COMPROBACION' ) ) {
		return new WP_Error( 'pd_seo_sin_comprobacion', 'El servidor no puede comprobar su propia web (' . $ref['error'] . '). Sin comprobación no aplico cambios.' );
	}

	// 2. Copias.
	$tx           = new stdClass();
	$tx->accion   = $args['accion'];
	$tx->detalle  = $args['detalle'];
	$tx->objetos  = array_values( $args['objetos'] );
	$tx->fotos    = array();
	$tx->urls     = $urls;
	$tx->antes    = $antes;
	foreach ( $tx->objetos as $i => $o ) {
		$tx->fotos[ $i ] = pd_seo_foto_objeto( $o );
	}

	// 3. Cambio protegido.
	$GLOBALS['pd_seo_tx'] = $tx;
	pd_seo_guardia_fatal();
	try {
		$r = call_user_func( $args['aplicar'], $tx );
	} catch ( Throwable $e ) {
		$r = new WP_Error( 'pd_seo_excepcion', 'Error al aplicar: ' . $e->getMessage() );
	}
	if ( is_wp_error( $r ) ) {
		pd_seo_restaurar_tx( $tx );
		$GLOBALS['pd_seo_tx'] = null;
		return $r;
	}

	// 4. Cachés.
	foreach ( $tx->objetos as $o ) {
		if ( 'post' === $o['tipo'] ) {
			pd_seo_limpiar_cache( $o['id'] );
		}
	}

	// 5. Comprobación posterior.
	$despues = array();
	$fallos  = array();
	foreach ( $urls as $u ) {
		if ( in_array( $u, (array) $args['no_comprobar_despues'], true ) ) {
			continue;
		}
		$despues[ $u ] = pd_seo_resumen( pd_seo_comprobar( $u ) );
		$m             = pd_seo_empeora( $antes[ $u ], $despues[ $u ] );
		if ( $m ) {
			$fallos[] = $u . ' ' . $m;
		}
	}
	if ( ! $fallos && is_callable( $args['verificar'] ) ) {
		try {
			$v = call_user_func( $args['verificar'], $tx, $r );
		} catch ( Throwable $e ) {
			$v = 'error al verificar: ' . $e->getMessage();
		}
		if ( is_string( $v ) && '' !== $v ) {
			$fallos[] = $v;
		}
	}
	$GLOBALS['pd_seo_tx'] = null;

	// 6a. Algo ha ido mal: se restaura en el acto.
	if ( $fallos ) {
		pd_seo_restaurar_tx( $tx );
		$motivo = implode( ' | ', $fallos );
		$n      = pd_seo_apuntar( $tx, 'revertido-auto', $motivo );
		pd_seo_contar_fallo();
		$tras = array();
		foreach ( $urls as $u ) {
			$tras[ $u ] = pd_seo_resumen( pd_seo_comprobar( $u ) );
		}
		return new WP_Error( 'pd_seo_revertido', 'El cambio empeoraba la web y se ha deshecho solo: ' . $motivo, array( 'cambio' => $n, 'comprobacion_tras_deshacer' => $tras ) );
	}

	// 6b. Todo bien: se apunta y se programan las revisiones.
	$n = pd_seo_apuntar( $tx, 'aplicado', '' );
	wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'pd_seo_vigilar', array( $n, 1 ) );
	wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'pd_seo_vigilar', array( $n, 2 ) );
	return array( 'ok' => true, 'cambio' => $n, 'resultado' => $r, 'comprobacion' => $despues );
}

/* -------------------------------------------------------------------------
 * Historial
 * ---------------------------------------------------------------------- */

function pd_seo_log() {
	$l = get_option( PD_SEO_LOG, array() );
	return is_array( $l ) ? $l : array();
}

/** Apunta un cambio con su copia. Devuelve su número. */
function pd_seo_apuntar( $tx, $estado, $motivo ) {
	$log = pd_seo_log();
	$n   = $log ? (int) max( array_column( $log, 'n' ) ) + 1 : 1;
	$huellas = array();
	foreach ( $tx->objetos as $i => $o ) {
		$huellas[ $i ] = pd_seo_huella( $o );
	}
	update_option( 'pd_seo_copia_' . $n, array( 'objetos' => $tx->objetos, 'fotos' => $tx->fotos, 'huellas' => $huellas ), false );
	$usuario = wp_get_current_user();
	$log[]   = array(
		'n'       => $n,
		'fecha'   => current_time( 'mysql' ),
		'momento' => time(),
		'usuario' => $usuario && $usuario->exists() ? $usuario->user_login : 'sistema',
		'accion'  => $tx->accion,
		'detalle' => $tx->detalle,
		'objetos' => array_map( function ( $o ) { return $o['tipo'] . ':' . (int) $o['id']; }, $tx->objetos ),
		'urls'    => $tx->urls,
		'antes'   => $tx->antes,
		'estado'  => $estado,
		'motivo'  => $motivo,
	);
	if ( count( $log ) > PD_SEO_MAX_LOG ) {
		$sobran = array_splice( $log, 0, count( $log ) - PD_SEO_MAX_LOG );
		foreach ( $sobran as $s ) {
			delete_option( 'pd_seo_copia_' . $s['n'] );
		}
	}
	update_option( PD_SEO_LOG, $log, false );
	return $n;
}

function pd_seo_entrada( $n ) {
	foreach ( pd_seo_log() as $e ) {
		if ( (int) $e['n'] === (int) $n ) {
			return $e;
		}
	}
	return null;
}

function pd_seo_marcar( $n, $estado, $motivo ) {
	$log = pd_seo_log();
	foreach ( $log as &$e ) {
		if ( (int) $e['n'] === (int) $n ) {
			$e['estado']       = $estado;
			$e['motivo']       = $motivo;
			$e['revertido_en'] = current_time( 'mysql' );
		}
	}
	unset( $e );
	update_option( PD_SEO_LOG, $log, false );
}

/**
 * Deshace el cambio $n. Antes deshace, en orden inverso, los cambios posteriores
 * que tocaron lo mismo. Si alguien editó la página después a mano, no la pisa
 * salvo con $forzar.
 */
function pd_seo_revertir( $n, $estado, $motivo, $forzar = false ) {
	$e = pd_seo_entrada( $n );
	if ( ! $e ) {
		return new WP_Error( 'pd_seo_no_cambio', 'No existe ese cambio en el historial.' );
	}
	if ( 'aplicado' !== $e['estado'] ) {
		return new WP_Error( 'pd_seo_no_aplicado', 'Ese cambio ya no está aplicado (estado: ' . $e['estado'] . ').' );
	}
	$copia = get_option( 'pd_seo_copia_' . (int) $n );
	if ( ! is_array( $copia ) ) {
		return new WP_Error( 'pd_seo_sin_copia', 'No se encuentra la copia de ese cambio.' );
	}
	$deshechos = array();

	// Cambios posteriores sobre lo mismo, del más reciente al más antiguo.
	$posteriores = array_filter(
		pd_seo_log(),
		function ( $x ) use ( $e ) {
			return (int) $x['n'] > (int) $e['n'] && 'aplicado' === $x['estado'] && array_intersect( $x['objetos'], $e['objetos'] );
		}
	);
	usort( $posteriores, function ( $a, $b ) { return (int) $b['n'] - (int) $a['n']; } );
	foreach ( $posteriores as $x ) {
		$r = pd_seo_revertir( $x['n'], 'deshecho-en-cadena', 'Deshecho para poder deshacer el cambio ' . (int) $n, $forzar );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$deshechos = array_merge( $deshechos, $r );
	}

	// ¿Alguien lo ha editado después a mano?
	if ( ! $forzar ) {
		foreach ( $copia['objetos'] as $i => $o ) {
			if ( isset( $copia['huellas'][ $i ] ) && pd_seo_huella( $o ) !== $copia['huellas'][ $i ] ) {
				return new WP_Error( 'pd_seo_editado', sprintf( 'El objeto %s se ha modificado después del cambio %d (a mano o con otra herramienta). No lo deshago para no perder esa edición.', $o['tipo'] . ':' . (int) $o['id'], (int) $n ) );
			}
		}
	}

	$tx          = new stdClass();
	$tx->objetos = $copia['objetos'];
	$tx->fotos   = $copia['fotos'];
	pd_seo_restaurar_tx( $tx );
	pd_seo_marcar( $n, $estado, $motivo );
	$deshechos[] = (int) $n;
	return $deshechos;
}

/* -------------------------------------------------------------------------
 * Vigilante: revisiones a los 5 y 60 minutos, y tras errores fatales
 * ---------------------------------------------------------------------- */

add_action( 'pd_seo_vigilar', 'pd_seo_vigilar', 10, 2 );
function pd_seo_vigilar( $n, $vuelta = 1 ) {
	$e = pd_seo_entrada( $n );
	if ( ! $e || 'aplicado' !== $e['estado'] ) {
		return array( 'cambio' => (int) $n, 'estado' => $e ? $e['estado'] : 'no existe' );
	}
	$fallan = array();
	foreach ( (array) $e['urls'] as $u ) {
		if ( ! isset( $e['antes'][ $u ] ) ) {
			continue;
		}
		$m = pd_seo_empeora( $e['antes'][ $u ], pd_seo_comprobar( $u ) );
		if ( $m ) {
			$fallan[ $u ] = $m;
		}
	}
	if ( $fallan ) {
		// Segunda comprobación para descartar un fallo pasajero del servidor.
		sleep( 15 );
		foreach ( array_keys( $fallan ) as $u ) {
			if ( ! pd_seo_empeora( $e['antes'][ $u ], pd_seo_comprobar( $u ) ) ) {
				unset( $fallan[ $u ] );
			}
		}
	}
	if ( ! $fallan ) {
		return array( 'cambio' => (int) $n, 'estado' => 'bien' );
	}
	$motivo = array();
	foreach ( $fallan as $u => $m ) {
		$motivo[] = $u . ' ' . $m;
	}
	$motivo = implode( ' | ', $motivo );
	$r      = pd_seo_revertir( $n, 'revertido-vigilante', $motivo );
	if ( is_wp_error( $r ) ) {
		// No se puede deshacer sin pisar ediciones posteriores: se pausa y se avisa.
		pd_seo_poner_pausa( true, 'Una página falla tras el cambio ' . (int) $n . ' y no se ha podido deshacer solo: ' . $r->get_error_message() );
		pd_seo_avisar( 'Una página falla y necesita revisión', "La revisión automática ha detectado: $motivo\n\nNo se ha deshecho solo porque: " . $r->get_error_message() );
		return array( 'cambio' => (int) $n, 'estado' => 'falla-sin-deshacer', 'motivo' => $motivo );
	}
	pd_seo_contar_fallo();
	pd_seo_avisar( 'Cambio deshecho automáticamente', "La revisión automática ($vuelta) ha detectado: $motivo\n\nSe han deshecho los cambios: " . implode( ', ', $r ) . '.' );
	return array( 'cambio' => (int) $n, 'estado' => 'revertido', 'deshechos' => $r, 'motivo' => $motivo );
}

/** Revisa todos los cambios aplicados en las últimas 24 horas. */
add_action( 'pd_seo_vigilar_todo', 'pd_seo_vigilar_todo' );
function pd_seo_vigilar_todo() {
	$out = array();
	$log = array_reverse( pd_seo_log() );
	foreach ( $log as $e ) {
		if ( 'aplicado' === $e['estado'] && (int) $e['momento'] > time() - DAY_IN_SECONDS ) {
			$out[] = pd_seo_vigilar( $e['n'], 'manual' );
		}
	}
	return $out;
}

/** Si una visita real acaba en error fatal poco después de un cambio, revisión inmediata. */
add_action(
	'shutdown',
	function () {
		if ( is_admin() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$e = error_get_last();
		if ( ! $e || ! in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
			return;
		}
		try {
			$reciente = false;
			foreach ( pd_seo_log() as $x ) {
				if ( 'aplicado' === $x['estado'] && (int) $x['momento'] > time() - DAY_IN_SECONDS ) {
					$reciente = true;
					break;
				}
			}
			if ( $reciente && ! wp_next_scheduled( 'pd_seo_vigilar_todo' ) ) {
				wp_schedule_single_event( time(), 'pd_seo_vigilar_todo' );
			}
		} catch ( Throwable $t ) {
			return;
		}
	},
	0
);
