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
	// Solo se piden páginas de la propia web (nunca direcciones externas ni internas del servidor).
	if ( ! pd_seo_url_propia( $url ) ) {
		return array( 'url' => $url, 'codigo' => 0, 'bytes' => 0, 'fatal' => 0, 'error' => 'dirección externa: no se comprueba', 'destino' => '', 'externa' => true );
	}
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
	// Si se agota el tiempo (servidor ocupado regenerando cachés), se espera y se reintenta una vez.
	$inicio = isset( $GLOBALS['pd_seo_inicio'] ) ? (float) $GLOBALS['pd_seo_inicio'] : microtime( true );
	if ( is_wp_error( $r ) && false !== stripos( $r->get_error_message(), 'timed out' ) && ( microtime( true ) - $inicio ) + 50 < 90 ) {
		sleep( 10 );
		$r      = wp_remote_get(
			$pedir,
			array(
				'timeout'     => 40,
				'redirection' => 0,
				'sslverify'   => false,
				'user-agent'  => 'PD-SEO-Comprobacion/' . PD_SEO_VER . '; ' . home_url( '/' ),
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		$ultima = microtime( true );
	}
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

/**
 * Comprueba un destino externo (p. ej. de una redirección) sin exponer nada:
 * wp_safe_remote_head rechaza direcciones internas del servidor y solo se devuelve el código.
 */
function pd_seo_comprobar_externo( $url ) {
	$r      = wp_safe_remote_head( $url, array( 'timeout' => 15, 'redirection' => 3 ) );
	$codigo = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
	if ( in_array( $codigo, array( 0, 403, 405, 501 ), true ) ) {
		// Algunas webs no aceptan HEAD: se prueba con GET leyendo solo el principio.
		$r      = wp_safe_remote_get( $url, array( 'timeout' => 15, 'redirection' => 3, 'limit_response_size' => 2048 ) );
		$codigo = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
	}
	return array( 'codigo' => $codigo );
}

/** ¿La dirección es de esta misma web? */
function pd_seo_url_propia( $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$casa = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	if ( wp_parse_url( $url, PHP_URL_PORT ) !== wp_parse_url( home_url(), PHP_URL_PORT ) ) {
		return false;
	}
	return '' !== $host && preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $casa );
}

/**
 * Cuántas marcas de error de PHP o de WordPress muestra el HTML.
 * Se cuentan (no basta con que aparezcan) para comparar antes y después: así un comentario
 * que contenga «Fatal error» no se confunde con un fallo nuevo.
 */
function pd_seo_tiene_error( $html ) {
	$marcas = array( 'There has been a critical error', 'Ha habido un error crítico', 'Error establishing a database connection', 'Error al establecer una conexión con la base de datos', '<b>Fatal error</b>', 'Fatal error: ', '<b>Parse error</b>', 'Parse error: syntax error', 'Uncaught Error', 'Uncaught Exception' );
	$n      = 0;
	foreach ( $marcas as $m ) {
		$n += substr_count( strtolower( $html ), strtolower( $m ) );
	}
	return $n;
}

/** Resumen sin el cuerpo, para guardar y devolver. */
function pd_seo_resumen( $c ) {
	unset( $c['cuerpo'] );
	return $c;
}

/** ¿Está bien la página? */
function pd_seo_ok( $c ) {
	return empty( $c['error'] ) && $c['codigo'] >= 200 && $c['codigo'] < 400;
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
	// En el historial de la 1.0.3 «fatal» era sí/no: si ya había errores antes, no se puede comparar el recuento.
	$antes_fatal = isset( $antes['fatal'] ) ? $antes['fatal'] : 0;
	$antes_fatal = is_bool( $antes_fatal ) ? ( $antes_fatal ? PHP_INT_MAX : 0 ) : (int) $antes_fatal;
	if ( (int) $despues['fatal'] > $antes_fatal ) {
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
			$foto = array(
				'post_title'   => $p->post_title,
				'post_content' => $p->post_content,
				'post_excerpt' => $p->post_excerpt,
				'post_status'  => $p->post_status,
				'elementor'    => (string) get_post_meta( $id, '_elementor_data', true ),
				'categorias'   => 'post' === $p->post_type ? wp_get_post_categories( $id ) : null,
				'rank_math'    => pd_seo_rank_math( $id ),
			);
			// El schema propio solo se incluye si existe: así las huellas de copias antiguas siguen valiendo.
			$sch = get_post_meta( $id, PD_SEO_SCHEMA_META, true );
			if ( is_array( $sch ) && $sch ) {
				$foto['pd_schema'] = $sch;
			}
			return $foto;
		case 'adjunto':
			return array( 'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		case 'adjunto-nuevo':
			return null; // No existía antes del cambio: deshacer es borrarlo.
		case 'redireccion':
			$fila = $id ? pd_seo_redir_fila( $id ) : null;
			if ( is_array( $fila ) ) {
				// Rank Math cambia estas columnas en cada visita: no forman parte del cambio.
				unset( $fila['hits'], $fila['last_accessed'] );
			}
			return $fila;
		case 'robots':
			$f = ABSPATH . 'robots.txt';
			return array( 'existe' => file_exists( $f ), 'contenido' => file_exists( $f ) ? (string) file_get_contents( $f ) : '' );
		case 'opcion-lssi':
		case 'cmplz-cookie':
		case 'menu-item':
			// Opción de reglas LSSI, cookie de Complianz y elemento de menú (lssi.php).
			return function_exists( 'pd_seo_lssi_foto' ) ? pd_seo_lssi_foto( $o ) : null;
	}
	return null;
}

/**
 * ¿Ha cambiado el objeto desde la copia? Las copias de redirecciones anteriores a la 1.0.4
 * incluían las visitas (hits) en la huella y no se pueden comparar: no se tienen en cuenta.
 */
function pd_seo_huella_distinta( $copia, $i, $o ) {
	if ( ! isset( $copia['huellas'][ $i ] ) ) {
		return false;
	}
	if ( 'redireccion' === $o['tipo'] && empty( $copia['v'] ) ) {
		return false;
	}
	return pd_seo_huella( $o ) !== $copia['huellas'][ $i ];
}

/** Huella del estado de un objeto para saber si alguien lo ha cambiado después. */
function pd_seo_huella( $o ) {
	return md5( maybe_serialize( pd_seo_foto_objeto( $o ) ) );
}

/** Devuelve un objeto a la foto guardada. */
function pd_seo_restaurar_objeto( $o, $foto ) {
	global $wpdb;
	$id = isset( $o['id'] ) ? (int) $o['id'] : 0;
	if ( in_array( $o['tipo'], array( 'opcion-lssi', 'cmplz-cookie', 'menu-item' ), true ) ) {
		if ( function_exists( 'pd_seo_lssi_restaurar' ) ) {
			pd_seo_lssi_restaurar( $o, $foto );
		}
		return;
	}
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
			kses_init(); // Vuelve a poner los filtros solo si el usuario no tiene unfiltered_html.
			if ( '' === $foto['elementor'] ) {
				delete_post_meta( $id, '_elementor_data' );
			} elseif ( (string) get_post_meta( $id, '_elementor_data', true ) !== $foto['elementor'] ) {
				update_post_meta( $id, '_elementor_data', wp_slash( $foto['elementor'] ) );
			}
			if ( is_array( $foto['categorias'] ) ) {
				wp_set_post_categories( $id, $foto['categorias'], false );
			}
			if ( isset( $foto['pd_schema'] ) ) {
				update_post_meta( $id, PD_SEO_SCHEMA_META, wp_slash( $foto['pd_schema'] ) );
			} else {
				delete_post_meta( $id, PD_SEO_SCHEMA_META );
			}
			foreach ( (array) $foto['rank_math'] as $k => $v ) {
				if ( '' === $v || null === $v || array() === $v ) {
					delete_post_meta( $id, $k );
				} else {
					update_post_meta( $id, $k, wp_slash( $v ) );
				}
			}
			pd_seo_limpiar_cache( $id );
			return;
		case 'adjunto':
			if ( '' === $foto['alt'] ) {
				delete_post_meta( $id, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $foto['alt'] ) );
			}
			return;
		case 'adjunto-nuevo':
			// Imagen subida por el cambio que se deshace: se quita de la biblioteca con sus archivos,
			// salvo que mientras tanto se haya usado en otra entrada o como imagen destacada.
			if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
				return;
			}
			$url_adj = (string) wp_get_attachment_url( $id );
			$padre   = (int) get_post_field( 'post_parent', $id );
			$usos    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID <> %d AND post_type NOT IN ('attachment','revision') AND post_status NOT IN ('trash','auto-draft') AND post_parent <> %d AND (post_content LIKE %s OR post_content LIKE %s)", $padre, $padre, '%' . $wpdb->esc_like( $url_adj ) . '%', '%wp-image-' . $id . '%' ) );
			$usos   += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s", (string) $id ) );
			if ( $usos ) {
				return;
			}
			wp_delete_attachment( $id, true );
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
				pd_seo_escribir_robots( $f, $foto['contenido'] );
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
			if ( ! empty( $tx->n ) ) {
				pd_seo_estado( $tx->n, 'revertido-auto', 'Error fatal durante el cambio: ' . $e['message'] );
			} else {
				pd_seo_apuntar( $tx, 'revertido-auto', 'Error fatal durante el cambio: ' . $e['message'] );
			}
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

	// Que el proceso no se corte si el cliente se cansa de esperar.
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	$GLOBALS['pd_seo_inicio'] = microtime( true );

	// Un solo cambio a la vez sobre lo mismo (p. ej. si el cliente repite la llamada mientras la primera sigue viva).
	$mios = array_map( function ( $o ) { return $o['tipo'] . ':' . (int) $o['id']; }, (array) $args['objetos'] );
	foreach ( pd_seo_log() as $x ) {
		if ( 'en-curso' === $x['estado'] && (int) $x['momento'] > time() - 15 * MINUTE_IN_SECONDS && array_intersect( (array) $x['objetos'], $mios ) ) {
			return new WP_Error( 'pd_seo_en_curso', 'Hay un cambio en curso sobre esta página (nº ' . (int) $x['n'] . '); espera unos minutos.' );
		}
	}

	$inicio = home_url( '/' );
	$urls   = $args['urls'];
	if ( $args['comprobar_inicio'] ) {
		array_unshift( $urls, $inicio );
	}
	$urls = array_values( array_unique( array_filter( $urls, 'pd_seo_url_propia' ) ) );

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
	// Páginas que, por el propio cambio, dejan de cargar (p. ej. al pasar a borrador): el vigilante no las revisa.
	$tx->sin_revisar = array_values( array_intersect( $urls, (array) $args['no_comprobar_despues'] ) );
	foreach ( $tx->objetos as $i => $o ) {
		$tx->fotos[ $i ] = pd_seo_foto_objeto( $o );
	}

	$tx->cuerpos  = array();

	// Se apunta ANTES de cambiar nada: si el servidor corta el proceso, queda copia y rastro.
	$tx->n = pd_seo_apuntar( $tx, 'en-curso', 'Cambio en curso' );
	wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, 'pd_seo_vigilar', array( $tx->n, 'rescate' ) );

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
		pd_seo_estado( $tx->n, 'no-aplicado', $r->get_error_message() );
		return $r;
	}

	// Si aplicar ha añadido objetos (p. ej. una redirección nueva), se guardan en la copia y el historial.
	pd_seo_copia_objetos( $tx );

	// 4. Cachés.
	foreach ( $tx->objetos as $o ) {
		if ( 'post' === $o['tipo'] ) {
			pd_seo_limpiar_cache( $o['id'] );
		}
	}

	// 5. Comprobación posterior (con su propio margen de tiempo para reintentar si el servidor tarda).
	$GLOBALS['pd_seo_inicio'] = microtime( true );
	$despues = array();
	$fallos  = array();
	foreach ( $urls as $u ) {
		if ( in_array( $u, (array) $args['no_comprobar_despues'], true ) ) {
			continue;
		}
		$c             = pd_seo_comprobar( $u );
		$tx->cuerpos[ $u ] = isset( $c['cuerpo'] ) ? $c['cuerpo'] : '';
		$despues[ $u ] = pd_seo_resumen( $c );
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
		$n      = $tx->n;
		pd_seo_estado( $n, 'revertido-auto', $motivo );
		pd_seo_contar_fallo();
		$tras = array();
		foreach ( $urls as $u ) {
			$tras[ $u ] = pd_seo_resumen( pd_seo_comprobar( $u ) );
		}
		return new WP_Error( 'pd_seo_revertido', 'El cambio empeoraba la web y se ha deshecho solo: ' . $motivo, array( 'cambio' => $n, 'comprobacion_tras_deshacer' => $tras ) );
	}

	// 6b. Todo bien: se apunta y se programan las revisiones.
	$n = $tx->n;
	pd_seo_estado( $n, 'aplicado', '', true );
	$rescate = wp_next_scheduled( 'pd_seo_vigilar', array( $n, 'rescate' ) );
	if ( $rescate ) {
		wp_unschedule_event( $rescate, 'pd_seo_vigilar', array( $n, 'rescate' ) );
	}
	wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'pd_seo_vigilar', array( $n, 1 ) );
	wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'pd_seo_vigilar', array( $n, 2 ) );
	return array( 'ok' => true, 'cambio' => $n, 'resultado' => $r, 'comprobacion' => $despues );
}

