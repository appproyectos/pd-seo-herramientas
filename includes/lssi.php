<?php
/**
 * Cumplimiento LSSI (guía de evidencias de Red.es para Kit Digital), sin entrar al panel:
 *
 * 1. Bloqueo de terceros: scripts e iframes de otros dominios (Tag Manager pegado a mano,
 *    widgets de reseñas, reservas, vídeos…) que no se cargan hasta que el visitante acepta
 *    su categoría de cookies. No se bloquea aquí: se le dan las reglas al bloqueador de
 *    Complianz (filtro cmplz_known_script_tags), que es quien las activa tras el consentimiento.
 * 2. Textos legales: un bloque propio delante o detrás de un documento de Complianz
 *    (aviso legal, política de cookies, privacidad) con el filtro cmplz_document_html.
 *    Sirve para la identificación del titular (art. 10) y para lo que Complianz no escribe.
 * 3. Cookies de Complianz: completar caducidad y función de las que salen vacías en la
 *    política, u ocultar las que no son de la web (restos del editor, del panel…).
 * 4. Enlaces: cambiar la dirección de un enlace de Elementor o de un menú (p. ej. un enlace
 *    del pie que da 404), siempre a una página de la propia web que cargue.
 * 5. El acceso con Google de Site Kit no se carga en la parte pública hasta que se aceptan
 *    las cookies de preferencias (en wp-login.php sigue igual).
 *
 * Todo se guarda en una opción propia o con copia, pasa por la transacción (comprobación
 * antes y después) y se deshace con «deshacer».
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'PD_SEO_LSSI' ) ) {
	define( 'PD_SEO_LSSI', 'pd_seo_lssi' );
}

/* -------------------------------------------------------------------------
 * Configuración
 * ---------------------------------------------------------------------- */

/** Reglas y textos guardados. */
function pd_seo_lssi_config() {
	$c = get_option( PD_SEO_LSSI, array() );
	$c = is_array( $c ) ? $c : array();
	return array(
		'bloquear'   => isset( $c['bloquear'] ) && is_array( $c['bloquear'] ) ? $c['bloquear'] : array(),
		'documentos' => isset( $c['documentos'] ) && is_array( $c['documentos'] ) ? $c['documentos'] : array(),
	);
}

/** ¿Está Complianz? */
function pd_seo_lssi_complianz() {
	return defined( 'CMPLZ_VERSION' ) || class_exists( 'COMPLIANZ' );
}

/** ¿Está en marcha el bloqueador de Complianz? Devuelve '' o el motivo por el que no. */
function pd_seo_lssi_bloqueador_motivo() {
	if ( ! pd_seo_lssi_complianz() || ! function_exists( 'cmplz_get_option' ) ) {
		return 'Complianz no está activo en esta web.';
	}
	if ( 'yes' !== cmplz_get_option( 'enable_cookie_blocker' ) ) {
		return 'El bloqueador de cookies de Complianz está desactivado (Complianz > Asistente > Consentimiento > Bloqueo de cookies).';
	}
	if ( cmplz_get_option( 'safe_mode' ) ) {
		return 'Complianz está en modo seguro: no bloquea nada.';
	}
	return '';
}

/** Servicios conocidos: categoría y textos que los identifican en el código de la página. */
function pd_seo_lssi_servicios() {
	return (array) apply_filters(
		'pd_seo_lssi_servicios',
		array(
			'google-tag-manager' => array( 'categoria' => 'statistics', 'patrones' => array( 'googletagmanager.com/gtm.js', 'googletagmanager.com/ns.html' ) ),
			'trustindex'         => array( 'categoria' => 'marketing', 'patrones' => array( 'cdn.trustindex.io' ) ),
			'covermanager'       => array( 'categoria' => 'marketing', 'patrones' => array( 'covermanager.com' ) ),
			'facebook'           => array( 'categoria' => 'marketing', 'patrones' => array( 'facebook.com/plugins', 'connect.facebook.net' ) ),
			'tripadvisor'        => array( 'categoria' => 'marketing', 'patrones' => array( 'tripadvisor.com/WidgetEmbed', 'tripadvisor.es/WidgetEmbed', 'jscache.com' ) ),
		)
	);
}

/** ¿Vale el patrón? Devuelve '' o el motivo. Se rechaza lo que pueda bloquear la propia web. */
function pd_seo_lssi_patron_invalido( $p ) {
	$p = (string) $p;
	if ( strlen( $p ) < 6 || strlen( $p ) > 120 ) {
		return 'tiene que medir entre 6 y 120 caracteres';
	}
	if ( preg_match( '/[<>"\'\s]/', $p ) ) {
		return 'no puede llevar espacios, comillas ni < >';
	}
	$casa = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	$bajo = strtolower( $p );
	if ( $casa && ( false !== strpos( $bajo, $casa ) || false !== strpos( $casa, $bajo ) ) ) {
		return 'coincide con el dominio de la propia web';
	}
	foreach ( array( 'wp-content', 'wp-includes', 'wp-json', 'jquery', 'elementor', 'complianz', 'cmplz', 'admin-ajax' ) as $propio ) {
		if ( false !== strpos( $bajo, $propio ) ) {
			return 'contiene «' . $propio . '», que es de la propia web';
		}
	}
	if ( false === strpos( $p, '.' ) ) {
		return 'tiene que incluir un dominio (p. ej. cdn.ejemplo.com)';
	}
	return '';
}

// Las reglas se entregan al bloqueador de Complianz.
add_filter(
	'cmplz_known_script_tags',
	function ( $tags ) {
		$c = pd_seo_lssi_config();
		foreach ( $c['bloquear'] as $nombre => $r ) {
			if ( empty( $r['patrones'] ) || ! is_array( $r['patrones'] ) ) {
				continue;
			}
			$tags[] = array(
				'name'               => sanitize_title( $nombre ),
				'category'           => isset( $r['categoria'] ) ? $r['categoria'] : 'marketing',
				'urls'               => array_values( $r['patrones'] ),
				'enable_placeholder' => empty( $r['marcador'] ) ? 0 : 1,
				'placeholder'        => 'default',
			);
		}
		return $tags;
	},
	20
);

// Textos propios delante o detrás de un documento de Complianz.
add_filter(
	'cmplz_document_html',
	function ( $html, $tipo = '', $post_id = 0 ) {
		$c = pd_seo_lssi_config();
		$t = sanitize_key( (string) $tipo );
		if ( empty( $c['documentos'][ $t ] ) ) {
			return $html;
		}
		$d      = $c['documentos'][ $t ];
		$antes  = ! empty( $d['antes'] ) ? '<div class="pd-seo-legal pd-seo-legal-antes">' . wp_kses_post( $d['antes'] ) . '</div>' : '';
		$detras = ! empty( $d['despues'] ) ? '<div class="pd-seo-legal pd-seo-legal-despues">' . wp_kses_post( $d['despues'] ) . '</div>' : '';
		return $antes . $html . $detras;
	},
	20,
	3
);