/* -------------------------------------------------------------------------
 * Historial
 * ---------------------------------------------------------------------- */

function pd_seo_log() {
	if ( ! empty( $GLOBALS['pd_seo_cerrojo'] ) ) {
		wp_cache_delete( PD_SEO_LOG, 'options' );
	}
	$l = get_option( PD_SEO_LOG, array() );
	return is_array( $l ) ? $l : array();
}

/** Apunta un cambio con su copia. Devuelve su número. */
/**
 * Cerrojo exclusivo para escribir el historial: GET_LOCK de MySQL (lo libera el propio
 * servidor si el proceso muere). Mientras se tiene, el historial se lee siempre de la base de datos.
 */
function pd_seo_cerrar() {
	global $wpdb;
	$nombre = 'pd_seo_' . $wpdb->prefix;
	$ok     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $nombre ) ); // phpcs:ignore WordPress.DB
	$GLOBALS['pd_seo_cerrojo'] = 1 === $ok;
	wp_cache_delete( PD_SEO_LOG, 'options' );
	wp_cache_delete( 'pd_seo_ultimo_n', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return $GLOBALS['pd_seo_cerrojo'];
}

function pd_seo_abrir() {
	global $wpdb;
	if ( ! empty( $GLOBALS['pd_seo_cerrojo'] ) ) {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'pd_seo_' . $wpdb->prefix ) ); // phpcs:ignore WordPress.DB
		$GLOBALS['pd_seo_cerrojo'] = false;
	}
}

/** Guarda en la copia y en el historial los objetos de la transacción (pueden crecer al aplicar). */
function pd_seo_copia_objetos( $tx ) {
	if ( empty( $tx->n ) ) {
		return;
	}
	pd_seo_cerrar();
	$copia = get_option( 'pd_seo_copia_' . (int) $tx->n );
	if ( is_array( $copia ) && count( $copia['objetos'] ) !== count( $tx->objetos ) ) {
		$copia['objetos'] = $tx->objetos;
		$copia['fotos']   = $tx->fotos;
		update_option( 'pd_seo_copia_' . (int) $tx->n, $copia, false );
		$log = pd_seo_log();
		foreach ( $log as &$e ) {
			if ( (int) $e['n'] === (int) $tx->n ) {
				$e['objetos'] = array_map( function ( $o ) { return $o['tipo'] . ':' . (int) $o['id']; }, $tx->objetos );
			}
		}
		unset( $e );
		update_option( PD_SEO_LOG, $log, false );
	}
	pd_seo_abrir();
}

function pd_seo_apuntar( $tx, $estado, $motivo ) {
	pd_seo_cerrar();
	$log = pd_seo_log();
	$n   = max( (int) get_option( 'pd_seo_ultimo_n', 0 ), $log ? (int) max( array_column( $log, 'n' ) ) : 0 ) + 1;
	update_option( 'pd_seo_ultimo_n', $n, false );
	$huellas = array();
	foreach ( $tx->objetos as $i => $o ) {
		$huellas[ $i ] = pd_seo_huella( $o );
	}
	update_option( 'pd_seo_copia_' . $n, array( 'objetos' => $tx->objetos, 'fotos' => $tx->fotos, 'huellas' => $huellas, 'v' => 2 ), false );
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
		'sin_revisar' => ! empty( $tx->sin_revisar ) ? $tx->sin_revisar : array(),
		'estado'  => $estado,
		'motivo'  => $motivo,
	);
	if ( count( $log ) > PD_SEO_MAX_LOG ) {
		$sobran = array_splice( $log, 0, count( $log ) - PD_SEO_MAX_LOG );
		foreach ( $sobran as $s ) {
			delete_option( 'pd_seo_copia_' . $s['n'] );
		}
	}
	// Las copias de cambios ya deshechos o no aplicados con más de 30 días no sirven: se borran (el historial se queda).
	foreach ( $log as &$x ) {
		if ( ! in_array( $x['estado'], array( 'aplicado', 'en-curso' ), true ) && (int) $x['momento'] < time() - 30 * DAY_IN_SECONDS && empty( $x['sin_copia'] ) ) {
			delete_option( 'pd_seo_copia_' . (int) $x['n'] );
			$x['sin_copia'] = true;
		}
	}
	unset( $x );
	update_option( PD_SEO_LOG, $log, false );
	pd_seo_abrir();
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
	pd_seo_cerrar();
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
	pd_seo_abrir();
}