/* -------------------------------------------------------------------------
 * Acceso con Google de Site Kit
 * ---------------------------------------------------------------------- */

/** ¿Hay que retener el acceso con Google? Solo en la parte pública y con el aviso de Complianz. */
function pd_seo_lssi_retener_acceso_google() {
	if ( is_admin() || ! doing_action( 'wp_footer' ) || ! pd_seo_lssi_complianz() ) {
		return false;
	}
	if ( ! (bool) apply_filters( 'pd_seo_bloquear_acceso_google', true ) ) {
		return false;
	}
	return wp_script_is( 'cmplz-cookiebanner', 'enqueued' ) || wp_script_is( 'cmplz-cookiebanner', 'done' );
}

add_filter(
	'wp_script_attributes',
	function ( $attr ) {
		$src = isset( $attr['src'] ) ? (string) $attr['src'] : '';
		if ( false === strpos( $src, 'accounts.google.com/gsi/client' ) && ! isset( $attr['data-siwg-config'] ) ) {
			return $attr;
		}
		if ( ! pd_seo_lssi_retener_acceso_google() ) {
			return $attr;
		}
		$attr['data-cmplz-src'] = $src;
		unset( $attr['src'], $attr['async'], $attr['defer'] );
		$attr['type']          = 'text/plain';
		$attr['data-category'] = 'preferences';
		$attr['data-service']  = 'google-sign-in';
		return $attr;
	},
	20
);

/* -------------------------------------------------------------------------
 * Copias de seguridad de los objetos de este módulo (las usa seguridad.php)
 * ---------------------------------------------------------------------- */

/** Foto de: opción LSSI, cookie de Complianz o elemento de menú. */
function pd_seo_lssi_foto( $o ) {
	global $wpdb;
	$id = isset( $o['id'] ) ? (int) $o['id'] : 0;
	switch ( $o['tipo'] ) {
		case 'opcion-lssi':
			return array( 'valor' => get_option( PD_SEO_LSSI, null ) );
		case 'cmplz-cookie':
			$t = pd_seo_lssi_cookies_tabla();
			if ( ! $t || ! $id ) {
				return null;
			}
			$fila = $wpdb->get_row( $wpdb->prepare( "SELECT retention, cookieFunction, showOnPolicy, sync, serviceID, purpose FROM {$t} WHERE ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
			return is_array( $fila ) ? $fila : null;
		case 'menu-item':
			return 'nav_menu_item' === get_post_type( $id ) ? array( 'url' => (string) get_post_meta( $id, '_menu_item_url', true ) ) : null;
	}
	return null;
}

/**
 * Complianz guarda 30 minutos la lista de scripts que bloquea: sin vaciarla, una regla nueva
 * (o quitada) no se nota hasta que caduca y la comprobación posterior la daría por fallida.
 */
function pd_seo_lssi_vaciar_reglas_cmplz() {
	if ( function_exists( 'cmplz_delete_transient' ) ) {
		cmplz_delete_transient( 'cmplz_blocked_scripts' );
	}
}
add_action( 'add_option_' . PD_SEO_LSSI, 'pd_seo_lssi_vaciar_reglas_cmplz' );
add_action( 'update_option_' . PD_SEO_LSSI, 'pd_seo_lssi_vaciar_reglas_cmplz' );
add_action( 'delete_option_' . PD_SEO_LSSI, 'pd_seo_lssi_vaciar_reglas_cmplz' );

/** Restaura uno de esos objetos. Devuelve true si era suyo. */
function pd_seo_lssi_restaurar( $o, $foto ) {
	global $wpdb;
	$id = isset( $o['id'] ) ? (int) $o['id'] : 0;
	switch ( $o['tipo'] ) {
		case 'opcion-lssi':
			if ( ! is_array( $foto ) || null === $foto['valor'] ) {
				delete_option( PD_SEO_LSSI );
			} else {
				update_option( PD_SEO_LSSI, $foto['valor'], true );
			}
			pd_seo_limpiar_cache( 0 );
			return true;
		case 'cmplz-cookie':
			$t = pd_seo_lssi_cookies_tabla();
			if ( $t && $id && is_array( $foto ) ) {
				$wpdb->update( $t, $foto, array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
				pd_seo_lssi_vaciar_cookie_cmplz( $id, isset( $foto['serviceID'] ) ? (int) $foto['serviceID'] : 0 );
				pd_seo_limpiar_cache( 0 );
			}
			return true;
		case 'menu-item':
			if ( is_array( $foto ) && 'nav_menu_item' === get_post_type( $id ) ) {
				update_post_meta( $id, '_menu_item_url', wp_slash( $foto['url'] ) );
				pd_seo_limpiar_cache( 0 );
			}
			return true;
	}
	return false;
}

/* -------------------------------------------------------------------------
 * Lectura del código de una página
 * ---------------------------------------------------------------------- */

/**
 * Scripts e iframes de otros dominios que se cargan sin esperar al consentimiento.
 * No cuentan los que Complianz ya retiene (type="text/plain", data-src-cmplz…).
 * Devuelve lista de array( etiqueta, origen, dominio ).
 */
function pd_seo_lssi_terceros_vivos( $html ) {
	$casa  = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	$vivos = array();
	if ( ! preg_match_all( '#<(script|iframe)\b([^>]*)>#i', (string) $html, $m, PREG_SET_ORDER ) ) {
		return $vivos;
	}
	foreach ( $m as $x ) {
		$etq   = strtolower( $x[1] );
		$attrs = $x[2];
		if ( 'script' === $etq && preg_match( '#\stype\s*=\s*["\']?text/plain#i', $attrs ) ) {
			continue; // Retenido hasta el consentimiento.
		}
		$src = '';
		// WP Rocket (retrasar JavaScript) guarda la dirección en data-rocket-src y la carga al primer gesto.
		if ( preg_match( '#\s(?:src|data-rocket-src|data-lazy-src)\s*=\s*(["\'])(.*?)\1#i', $attrs, $s ) ) {
			$src = html_entity_decode( $s[2], ENT_QUOTES );
		}
		if ( '' === $src || 0 === strpos( $src, 'data:' ) || 0 === strpos( $src, 'about:' ) ) {
			continue;
		}
		$host = strtolower( (string) wp_parse_url( 0 === strpos( $src, '//' ) ? 'https:' . $src : $src, PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		if ( '' === $host || $host === $casa || ( $casa && substr( $host, -strlen( '.' . $casa ) ) === '.' . $casa ) ) {
			continue;
		}
		$vivos[] = array( 'etiqueta' => $etq, 'origen' => mb_substr( strtok( $src, '?' ), 0, 160 ), 'dominio' => $host );
	}
	return $vivos;
}

/** De esos, los que coinciden con alguno de los patrones (también en scripts escritos en la página). */
function pd_seo_lssi_patrones_vivos( $html, $patrones ) {
	$out = array();
	foreach ( pd_seo_lssi_terceros_vivos( $html ) as $v ) {
		foreach ( (array) $patrones as $p ) {
			if ( false !== stripos( $v['origen'], $p ) ) {
				$out[] = $v['etiqueta'] . ': ' . $v['origen'];
			}
		}
	}
	if ( preg_match_all( '#<script\b([^>]*)>(.*?)</script>#is', (string) $html, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $x ) {
			if ( preg_match( '#\s(?:src|data-rocket-src)\s*=#i', $x[1] ) || preg_match( '#\stype\s*=\s*["\']?(?:text/plain|application/(?:ld\+)?json)#i', $x[1] ) ) {
				continue;
			}
			foreach ( (array) $patrones as $p ) {
				if ( false !== stripos( $x[2], $p ) ) {
					$out[] = 'script en la página: ' . $p;
				}
			}
		}
	}
	return array_values( array_unique( $out ) );
}

/** Estado LSSI de la web: Complianz, reglas, textos y terceros que se cargan en una página. */
function pd_seo_lssi_estado( $in ) {
	$c   = pd_seo_lssi_config();
	$url = ! empty( $in['url'] ) && pd_seo_url_propia( $in['url'] ) ? esc_url_raw( $in['url'] ) : home_url( '/' );
	$r   = pd_seo_comprobar( $url );
	$t   = pd_seo_lssi_terceros_vivos( isset( $r['cuerpo'] ) ? $r['cuerpo'] : '' );
	$por = array();
	foreach ( $t as $v ) {
		$por[ $v['dominio'] ][] = $v['etiqueta'] . ': ' . $v['origen'];
	}
	foreach ( $por as $k => $lista ) {
		$por[ $k ] = array_values( array_unique( $lista ) );
	}
	$mods = (array) get_option( 'googlesitekit_active_modules', array() );
	$docs = array();
	foreach ( $c['documentos'] as $tipo => $d ) {
		$docs[ $tipo ] = array(
			'antes'   => ! empty( $d['antes'] ) ? mb_substr( wp_strip_all_tags( $d['antes'] ), 0, 200 ) : '',
			'despues' => ! empty( $d['despues'] ) ? mb_substr( wp_strip_all_tags( $d['despues'] ), 0, 200 ) : '',
		);
	}
	return array(
		'complianz'             => pd_seo_lssi_complianz() ? ( defined( 'CMPLZ_VERSION' ) ? CMPLZ_VERSION : 'activo' ) : '',
		'bloqueador'            => '' === pd_seo_lssi_bloqueador_motivo() ? 'activo' : pd_seo_lssi_bloqueador_motivo(),
		'reglas'                => $c['bloquear'],
		'servicios_conocidos'   => array_keys( pd_seo_lssi_servicios() ),
		'textos_legales'        => $docs,
		'acceso_google_sitekit' => in_array( 'sign-in-with-google', $mods, true ) ? 'activo; en la parte pública se retiene hasta aceptar preferencias' : 'no activo',
		'pagina'                => $url,
		'comprobacion'          => pd_seo_resumen( $r ),
		'terceros_sin_consentimiento' => $por,
		'nota'                  => 'Los terceros listados se cargan en esa página antes de elegir en el aviso de cookies. No todos instalan cookies (p. ej. fuentes o accesibilidad): decide cuáles bloquear con «lssi-bloquear».',
	);
}

/* -------------------------------------------------------------------------
 * Bloquear terceros
 * ---------------------------------------------------------------------- */

function pd_seo_op_lssi_bloquear( $in ) {
	$simular = ! isset( $in['simular'] ) || ! empty( $in['simular'] );
	$nombre  = sanitize_title( isset( $in['nombre'] ) ? (string) $in['nombre'] : '' );
	if ( '' === $nombre ) {
		return new WP_Error( 'pd_seo_lssi_nombre', 'Indica «nombre»: uno de los servicios conocidos (' . implode( ', ', array_keys( pd_seo_lssi_servicios() ) ) . ') o uno propio con sus patrones.' );
	}
	$c      = pd_seo_lssi_config();
	$quitar = ! empty( $in['quitar'] );
	$regla  = null;
	if ( ! $quitar ) {
		$conocidos = pd_seo_lssi_servicios();
		$base      = isset( $conocidos[ $nombre ] ) ? $conocidos[ $nombre ] : array( 'categoria' => 'marketing', 'patrones' => array() );
		$patrones  = ! empty( $in['patrones'] ) ? array_values( array_unique( array_map( 'strval', (array) $in['patrones'] ) ) ) : $base['patrones'];
		if ( ! $patrones ) {
			return new WP_Error( 'pd_seo_lssi_patrones', 'Ese servicio no es de los conocidos: indica «patrones» (trozos de la dirección del script o del iframe, p. ej. cdn.ejemplo.com).' );
		}
		if ( count( $patrones ) > 8 ) {
			return new WP_Error( 'pd_seo_lssi_patrones', 'Como máximo 8 patrones por servicio.' );
		}
		foreach ( $patrones as $p ) {
			$mal = pd_seo_lssi_patron_invalido( $p );
			if ( $mal ) {
				return new WP_Error( 'pd_seo_lssi_patron', 'El patrón «' . $p . '» no vale: ' . $mal . '.' );
			}
		}
		$cat = isset( $in['categoria'] ) ? (string) $in['categoria'] : $base['categoria'];
		if ( ! in_array( $cat, array( 'statistics', 'marketing', 'preferences' ), true ) ) {
			return new WP_Error( 'pd_seo_lssi_categoria', 'Categoría: statistics, marketing o preferences.' );
		}
		$regla = array( 'categoria' => $cat, 'patrones' => $patrones, 'marcador' => ! isset( $in['marcador'] ) || ! empty( $in['marcador'] ) );
		$mot   = pd_seo_lssi_bloqueador_motivo();
		if ( $mot ) {
			return new WP_Error( 'pd_seo_lssi_bloqueador', 'No se puede bloquear: ' . $mot );
		}
	} elseif ( ! isset( $c['bloquear'][ $nombre ] ) ) {
		return new WP_Error( 'pd_seo_lssi_no_regla', 'No hay ninguna regla con ese nombre. Reglas: ' . implode( ', ', array_keys( $c['bloquear'] ) ) );
	}

	$url     = ! empty( $in['url'] ) && pd_seo_url_propia( $in['url'] ) ? esc_url_raw( $in['url'] ) : home_url( '/' );
	$previa  = pd_seo_comprobar( $url );
	$mirar   = $regla ? $regla['patrones'] : $c['bloquear'][ $nombre ]['patrones'];
	$antes   = pd_seo_lssi_patrones_vivos( isset( $previa['cuerpo'] ) ? $previa['cuerpo'] : '', $mirar );
	$res     = array( 'nombre' => $nombre, 'regla' => $regla, 'quitar' => $quitar, 'pagina' => $url, 'cargados_antes' => $antes );
	if ( $simular ) {
		return array_merge( $res, array( 'aplicado' => false, 'simulado' => true ) );
	}
	$nuevo = $c;
	if ( $quitar ) {
		unset( $nuevo['bloquear'][ $nombre ] );
	} else {
		$nuevo['bloquear'][ $nombre ] = $regla;
	}
	$r = pd_seo_transaccion(
		array(
			'accion'     => 'lssi-bloquear',
			'detalle'    => ( $quitar ? 'Quitar regla ' : 'Bloquear hasta el consentimiento: ' ) . $nombre . ( $regla ? ' (' . $regla['categoria'] . ': ' . implode( ', ', $regla['patrones'] ) . ')' : '' ),
			'objetos'    => array( array( 'tipo' => 'opcion-lssi', 'id' => 1 ) ),
			'urls'       => array( $url ),
			'linea_base' => array( $url => pd_seo_resumen( $previa ) ),
			'aplicar'    => function () use ( $nuevo ) {
				update_option( PD_SEO_LSSI, $nuevo, true );
				pd_seo_limpiar_cache( 0 );
				return true;
			},
			'verificar'  => function ( $tx ) use ( $url, $regla ) {
				if ( ! $regla ) {
					return '';
				}
				$siguen = pd_seo_lssi_patrones_vivos( pd_seo_cuerpo_comprobado( $tx, $url ), $regla['patrones'] );
				return $siguen ? 'sigue cargándose sin consentimiento: ' . implode( ' | ', array_slice( $siguen, 0, 4 ) ) : '';
			},
		)
	);
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	return array_merge( $res, array( 'aplicado' => true, 'cambio' => $r['cambio'], 'comprobacion' => $r['comprobacion'] ) );
}

/* -------------------------------------------------------------------------
 * Textos legales junto a un documento de Complianz
 * ---------------------------------------------------------------------- */

function pd_seo_op_lssi_texto_legal( $in ) {
	$simular = ! isset( $in['simular'] ) || ! empty( $in['simular'] );
	$tipos   = array( 'impressum', 'cookie-statement', 'privacy-statement', 'disclaimer' );
	$tipo    = isset( $in['documento'] ) ? sanitize_key( (string) $in['documento'] ) : '';
	if ( ! in_array( $tipo, $tipos, true ) ) {
		return new WP_Error( 'pd_seo_lssi_doc', 'Documento: ' . implode( ', ', $tipos ) . ' (impressum es el aviso legal).' );
	}
	if ( ! pd_seo_lssi_complianz() ) {
		return new WP_Error( 'pd_seo_lssi_complianz', 'Complianz no está activo: en esta web el texto legal se edita con «sustituir-texto» o «insertar-bloque».' );
	}
	$c      = pd_seo_lssi_config();
	$actual = isset( $c['documentos'][ $tipo ] ) ? $c['documentos'][ $tipo ] : array();
	$nuevo  = $actual;
	foreach ( array( 'antes', 'despues' ) as $lado ) {
		if ( isset( $in[ $lado ] ) ) {
			$html = wp_kses_post( (string) $in[ $lado ] );
			if ( mb_strlen( $html ) > 12000 ) {
				return new WP_Error( 'pd_seo_lssi_largo', 'El texto de «' . $lado . '» pasa de 12.000 caracteres.' );
			}
			if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
				unset( $nuevo[ $lado ] );
			} else {
				$nuevo[ $lado ] = $html;
			}
		}
	}
	if ( $nuevo === $actual ) {
		return array( 'documento' => $tipo, 'aplicado' => false, 'motivo' => 'No cambia nada: envía «antes» y/o «despues» (vacío para quitarlo).' );
	}
	$url = '';
	if ( ! empty( $in['id'] ) ) {
		$url = pd_seo_url_publica( (int) $in['id'] );
		if ( '' === $url ) {
			return new WP_Error( 'pd_seo_lssi_pagina', 'El id no es de una página publicada.' );
		}
	}
	$res = array(
		'documento' => $tipo,
		'pagina'    => $url,
		'antes'     => isset( $nuevo['antes'] ) ? mb_substr( wp_strip_all_tags( $nuevo['antes'] ), 0, 300 ) : '',
		'despues'   => isset( $nuevo['despues'] ) ? mb_substr( wp_strip_all_tags( $nuevo['despues'] ), 0, 300 ) : '',
	);
	if ( $simular ) {
		return array_merge( $res, array( 'aplicado' => false, 'simulado' => true ) );
	}
	$conf = $c;
	if ( $nuevo ) {
		$conf['documentos'][ $tipo ] = $nuevo;
	} else {
		unset( $conf['documentos'][ $tipo ] );
	}
	// Frases que tienen que verse en la página después del cambio.
	$frases = array();
	foreach ( array( 'antes', 'despues' ) as $lado ) {
		if ( isset( $in[ $lado ] ) && isset( $nuevo[ $lado ] ) ) {
			$frases[] = mb_substr( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $nuevo[ $lado ] ) ) ), 0, 40 );
		}
	}
	$r = pd_seo_transaccion(
		array(
			'accion'    => 'lssi-texto-legal',
			'detalle'   => $tipo . ': ' . mb_substr( $res['antes'] . ' ' . $res['despues'], 0, 140 ),
			'objetos'   => array( array( 'tipo' => 'opcion-lssi', 'id' => 1 ) ),
			'urls'      => array( $url ),
			'aplicar'   => function () use ( $conf ) {
				update_option( PD_SEO_LSSI, $conf, true );
				pd_seo_limpiar_cache( 0 );
				return true;
			},
			'verificar' => function ( $tx ) use ( $url, $frases ) {
				if ( '' === $url || ! $frases ) {
					return '';
				}
				$texto = preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( pd_seo_cuerpo_comprobado( $tx, $url ) ), ENT_QUOTES, 'UTF-8' ) );
				foreach ( $frases as $f ) {
					if ( '' !== $f && false === mb_strpos( $texto, html_entity_decode( $f, ENT_QUOTES, 'UTF-8' ) ) ) {
						return 'el texto no aparece en la página (¿no usa el documento «' . $f . '…» de Complianz?)';
					}
				}
				return '';
			},
		)
	);
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	return array_merge( $res, array( 'aplicado' => true, 'cambio' => $r['cambio'], 'comprobacion' => $r['comprobacion'] ) );
}