/**
 * Cambia el estado de una entrada sin tocar la fecha de reversión.
 * Con $huellas recalcula las huellas de la copia (estado tras el cambio),
 * que sirven para saber si alguien lo editó después.
 */
function pd_seo_estado( $n, $estado, $motivo, $huellas = false ) {
	if ( $huellas ) {
		$copia = get_option( 'pd_seo_copia_' . (int) $n );
		if ( is_array( $copia ) ) {
			$copia['huellas'] = array();
			foreach ( $copia['objetos'] as $i => $o ) {
				$copia['huellas'][ $i ] = pd_seo_huella( $o );
			}
			update_option( 'pd_seo_copia_' . (int) $n, $copia, false );
		}
	}
	pd_seo_cerrar();
	$log = pd_seo_log();
	foreach ( $log as &$e ) {
		if ( (int) $e['n'] === (int) $n ) {
			$e['estado'] = $estado;
			$e['motivo'] = $motivo;
			if ( 'aplicado' !== $estado && 'en-curso' !== $estado ) {
				$e['revertido_en'] = current_time( 'mysql' );
			}
		}
	}
	unset( $e );
	update_option( PD_SEO_LOG, $log, false );
	pd_seo_abrir();
}

/**
 * Para deshacer $e hay que deshacer antes los cambios posteriores sobre lo mismo (en cadena).
 * Devuelve '' si se puede, o el motivo si algún objeto se ha editado a mano después del último
 * cambio que lo tocó (comparando con la huella de ese último cambio).
 */