/* -------------------------------------------------------------------------
 * Cookies de la política de Complianz
 * ---------------------------------------------------------------------- */

function pd_seo_lssi_cookies_tabla() {
	global $wpdb;
	$t = $wpdb->prefix . 'cmplz_cookies';
	return pd_seo_tabla_existe( $t ) ? $t : '';
}

/**
 * Complianz guarda cada cookie una hora en la caché de objetos. Si no se vacía tras tocar la tabla,
 * su asistente lee la copia vieja y, al sincronizar, la vuelve a guardar encima de lo cambiado.
 */
function pd_seo_lssi_vaciar_cookie_cmplz( $id, $servicio = 0 ) {
	wp_cache_delete( 'cmplz_cookie_' . (int) $id, 'complianz' );
	if ( $servicio ) {
		wp_cache_delete( 'cmplz_service_cookies_' . (int) $servicio, 'complianz' );
		wp_cache_delete( 'cmplz_service_' . (int) $servicio, 'complianz' );
	}
	delete_transient( 'cmplz_cookies' );
}

/** Idiomas que tienen cookies en la tabla de Complianz, con cuántas se ven en la política. */
function pd_seo_lssi_cookies_idiomas() {
	global $wpdb;
	$t = pd_seo_lssi_cookies_tabla();
	if ( ! $t ) {
		return array();
	}
	$out = array();
	foreach ( (array) $wpdb->get_results( "SELECT language, COUNT(*) AS n FROM {$t} WHERE deleted = 0 AND ignored = 0 AND showOnPolicy = 1 GROUP BY language", ARRAY_A ) as $f ) { // phpcs:ignore WordPress.DB
		$out[ (string) $f['language'] ] = (int) $f['n'];
	}
	return $out;
}

/** Idioma de las cookies con el que trabajar: el pedido o, si no, el del sitio (no el del usuario). */
function pd_seo_lssi_cookies_idioma( $in ) {
	$pedido = isset( $in['idioma'] ) ? strtolower( substr( preg_replace( '/[^a-zA-Z]/', '', (string) $in['idioma'] ), 0, 2 ) ) : '';
	if ( $pedido ) {
		return $pedido;
	}
	$sitio = (string) get_option( 'WPLANG' );
	return $sitio ? strtolower( substr( $sitio, 0, 2 ) ) : 'en';
}

/** Busca un servicio de Complianz por nombre e idioma; lo crea (sin sincronizar) si no existe. */
function pd_seo_lssi_servicio_id( $nombre, $idioma, $crear, $comparte = false ) {
	global $wpdb;
	$s  = $wpdb->prefix . 'cmplz_services';
	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$s} WHERE name = %s AND language = %s ORDER BY ID LIMIT 1", $nombre, $idioma ) ); // phpcs:ignore WordPress.DB
	if ( $id || ! $crear ) {
		return $id;
	}
	$ok = $wpdb->insert( // phpcs:ignore WordPress.DB
		$s,
		array(
			'name'                => $nombre,
			'slug'                => sanitize_title( $nombre ),
			'serviceType'         => '',
			'category'            => '',
			'thirdParty'          => $comparte ? 1 : 0,
			'sharesData'          => $comparte ? 1 : 0,
			'secondParty'         => 0,
			'privacyStatementURL' => '',
			'language'            => $idioma,
			'isTranslationFrom'   => 0,
			'sync'                => 0,
			'lastUpdatedDate'     => time(),
		)
	);
	return $ok ? (int) $wpdb->insert_id : 0;
}