function pd_seo_cadena_editada( $e ) {
	$log    = pd_seo_log();
	$cadena = array( (int) $e['n'] => $e );
	$objs   = (array) $e['objetos'];
	do {
		$crece = false;
		foreach ( $log as $x ) {
			if ( (int) $x['n'] > (int) $e['n'] && 'aplicado' === $x['estado'] && ! isset( $cadena[ (int) $x['n'] ] ) && array_intersect( (array) $x['objetos'], $objs ) ) {
				$cadena[ (int) $x['n'] ] = $x;
				$objs                    = array_values( array_unique( array_merge( $objs, (array) $x['objetos'] ) ) );
				$crece                   = true;
			}
		}
	} while ( $crece );
	krsort( $cadena );
	$vistos = array();
	foreach ( $cadena as $num => $x ) {
		$copia = get_option( 'pd_seo_copia_' . (int) $num );
		if ( ! is_array( $copia ) ) {
			return sprintf( 'No se encuentra la copia del cambio %d, que habría que deshacer antes.', (int) $num );
		}
		foreach ( $copia['objetos'] as $i => $o ) {
			$clave = $o['tipo'] . ':' . (int) $o['id'];
			if ( isset( $vistos[ $clave ] ) ) {
				continue; // Solo cuenta el cambio más reciente sobre cada objeto.
			}
			$vistos[ $clave ] = true;
			if ( pd_seo_huella_distinta( $copia, $i, $o ) ) {
				return sprintf( 'El objeto %s se ha modificado después del cambio %d (a mano o con otra herramienta). No deshago nada para no perder esa edición.', $clave, (int) $num );
			}
		}
	}
	return '';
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

	// Antes de deshacer nada en cadena, se comprueba que nadie haya editado a mano lo que se va a tocar.
	if ( ! $forzar ) {
		$ed = pd_seo_cadena_editada( $e );
		if ( $ed ) {
			return new WP_Error( 'pd_seo_editado', $ed );
		}
	}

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
			if ( pd_seo_huella_distinta( $copia, $i, $o ) ) {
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
	if ( $e && 'en-curso' === $e['estado'] ) {
		return pd_seo_rescatar( $e );
	}
	if ( ! $e || 'aplicado' !== $e['estado'] ) {
		return array( 'cambio' => (int) $n, 'estado' => $e ? $e['estado'] : 'no existe' );
	}
	$fallan = array();
	foreach ( (array) $e['urls'] as $u ) {
		if ( ! isset( $e['antes'][ $u ] ) || ! pd_seo_url_propia( $u ) || in_array( $u, (array) ( isset( $e['sin_revisar'] ) ? $e['sin_revisar'] : array() ), true ) ) {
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
	if ( is_wp_error( $r ) && 'pd_seo_no_aplicado' === $r->get_error_code() ) {
		// Otro proceso (otra revisión que coincidió) ya lo ha deshecho.
		return array( 'cambio' => (int) $n, 'estado' => 'ya-deshecho' );
	}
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

/**
 * Un cambio que se quedó «en curso» (el servidor cortó el proceso a medias).
 * Si la web está bien, se da por aplicado; si no, se restaura la copia.
 */
function pd_seo_rescatar( $e ) {
	if ( (int) $e['momento'] > time() - 5 * MINUTE_IN_SECONDS ) {
		wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, 'pd_seo_vigilar', array( (int) $e['n'], 'rescate' ) );
		return array( 'cambio' => (int) $e['n'], 'estado' => 'en-curso' );
	}
	$fallan = array();
	foreach ( (array) $e['urls'] as $u ) {
		if ( isset( $e['antes'][ $u ] ) && pd_seo_url_propia( $u ) && ! in_array( $u, (array) ( isset( $e['sin_revisar'] ) ? $e['sin_revisar'] : array() ), true ) ) {
			$m = pd_seo_empeora( $e['antes'][ $u ], pd_seo_comprobar( $u ) );
			if ( $m ) {
				$fallan[] = $u . ' ' . $m;
			}
		}
	}
	if ( ! $fallan ) {
		pd_seo_estado( $e['n'], 'aplicado', 'Comprobado por el vigilante (el proceso se cortó antes de terminar)', true );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'pd_seo_vigilar', array( (int) $e['n'], 2 ) );
		return array( 'cambio' => (int) $e['n'], 'estado' => 'bien' );
	}
	$copia = get_option( 'pd_seo_copia_' . (int) $e['n'] );
	if ( is_array( $copia ) ) {
		$tx          = new stdClass();
		$tx->objetos = $copia['objetos'];
		$tx->fotos   = $copia['fotos'];
		pd_seo_restaurar_tx( $tx );
	}
	$motivo = implode( ' | ', $fallan );
	pd_seo_estado( $e['n'], 'revertido-vigilante', $motivo );
	pd_seo_contar_fallo();
	pd_seo_avisar( 'Cambio deshecho automáticamente', 'Un cambio se quedó a medias y la web fallaba: ' . $motivo . "\n\nSe ha restaurado la copia del cambio " . (int) $e['n'] . '.' );
	return array( 'cambio' => (int) $e['n'], 'estado' => 'revertido', 'motivo' => $motivo );
}

/** Revisa todos los cambios aplicados en las últimas 24 horas. */
add_action( 'pd_seo_vigilar_todo', 'pd_seo_vigilar_todo' );
function pd_seo_vigilar_todo() {
	$out = array();
	$log = array_reverse( pd_seo_log() );
	foreach ( $log as $e ) {
		if ( in_array( $e['estado'], array( 'aplicado', 'en-curso' ), true ) && (int) $e['momento'] > time() - DAY_IN_SECONDS ) {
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