/** Cookies que salen en la política (idioma de la web), con su servicio. */
function pd_seo_lssi_cookies_ver( $in ) {
	global $wpdb;
	$t = pd_seo_lssi_cookies_tabla();
	if ( ! $t ) {
		return new WP_Error( 'pd_seo_lssi_cookies', 'Esta web no tiene la tabla de cookies de Complianz.' );
	}
	$s      = $wpdb->prefix . 'cmplz_services';
	$idioma = pd_seo_lssi_cookies_idioma( $in );
	$filas  = $wpdb->get_results( $wpdb->prepare( "SELECT c.ID, c.name, c.retention, c.cookieFunction, c.purpose, c.sync, c.isOwnDomainCookie, s.name AS servicio FROM {$t} c LEFT JOIN {$s} s ON s.ID = c.serviceID WHERE c.deleted = 0 AND c.ignored = 0 AND c.showOnPolicy = 1 AND c.language = %s ORDER BY s.name, c.name", $idioma ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$solo   = ! empty( $in['solo_vacias'] );
	$out    = array();
	$vacias = 0;
	foreach ( (array) $filas as $f ) {
		$vacia = '' === trim( (string) $f['retention'] ) || '' === trim( (string) $f['cookieFunction'] );
		$vacias += $vacia ? 1 : 0;
		if ( $solo && ! $vacia ) {
			continue;
		}
		$out[] = array(
			'id'        => (int) $f['ID'],
			'nombre'    => $f['name'],
			'servicio'  => (string) $f['servicio'],
			'finalidad' => (string) $f['purpose'],
			'caducidad' => $f['retention'],
			'funcion'   => $f['cookieFunction'],
			'propia'    => (bool) $f['isOwnDomainCookie'],
			'vacia'     => $vacia,
		);
	}
	return array( 'idioma' => $idioma, 'idiomas' => pd_seo_lssi_cookies_idiomas(), 'total' => count( (array) $filas ), 'vacias' => $vacias, 'sin_servicio' => count( array_filter( (array) $filas, function ( $f ) { return '' === (string) $f['servicio']; } ) ), 'cookies' => $out );
}

/** Completa caducidad y función, u oculta de la política, las cookies indicadas. */
function pd_seo_op_lssi_cookies( $in ) {
	global $wpdb;
	$simular = ! isset( $in['simular'] ) || ! empty( $in['simular'] );
	$t       = pd_seo_lssi_cookies_tabla();
	if ( ! $t ) {
		return new WP_Error( 'pd_seo_lssi_cookies', 'Esta web no tiene la tabla de cookies de Complianz.' );
	}
	$items = isset( $in['cookies'] ) ? (array) $in['cookies'] : array();
	if ( ! $items || count( $items ) > 80 ) {
		return new WP_Error( 'pd_seo_lssi_cookies', 'Envía entre 1 y 80 cookies por llamada.' );
	}
	$cambios       = array();
	$viejos        = array();
	$servicios_txt = array();
	foreach ( $items as $it ) {
		$it = (array) $it;
		$id = isset( $it['id'] ) ? (int) $it['id'] : 0;
		$f  = $id ? $wpdb->get_row( $wpdb->prepare( "SELECT ID, name, language, serviceID, retention, cookieFunction, showOnPolicy FROM {$t} WHERE ID = %d AND deleted = 0", $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB
		if ( ! $f ) {
			return new WP_Error( 'pd_seo_lssi_cookie', 'No existe la cookie con id ' . $id . ' (míralas con «cookies-ver»).' );
		}
		$upd = array();
		if ( ! empty( $it['ocultar'] ) ) {
			$upd['showOnPolicy'] = 0;
		} else {
			if ( isset( $it['caducidad'] ) && '' !== trim( (string) $it['caducidad'] ) ) {
				$upd['retention'] = sanitize_text_field( (string) $it['caducidad'] );
			}
			if ( isset( $it['funcion'] ) && '' !== trim( (string) $it['funcion'] ) ) {
				$upd['cookieFunction'] = sanitize_text_field( (string) $it['funcion'] );
			}
			if ( isset( $it['finalidad'] ) && '' !== trim( (string) $it['finalidad'] ) ) {
				$upd['purpose'] = sanitize_text_field( (string) $it['finalidad'] );
			}
			if ( isset( $it['servicio'] ) && '' !== trim( (string) $it['servicio'] ) ) {
				$nombre_s = sanitize_text_field( (string) $it['servicio'] );
				$sid      = pd_seo_lssi_servicio_id( $nombre_s, (string) $f['language'], ! $simular, ! empty( $it['comparte_datos'] ) );
				if ( ! $sid && ! $simular ) {
					return new WP_Error( 'pd_seo_lssi_cookie', 'No se ha podido crear el servicio «' . $nombre_s . '».' );
				}
				$upd['serviceID'] = $sid; // 0 al simular si aún no existe: se crearía al aplicar.
				$servicios_txt[ (int) $f['ID'] ] = $nombre_s . ( $sid ? '' : ' (se crearía)' );
			}
		}
		if ( ! $upd ) {
			return new WP_Error( 'pd_seo_lssi_cookie', 'La cookie «' . $f['name'] . '» no trae nada que cambiar: caducidad, funcion, servicio, finalidad u ocultar.' );
		}
		$viejos[ (int) $f['ID'] ] = (int) $f['serviceID'];
		$upd['sync'] = 0; // Para que la sincronización de Complianz no lo pise.
		$cambios[]   = array( 'id' => (int) $f['ID'], 'nombre' => $f['name'], 'cambio' => $upd );
	}
	$res = array( 'cookies' => array_map( function ( $c ) use ( $servicios_txt ) { unset( $c['cambio']['sync'] ); if ( isset( $servicios_txt[ $c['id'] ] ) ) { $c['cambio']['servicio'] = $servicios_txt[ $c['id'] ]; unset( $c['cambio']['serviceID'] ); } return $c; }, $cambios ) );
	if ( $simular ) {
		return array_merge( $res, array( 'aplicado' => false, 'simulado' => true ) );
	}
	$url = ! empty( $in['id_pagina'] ) ? pd_seo_url_publica( (int) $in['id_pagina'] ) : '';
	$r   = pd_seo_transaccion(
		array(
			'accion'  => 'cookies-completar',
			'detalle' => count( $cambios ) . ' cookies de la política: ' . mb_substr( implode( ', ', wp_list_pluck( $cambios, 'nombre' ) ), 0, 160 ),
			'objetos' => array_map( function ( $c ) { return array( 'tipo' => 'cmplz-cookie', 'id' => $c['id'] ); }, $cambios ),
			'urls'    => array( $url ),
			'aplicar' => function () use ( $cambios, $t, $viejos ) {
				global $wpdb;
				foreach ( $cambios as $c ) {
					if ( false === $wpdb->update( $t, $c['cambio'], array( 'ID' => $c['id'] ) ) ) { // phpcs:ignore WordPress.DB
						return new WP_Error( 'pd_seo_lssi_cookie', 'No se ha podido guardar la cookie «' . $c['nombre'] . '».' );
					}
					pd_seo_lssi_vaciar_cookie_cmplz( $c['id'], isset( $c['cambio']['serviceID'] ) ? (int) $c['cambio']['serviceID'] : 0 );
					if ( ! empty( $viejos[ $c['id'] ] ) ) {
						wp_cache_delete( 'cmplz_service_cookies_' . (int) $viejos[ $c['id'] ], 'complianz' );
					}
				}
				pd_seo_limpiar_cache( 0 );
				return true;
			},
		)
	);
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	return array_merge( $res, array( 'aplicado' => true, 'cambio' => $r['cambio'], 'comprobacion' => $r['comprobacion'] ) );
}

/* -------------------------------------------------------------------------
 * Enlaces de Elementor y de menús
 * ---------------------------------------------------------------------- */

/** Recoge los enlaces de unos datos de Elementor cuya dirección contiene $buscar. */
function pd_seo_enlaces_elementor( $nodo, $buscar, &$out, $elid = '', $widget = '', $clave = '' ) {
	if ( is_array( $nodo ) ) {
		if ( isset( $nodo['id'], $nodo['elType'] ) ) {
			$elid   = (string) $nodo['id'];
			$widget = isset( $nodo['widgetType'] ) ? (string) $nodo['widgetType'] : (string) $nodo['elType'];
		}
		foreach ( $nodo as $k => $v ) {
			pd_seo_enlaces_elementor( $v, $buscar, $out, $elid, $widget, is_string( $k ) ? $k : $clave );
		}
		return;
	}
	if ( ! is_string( $nodo ) || '' === $nodo ) {
		return;
	}
	if ( 'url' === $clave ) {
		if ( '' === $buscar || false !== strpos( $nodo, $buscar ) ) {
			$out[] = array( 'elemento' => $elid, 'widget' => $widget, 'direccion' => $nodo );
		}
		return;
	}
	if ( false !== strpos( $nodo, 'href=' ) && preg_match_all( '#href\s*=\s*(["\'])(.*?)\1#i', $nodo, $m ) ) {
		foreach ( $m[2] as $h ) {
			if ( '' === $buscar || false !== strpos( $h, $buscar ) ) {
				$out[] = array( 'elemento' => $elid, 'widget' => $widget, 'direccion' => html_entity_decode( $h, ENT_QUOTES ) );
			}
		}
	}
}

/** Sustituye una dirección exacta en los enlaces de unos datos de Elementor. */
function pd_seo_enlace_sustituir( $nodo, $actual, $nuevo, &$n, $clave = '' ) {
	if ( is_array( $nodo ) ) {
		foreach ( $nodo as $k => $v ) {
			$nodo[ $k ] = pd_seo_enlace_sustituir( $v, $actual, $nuevo, $n, is_string( $k ) ? $k : $clave );
		}
		return $nodo;
	}
	if ( ! is_string( $nodo ) || '' === $nodo ) {
		return $nodo;
	}
	if ( 'url' === $clave ) {
		if ( $nodo === $actual ) {
			$n++;
			return $nuevo;
		}
		return $nodo;
	}
	if ( false !== strpos( $nodo, 'href=' ) ) {
		$c    = 0;
		$nodo = str_replace(
			array( 'href="' . $actual . '"', "href='" . $actual . "'", 'href="' . esc_attr( $actual ) . '"' ),
			array( 'href="' . esc_url( $nuevo ) . '"', "href='" . esc_url( $nuevo ) . "'", 'href="' . esc_url( $nuevo ) . '"' ),
			$nodo,
			$c
		);
		$n += $c;
	}
	return $nodo;
}

/** Enlaces (Elementor y menús) cuya dirección contiene un texto. */
function pd_seo_enlaces_ver( $in ) {
	global $wpdb;
	$buscar = isset( $in['buscar'] ) ? (string) $in['buscar'] : '';
	$out    = array( 'elementor' => array(), 'menus' => array() );
	if ( ! empty( $in['id'] ) ) {
		$p = pd_seo_post( (int) $in['id'] );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$ids = array( $p->ID );
	} else {
		if ( mb_strlen( $buscar ) < 3 ) {
			return new WP_Error( 'pd_seo_enlaces', 'Indica «buscar» (3 caracteres o más) o el id de una página o plantilla.' );
		}
		$ids = pd_seo_buscar_posts( $buscar, 80 );
	}
	foreach ( $ids as $pid ) {
		$datos = pd_seo_elementor_datos( $pid );
		if ( ! $datos ) {
			continue;
		}
		$enl = array();
		pd_seo_enlaces_elementor( $datos, $buscar, $enl );
		if ( $enl ) {
			$p                  = get_post( $pid );
			$out['elementor'][] = array( 'id' => $pid, 'tipo' => $p->post_type, 'titulo' => $p->post_title, 'enlaces' => array_slice( $enl, 0, 60 ) );
		}
	}
	if ( '' !== $buscar ) {
		$filas = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, m.meta_value AS url FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_menu_item_url' WHERE p.post_type = 'nav_menu_item' AND p.post_status = 'publish' AND m.meta_value LIKE %s LIMIT 60", '%' . $wpdb->esc_like( $buscar ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB
		foreach ( (array) $filas as $f ) {
			$menus          = wp_get_object_terms( (int) $f['ID'], 'nav_menu', array( 'fields' => 'names' ) );
			$out['menus'][] = array( 'menu_item' => (int) $f['ID'], 'texto' => $f['post_title'], 'direccion' => $f['url'], 'menu' => is_array( $menus ) ? implode( ', ', $menus ) : '' );
		}
	}
	return $out;
}

/** Deja $nuevo como dirección completa de la propia web, o WP_Error. */
function pd_seo_enlace_destino( $nuevo ) {
	$nuevo = trim( (string) $nuevo );
	if ( 0 === strpos( $nuevo, '/' ) && 0 !== strpos( $nuevo, '//' ) ) {
		$nuevo = home_url( $nuevo );
	}
	$nuevo = esc_url_raw( $nuevo );
	if ( '' === $nuevo || ! pd_seo_url_propia( $nuevo ) ) {
		return new WP_Error( 'pd_seo_enlace', 'El destino tiene que ser una dirección de esta misma web.' );
	}
	$c = pd_seo_comprobar( $nuevo );
	if ( 200 !== (int) $c['codigo'] ) {
		return new WP_Error( 'pd_seo_enlace', 'El destino no carga (código ' . (int) $c['codigo'] . '): no cambio el enlace.' );
	}
	return $nuevo;
}

function pd_seo_op_enlace_cambiar( $in ) {
	$simular = ! isset( $in['simular'] ) || ! empty( $in['simular'] );
	$nuevo   = pd_seo_enlace_destino( isset( $in['nuevo'] ) ? $in['nuevo'] : '' );
	if ( is_wp_error( $nuevo ) ) {
		return $nuevo;
	}

	// Elemento de menú.
	if ( ! empty( $in['menu_item'] ) ) {
		$mid = (int) $in['menu_item'];
		if ( 'nav_menu_item' !== get_post_type( $mid ) || 'custom' !== get_post_meta( $mid, '_menu_item_type', true ) ) {
			return new WP_Error( 'pd_seo_enlace', 'Ese id no es un enlace personalizado de un menú (los que apuntan a una página cambian solos con ella).' );
		}
		$antes = (string) get_post_meta( $mid, '_menu_item_url', true );
		$res   = array( 'menu_item' => $mid, 'antes' => $antes, 'nuevo' => $nuevo );
		if ( $simular || $antes === $nuevo ) {
			return array_merge( $res, array( 'aplicado' => false, 'simulado' => (bool) $simular ) );
		}
		$r = pd_seo_transaccion(
			array(
				'accion'  => 'enlace-cambiar',
				'detalle' => 'Menú: ' . $antes . ' → ' . $nuevo,
				'objetos' => array( array( 'tipo' => 'menu-item', 'id' => $mid ) ),
				'aplicar' => function () use ( $mid, $nuevo ) {
					update_post_meta( $mid, '_menu_item_url', wp_slash( $nuevo ) );
					pd_seo_limpiar_cache( 0 );
					return true;
				},
			)
		);
		return is_wp_error( $r ) ? $r : array_merge( $res, array( 'aplicado' => true, 'cambio' => $r['cambio'], 'comprobacion' => $r['comprobacion'] ) );
	}

	// Enlace de Elementor.
	$p = pd_seo_post( isset( $in['id'] ) ? (int) $in['id'] : 0 );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	$actual = isset( $in['actual'] ) ? (string) $in['actual'] : '';
	if ( strlen( $actual ) < 2 ) {
		return new WP_Error( 'pd_seo_enlace', 'Indica «actual»: la dirección tal como sale en «enlaces-ver».' );
	}
	$datos = pd_seo_elementor_datos( $p->ID );
	if ( ! $datos ) {
		return new WP_Error( 'pd_seo_enlace', 'Esa página no está hecha con Elementor.' );
	}
	$n      = 0;
	$nuevos = pd_seo_enlace_sustituir( $datos, $actual, $nuevo, $n );
	$res    = array( 'id' => $p->ID, 'titulo' => $p->post_title, 'actual' => $actual, 'nuevo' => $nuevo, 'apariciones' => $n );
	if ( isset( $in['esperadas'] ) && (int) $in['esperadas'] !== $n ) {
		return array_merge( $res, array( 'aplicado' => false, 'motivo' => sprintf( 'Se esperaban %d apariciones y hay %d: no se cambia nada.', (int) $in['esperadas'], $n ) ) );
	}
	if ( $simular || 0 === $n ) {
		return array_merge( $res, array( 'aplicado' => false, 'simulado' => (bool) $simular ) );
	}
	if ( function_exists( 'pd_seo_editando' ) && pd_seo_editando( $p->ID ) ) {
		return new WP_Error( 'pd_seo_bloqueada', 'La página «' . $p->post_title . '» está abierta en el editor. Ciérrala antes de cambiarla desde aquí, o espera un par de minutos.' );
	}
	$r = pd_seo_transaccion(
		array(
			'accion'  => 'enlace-cambiar',
			'detalle' => $p->post_title . ': ' . $actual . ' → ' . $nuevo,
			'objetos' => array( array( 'tipo' => 'post', 'id' => $p->ID ) ),
			'urls'    => array( pd_seo_url_publica( $p->ID ) ),
			'aplicar' => function () use ( $p, $nuevos ) {
				pd_seo_elementor_guardar( $p->ID, $nuevos );
				if ( ! is_array( pd_seo_elementor_datos( $p->ID ) ) ) {
					return new WP_Error( 'pd_seo_elementor', 'Los datos de Elementor no se han guardado bien.' );
				}
				return true;
			},
		)
	);
	return is_wp_error( $r ) ? $r : array_merge( $res, array( 'aplicado' => true, 'cambio' => $r['cambio'], 'comprobacion' => $r['comprobacion'] ) );
}

/* -------------------------------------------------------------------------
 * Funciones para el MCP
 * ---------------------------------------------------------------------- */

add_action(
	'wp_abilities_api_init',
	function () {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'pd_seo_registrar' ) ) {
			return;
		}
		$simular = array( 'type' => 'boolean', 'default' => true, 'description' => 'true: solo dice qué cambiaría. false: lo aplica.' );
		$nota    = ' Comprueba la página antes y después y se deshace solo si algo falla.';

		pd_seo_registrar(
			'lssi-estado',
			'Estado LSSI: cookies y terceros',
			'Dice si Complianz y su bloqueador están activos, qué reglas de bloqueo y textos legales propios hay, y qué scripts e iframes de otros dominios se cargan en una página (por defecto la portada) antes de elegir en el aviso de cookies. Solo lectura.',
			array( 'url' => array( 'type' => 'string', 'description' => 'Página a mirar. Por defecto, la portada.' ) ),
			array(),
			'pd_seo_lssi_estado',
			true
		);

		pd_seo_registrar(
			'lssi-bloquear',
			'Bloquear un tercero hasta el consentimiento',
			'Hace que los scripts e iframes de un servicio externo no se carguen hasta que el visitante acepte su categoría de cookies (lo aplica el bloqueador de Complianz). «nombre» puede ser un servicio conocido (google-tag-manager, trustindex, covermanager, facebook, tripadvisor) o uno propio con «patrones» (trozos de la dirección del script o del iframe). Tras aplicar comprueba que ya no se carga; si sigue, se deshace. Con quitar=true elimina la regla.' . $nota,
			array(
				'nombre'    => array( 'type' => 'string' ),
				'patrones'  => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Solo para servicios no conocidos, p. ej. ["cdn.ejemplo.com"].' ),
				'categoria' => array( 'type' => 'string', 'enum' => array( 'statistics', 'marketing', 'preferences' ) ),
				'marcador'  => array( 'type' => 'boolean', 'default' => true, 'description' => 'Muestra en su lugar el aviso «acepta las cookies para ver este contenido».' ),
				'url'       => array( 'type' => 'string', 'description' => 'Página donde se ve el servicio, para comprobarla. Por defecto, la portada.' ),
				'quitar'    => array( 'type' => 'boolean', 'default' => false ),
				'simular'   => $simular,
			),
			array( 'nombre' ),
			'pd_seo_op_lssi_bloquear',
			false
		);

		pd_seo_registrar(
			'lssi-texto-legal',
			'Poner un texto delante o detrás de un documento legal de Complianz',
			'Añade un bloque propio delante («antes») o detrás («despues») del aviso legal (impressum), la política de cookies (cookie-statement), la de privacidad (privacy-statement) o el descargo (disclaimer) que genera Complianz, esté donde esté pintado. Sirve para la identificación del titular (denominación, NIF, domicilio completo, contacto) y para apartados que Complianz no escribe (cookies propias y de terceros). Sustituye el texto anterior de ese lado; vacío lo quita. Con «id» (la página del documento) comprueba que el texto se ve.' . $nota,
			array(
				'documento' => array( 'type' => 'string', 'enum' => array( 'impressum', 'cookie-statement', 'privacy-statement', 'disclaimer' ) ),
				'antes'     => array( 'type' => 'string', 'description' => 'HTML sencillo (títulos, párrafos, listas, tablas).' ),
				'despues'   => array( 'type' => 'string' ),
				'id'        => array( 'type' => 'integer', 'description' => 'ID de la página donde está el documento.' ),
				'simular'   => $simular,
			),
			array( 'documento' ),
			'pd_seo_op_lssi_texto_legal',
			false
		);

		pd_seo_registrar(
			'cookies-ver',
			'Ver las cookies de la política de Complianz',
			'Lista las cookies que salen en la política de cookies (nombre, servicio, finalidad, caducidad, función, si es propia), marca las que están vacías y cuenta las que no tienen servicio (salen como «Misceláneas, pendiente de investigación»). Solo lectura.',
			array(
				'solo_vacias' => array( 'type' => 'boolean', 'default' => false ),
				'idioma'      => array( 'type' => 'string', 'description' => 'Idioma de la lista de cookies (es, ca, en…). Por defecto, el del sitio. «idiomas» en la respuesta dice cuáles hay.' ),
			),
			array(),
			'pd_seo_lssi_cookies_ver',
			true
		);

		pd_seo_registrar(
			'cookies-completar',
			'Completar u ocultar cookies de la política',
			'Para cada cookie (por su id de «cookies-ver»): escribe su caducidad y su función, le asigna servicio y finalidad, o la oculta de la política (ocultar=true) si no es una cookie que la web instale a los visitantes. Deja de sincronizarla con la base de datos de Complianz para que no se pise.' . $nota,
			array(
				'cookies'   => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'        => array( 'type' => 'integer' ),
							'caducidad' => array( 'type' => 'string' ),
							'funcion'   => array( 'type' => 'string' ),
							'servicio'  => array( 'type' => 'string', 'description' => 'Nombre del servicio al que pertenece (Complianz, WordPress, WooCommerce…). Si no existe en ese idioma, se crea.' ),
							'finalidad' => array( 'type' => 'string', 'description' => 'Finalidad tal como la muestra la política: Funcional, Preferencias, Estadísticas, Marketing.' ),
							'comparte_datos' => array( 'type' => 'boolean', 'description' => 'Solo al crear un servicio: si comparte datos con terceros.' ),
							'ocultar'   => array( 'type' => 'boolean' ),
						),
						'required'   => array( 'id' ),
					),
				),
				'id_pagina' => array( 'type' => 'integer', 'description' => 'ID de la página de la política, para comprobarla.' ),
				'simular'   => $simular,
			),
			array( 'cookies' ),
			'pd_seo_op_lssi_cookies',
			false
		);

		pd_seo_registrar(
			'enlaces-ver',
			'Ver enlaces de Elementor y de los menús',
			'Lista los enlaces cuya dirección contiene un texto (p. ej. /cookies), en páginas y plantillas de Elementor (cabecera, pie…) y en los menús, con el id de la página y del elemento o del elemento de menú. Con «id» lista todos los de esa página o plantilla. Solo lectura.',
			array( 'buscar' => array( 'type' => 'string' ), 'id' => array( 'type' => 'integer' ) ),
			array(),
			'pd_seo_enlaces_ver',
			true
		);

		pd_seo_registrar(
			'enlace-cambiar',
			'Cambiar la dirección de un enlace',
			'Cambia la dirección de un enlace de Elementor (id de la página o plantilla + «actual», la dirección exacta que sale en «enlaces-ver») o de un enlace personalizado de un menú (menu_item). El destino tiene que ser una página de esta misma web que cargue. Con «esperadas» solo aplica si el número de apariciones coincide.' . $nota,
			array(
				'id'        => array( 'type' => 'integer' ),
				'actual'    => array( 'type' => 'string' ),
				'menu_item' => array( 'type' => 'integer' ),
				'nuevo'     => array( 'type' => 'string', 'description' => 'Dirección completa o ruta que empiece por /.' ),
				'esperadas' => array( 'type' => 'integer' ),
				'simular'   => $simular,
			),
			array( 'nuevo' ),
			'pd_seo_op_enlace_cambiar',
			false
		);
	},
	20
);
