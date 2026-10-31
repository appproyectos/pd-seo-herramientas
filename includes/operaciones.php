<?php
/**
 * Operaciones de cambio. Todas pasan por pd_seo_transaccion() y admiten simulación.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * SEO de Rank Math
 * ---------------------------------------------------------------------- */

/**
 * $campos: titulo, descripcion, palabra_clave, robots (array), canonica.
 */
function pd_seo_op_editar_seo( $id, $campos, $simular = false, $linea_base = array() ) {
	$p = pd_seo_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	$nuevos = array();
	$mapa   = array( 'titulo' => 'rank_math_title', 'descripcion' => 'rank_math_description', 'palabra_clave' => 'rank_math_focus_keyword' );
	foreach ( $mapa as $c => $meta ) {
		if ( isset( $campos[ $c ] ) ) {
			$nuevos[ $meta ] = sanitize_text_field( $campos[ $c ] );
		}
	}
	if ( isset( $campos['robots'] ) ) {
		$validos                     = array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' );
		$nuevos['rank_math_robots'] = array_values( array_intersect( (array) $campos['robots'], $validos ) );
	}
	if ( isset( $campos['canonica'] ) ) {
		$nuevos['rank_math_canonical_url'] = esc_url_raw( $campos['canonica'] );
		$can = $nuevos['rank_math_canonical_url'];
		if ( '' !== $can && 0 === strpos( $can, '/' ) && 0 !== strpos( $can, '//' ) ) {
			$can                               = home_url( $can );
			$nuevos['rank_math_canonical_url'] = $can;
		}
		if ( '' !== $can && ! pd_seo_url_propia( $can ) ) {
			return new WP_Error( 'pd_seo_canonica', 'La URL canónica apunta a otro dominio: eso cede el posicionamiento de esta página a otra web. No la pongo.' );
		}
	}
	$actual = pd_seo_rank_math( $p->ID );
	$dif    = array();
	foreach ( $nuevos as $k => $v ) {
		$a = $actual[ $k ];
		if ( is_array( $v ) ? ( (array) $a !== $v ) : ( (string) $a !== $v ) ) {
			$dif[ $k ] = array( 'antes' => $a, 'despues' => $v );
		}
	}
	if ( ! $dif ) {
		return array( 'sin_cambios' => true, 'id' => $p->ID );
	}
	if ( $simular ) {
		return array( 'simulado' => true, 'id' => $p->ID, 'diferencias' => $dif );
	}
	$es_portada = (int) get_option( 'page_on_front' ) === (int) $p->ID;
	return pd_seo_transaccion(
		array(
			'accion'           => 'editar-seo',
			'detalle'          => $p->post_title . ': ' . implode( ', ', array_keys( $dif ) ),
			'objetos'          => array( array( 'tipo' => 'post', 'id' => $p->ID ) ),
			'urls'             => array( pd_seo_url_publica( $p->ID ) ),
			'comprobar_inicio' => $es_portada || ! pd_seo_url_publica( $p->ID ),
			'linea_base'       => $linea_base,
			'aplicar'          => function () use ( $p, $dif ) {
				foreach ( $dif as $k => $d ) {
					if ( '' === $d['despues'] || array() === $d['despues'] ) {
						delete_post_meta( $p->ID, $k );
					} else {
						update_post_meta( $p->ID, $k, wp_slash( $d['despues'] ) );
					}
				}
				return array( 'id' => $p->ID, 'diferencias' => $dif );
			},
		)
	);
}

/* -------------------------------------------------------------------------
 * Texto alternativo
 * ---------------------------------------------------------------------- */

/** Busca el ID de una imagen por su ruta dentro de uploads (p. ej. 2024/11/foto.jpg). */
function pd_seo_id_por_archivo( $archivo ) {
	$up = wp_get_upload_dir();
	$id = attachment_url_to_postid( trailingslashit( $up['baseurl'] ) . ltrim( $archivo, '/' ) );
	return (int) $id;
}

/**
 * $imagenes: lista de array( 'id' => int | 'archivo' => ruta, 'alt' => texto ).
 * $url: página donde se ven, para comprobarla (opcional).
 */
function pd_seo_op_alt( $imagenes, $solo_vacias = true, $simular = false, $url = '' ) {
	$cambios  = array();
	$omitidas = array();
	foreach ( (array) $imagenes as $img ) {
		$id = isset( $img['id'] ) ? (int) $img['id'] : 0;
		if ( ! $id && ! empty( $img['archivo'] ) ) {
			$id = pd_seo_id_por_archivo( $img['archivo'] );
		}
		$ref = $id ? $id : ( isset( $img['archivo'] ) ? $img['archivo'] : '?' );
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			$omitidas[] = array( 'imagen' => $ref, 'motivo' => 'no es una imagen de la biblioteca' );
			continue;
		}
		$antes = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		$nuevo = sanitize_text_field( isset( $img['alt'] ) ? $img['alt'] : '' );
		if ( $solo_vacias && '' !== trim( $antes ) ) {
			$omitidas[] = array( 'imagen' => $id, 'motivo' => 'ya tenía texto', 'texto' => $antes );
			continue;
		}
		if ( $antes === $nuevo ) {
			$omitidas[] = array( 'imagen' => $id, 'motivo' => 'ya tenía ese texto' );
			continue;
		}
		$cambios[ $id ] = array( 'id' => $id, 'antes' => $antes, 'alt' => $nuevo );
	}
	if ( ! $cambios || $simular ) {
		return array( 'simulado' => (bool) $simular, 'cambios' => array_values( $cambios ), 'omitidas' => $omitidas );
	}
	$objetos = array();
	foreach ( array_keys( $cambios ) as $id ) {
		$objetos[] = array( 'tipo' => 'adjunto', 'id' => $id );
	}
	$r = pd_seo_transaccion(
		array(
			'accion'  => 'texto-alternativo',
			'detalle' => count( $cambios ) . ' imágenes: ' . implode( ', ', array_keys( $cambios ) ),
			'objetos' => $objetos,
			'urls'    => array( $url ),
			'aplicar' => function () use ( $cambios, $url ) {
				foreach ( $cambios as $id => $c ) {
					update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $c['alt'] ) );
				}
				// La página donde se ven sirve el texto nuevo al momento (si no, WP Rocket seguiría con el antiguo).
				$pagina = $url ? url_to_postid( $url ) : 0;
				if ( $pagina ) {
					pd_seo_limpiar_cache( $pagina );
				}
				return array_values( $cambios );
			},
		)
	);
	if ( is_array( $r ) ) {
		$r['omitidas'] = $omitidas;
	}
	return $r;
}

/* -------------------------------------------------------------------------
 * Sustituir texto
 * ---------------------------------------------------------------------- */

/** Cuenta y prepara la sustitución en un post. */
function pd_seo_preparar_sustitucion( $p, $buscar, $reemplazar, $campos ) {
	$cuentas = array( 'titulo' => 0, 'extracto' => 0, 'contenido' => 0, 'elementor' => 0 );
	$nuevo   = array();
	if ( in_array( 'titulo', $campos, true ) ) {
		$cuentas['titulo']   = substr_count( $p->post_title, $buscar );
		$nuevo['post_title'] = str_replace( $buscar, $reemplazar, $p->post_title );
	}
	if ( in_array( 'extracto', $campos, true ) ) {
		$cuentas['extracto']   = substr_count( $p->post_excerpt, $buscar );
		$nuevo['post_excerpt'] = str_replace( $buscar, $reemplazar, $p->post_excerpt );
	}
	if ( in_array( 'contenido', $campos, true ) ) {
		$cuentas['contenido']  = substr_count( $p->post_content, $buscar );
		$nuevo['post_content'] = str_replace( $buscar, $reemplazar, $p->post_content );
	}
	$datos_nuevos = null;
	if ( in_array( 'elementor', $campos, true ) ) {
		$datos = pd_seo_elementor_datos( $p->ID );
		if ( $datos ) {
			$c                    = 0;
			$datos_nuevos         = pd_seo_elementor_sustituir( $datos, $buscar, $reemplazar, $c );
			$cuentas['elementor'] = $c;
		}
	}
	return array( $cuentas, $nuevo, $datos_nuevos );
}

function pd_seo_op_sustituir( $id, $buscar, $reemplazar, $campos = array(), $esperadas = null, $simular = true ) {
	$p = pd_seo_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	$buscar = (string) $buscar;
	if ( mb_strlen( $buscar ) < 2 ) {
		return new WP_Error( 'pd_seo_corto', 'El texto a buscar es demasiado corto.' );
	}
	$reemplazar = wp_kses_post( (string) $reemplazar );
	$campos     = $campos ? (array) $campos : array( 'titulo', 'extracto', 'contenido', 'elementor' );
	if ( in_array( 'elementor', $campos, true ) && ! $simular && function_exists( 'pd_seo_editando' ) && pd_seo_editando( $p->ID ) ) {
		return new WP_Error( 'pd_seo_bloqueada', 'La página «' . $p->post_title . '» está abierta en el editor. Ciérrala antes de cambiarla desde aquí, o espera un par de minutos.' );
	}

	list( $cuentas, $nuevo, $datos_nuevos ) = pd_seo_preparar_sustitucion( $p, $buscar, $reemplazar, $campos );
	$total = array_sum( $cuentas );
	$res   = array( 'id' => $p->ID, 'titulo' => $p->post_title, 'apariciones' => $total, 'por_campo' => $cuentas );
	if ( null !== $esperadas && (int) $esperadas !== $total ) {
		$res['aplicado'] = false;
		$res['motivo']   = sprintf( 'Se esperaban %d apariciones y hay %d: no se cambia nada.', (int) $esperadas, $total );
		return $res;
	}
	if ( $simular || 0 === $total ) {
		$res['aplicado'] = false;
		$res['simulado'] = (bool) $simular;
		return $res;
	}
	$url = pd_seo_url_publica( $p->ID );
	$r   = pd_seo_transaccion(
		array(
			'accion'  => 'sustituir-texto',
			'detalle' => $p->post_title . ': «' . mb_substr( $buscar, 0, 80 ) . '» → «' . mb_substr( $reemplazar, 0, 80 ) . '»',
			'objetos' => array( array( 'tipo' => 'post', 'id' => $p->ID ) ),
			'urls'    => array( $url ),
			'aplicar' => function () use ( $p, $nuevo, $cuentas, $datos_nuevos ) {
				$upd = array( 'ID' => $p->ID );
				foreach ( array( 'post_title' => 'titulo', 'post_excerpt' => 'extracto', 'post_content' => 'contenido' ) as $campo => $nombre ) {
					if ( isset( $nuevo[ $campo ] ) && $cuentas[ $nombre ] > 0 ) {
						$upd[ $campo ] = $nuevo[ $campo ];
					}
				}
				if ( count( $upd ) > 1 ) {
					$ok = wp_update_post( wp_slash( $upd ), true );
					if ( is_wp_error( $ok ) ) {
						return $ok;
					}
				}
				if ( $datos_nuevos && $cuentas['elementor'] > 0 ) {
					pd_seo_elementor_guardar( $p->ID, $datos_nuevos );
					if ( ! is_array( pd_seo_elementor_datos( $p->ID ) ) ) {
						return new WP_Error( 'pd_seo_elementor', 'Los datos de Elementor no se han guardado bien.' );
					}
				}
				return true;
			},
		)
	);
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	return array_merge( $res, array( 'aplicado' => true, 'cambio' => $r['cambio'], 'comprobacion' => $r['comprobacion'] ) );
}

/** Posts (incluidas plantillas de Elementor) que contienen un texto. */
function pd_seo_buscar_posts( $buscar, $limite = 50 ) {
	global $wpdb;
	$json   = substr( wp_json_encode( $buscar ), 1, -1 ); // Elementor guarda los acentos como í.
	$like1  = '%' . $wpdb->esc_like( $buscar ) . '%';
	$like2  = '%' . $wpdb->esc_like( $json ) . '%';
	$ids    = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_data'
			 WHERE p.post_type NOT IN ('revision','attachment','nav_menu_item') AND p.post_status IN ('publish','private','draft','pending','future')
			 AND ( p.post_title LIKE %s OR p.post_content LIKE %s OR p.post_excerpt LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s )
			 ORDER BY p.ID LIMIT %d",
			$like1,
			$like1,
			$like1,
			$like1,
			$like2,
			(int) $limite
		)
	);
	$tipos = pd_seo_tipos_permitidos();
	return array_values(
		array_filter(
			array_map( 'intval', $ids ),
			function ( $pid ) use ( $tipos ) {
				$p = get_post( $pid );
				return $p && in_array( $p->post_type, $tipos, true ) && '' === (string) $p->post_password;
			}
		)
	);
}

/* -------------------------------------------------------------------------
 * Categorías y estado
 * ---------------------------------------------------------------------- */

function pd_seo_op_categorias( $id, $slugs, $simular = false ) {
	$p = pd_seo_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	if ( 'post' !== $p->post_type ) {
		return new WP_Error( 'pd_seo_tipo', 'Solo las entradas tienen categorías.' );
	}
	$ids = array();
	$no  = array();
	foreach ( (array) $slugs as $slug ) {
		$t = get_term_by( 'slug', sanitize_title( $slug ), 'category' );
		if ( $t ) {
			$ids[] = (int) $t->term_id;
		} else {
			$no[] = $slug;
		}
	}
	$existentes = wp_list_pluck( get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false ) ), 'name', 'slug' );
	if ( $no || ! $ids ) {
		return array( 'aplicado' => false, 'no_existen' => $no, 'existentes' => $existentes );
	}
	$antes = wp_get_post_terms( $p->ID, 'category', array( 'fields' => 'slugs' ) );
	if ( $simular ) {
		return array( 'simulado' => true, 'antes' => $antes, 'despues' => array_values( (array) $slugs ) );
	}
	$r = pd_seo_transaccion(
		array(
			'accion'  => 'categorias',
			'detalle' => $p->post_title . ': ' . implode( ', ', $antes ) . ' → ' . implode( ', ', (array) $slugs ),
			'objetos' => array( array( 'tipo' => 'post', 'id' => $p->ID ) ),
			'urls'    => array( pd_seo_url_publica( $p->ID ) ),
			'aplicar' => function () use ( $p, $ids ) {
				$ok = wp_set_post_categories( $p->ID, $ids, false );
				return is_wp_error( $ok ) ? $ok : true;
			},
		)
	);
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$r['categorias'] = wp_get_post_terms( $p->ID, 'category', array( 'fields' => 'names' ) );
	return $r;
}

function pd_seo_op_estado( $id, $estado ) {
	$p = pd_seo_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	$estado = sanitize_key( $estado );
	if ( ! in_array( $estado, array( 'publish', 'draft', 'pending', 'private' ), true ) ) {
		return new WP_Error( 'pd_seo_estado', 'Estado no permitido. Nunca se borra nada.' );
	}
	if ( $estado === $p->post_status ) {
		return array( 'sin_cambios' => true, 'estado' => $estado );
	}
	$url_antes = get_permalink( $p );
	return pd_seo_transaccion(
		array(
			'accion'               => 'estado',
			'detalle'              => $p->post_title . ': ' . $p->post_status . ' → ' . $estado,
			'objetos'              => array( array( 'tipo' => 'post', 'id' => $p->ID ) ),
			'urls'                 => array( $url_antes ),
			'no_comprobar_despues' => 'publish' === $estado ? array() : array( $url_antes ),
			'aplicar'              => function () use ( $p, $estado ) {
				$ok = wp_update_post( array( 'ID' => $p->ID, 'post_status' => $estado ), true );
				return is_wp_error( $ok ) ? $ok : array( 'estado' => get_post_status( $p->ID ), 'enlace' => get_permalink( $p->ID ) );
			},
			'verificar'            => function () use ( $p, $estado ) {
				if ( 'publish' !== $estado ) {
					return '';
				}
				$c = pd_seo_comprobar( get_permalink( $p->ID ) );
				return 200 === (int) $c['codigo'] && 0 === (int) $c['fatal'] ? '' : 'la página publicada no carga o muestra un error (' . $c['codigo'] . ')';
			},
		)
	);
}

/* -------------------------------------------------------------------------
 * Redirecciones de Rank Math
 * ---------------------------------------------------------------------- */

/** ¿Existe la tabla? (consulta portable, sin SHOW TABLES). */
function pd_seo_tabla_existe( $t ) {
	global $wpdb;
	static $cache = array();
	if ( ! isset( $cache[ $t ] ) ) {
		$antes = $wpdb->suppress_errors( true );
		$cache[ $t ] = false !== $wpdb->query( "SELECT 1 FROM {$t} LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL -- nombre de tabla interno.
		$wpdb->suppress_errors( $antes );
	}
	return $cache[ $t ];
}

function pd_seo_redir_tabla() {
	global $wpdb;
	$t = $wpdb->prefix . 'rank_math_redirections';
	return pd_seo_tabla_existe( $t ) ? $t : '';
}

function pd_seo_redir_fila( $id ) {
	global $wpdb;
	$t = pd_seo_redir_tabla();
	if ( ! $t ) {
		return null;
	}
	$f = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A );
	return $f ? $f : null;
}

function pd_seo_redir_limpiar_cache( $id = 0, $origen = '' ) {
	global $wpdb;
	$t = $wpdb->prefix . 'rank_math_redirections_cache';
	if ( ! pd_seo_tabla_existe( $t ) ) {
		return;
	}
	if ( $id ) {
		$wpdb->delete( $t, array( 'redirection_id' => (int) $id ) );
	}
	if ( '' !== $origen ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE from_url LIKE %s", '%' . $wpdb->esc_like( trim( $origen, '/' ) ) . '%' ) );
	}
}

/** Origen relativo sin dominio ni barra inicial. */
function pd_seo_redir_normalizar( $origen ) {
	$o = trim( (string) $origen );
	$o = preg_replace( '#^https?://[^/]+#i', '', $o );
	return ltrim( $o, '/' );
}

/** Reglas (de cualquier estado) cuyo origen coincide exactamente. */
function pd_seo_redir_buscar_origen( $origen ) {
	global $wpdb;
	$t = pd_seo_redir_tabla();
	if ( ! $t ) {
		return array();
	}
	$o     = trim( pd_seo_redir_normalizar( $origen ), '/' );
	$filas = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE sources LIKE %s AND status <> 'trashed'", '%' . $wpdb->esc_like( $o ) . '%' ), ARRAY_A );
	$out   = array();
	foreach ( $filas as $f ) {
		foreach ( (array) pd_seo_deserializar( $f['sources'] ) as $s ) {
			if ( isset( $s['pattern'] ) && trim( $s['pattern'], '/' ) === $o ) {
				$out[] = $f;
				break;
			}
		}
	}
	return $out;
}

/** ¿Coinciden dos direcciones (con o sin dominio y barra final)? */
function pd_seo_misma_url( $a, $b ) {
	$n = function ( $u ) {
		$u = preg_replace( '#^https?://[^/]+#i', '', trim( $u ) );
		return '/' . trim( $u, '/' );
	};
	return $n( $a ) === $n( $b );
}

function pd_seo_op_redir_crear( $origen, $destino, $codigo = 301, $simular = false, $forzar = false ) {
	$t = pd_seo_redir_tabla();
	if ( ! $t ) {
		return new WP_Error( 'pd_seo_sin_rank_math', 'No está el módulo de redirecciones de Rank Math.' );
	}
	$codigo  = in_array( (int) $codigo, array( 301, 302, 307, 410, 451 ), true ) ? (int) $codigo : 301;
	$o       = pd_seo_redir_normalizar( $origen );
	$destino = esc_url_raw( 0 === strpos( $destino, '/' ) ? home_url( $destino ) : $destino );
	if ( '' === trim( $o, '/' ) ) {
		return new WP_Error( 'pd_seo_origen', 'Falta el origen.' );
	}
	if ( $codigo < 400 && pd_seo_misma_url( $destino, home_url( '/' ) ) && ! $forzar ) {
		return new WP_Error( 'pd_seo_a_inicio', 'No redirijo a la portada: Google lo trata como un error 404. Busca la página equivalente.' );
	}
	$existentes = pd_seo_redir_buscar_origen( $o );
	foreach ( $existentes as $f ) {
		if ( 'active' === $f['status'] ) {
			return array( 'sin_cambios' => true, 'motivo' => 'Ya hay una regla activa con ese origen.', 'regla' => (int) $f['id'], 'destino' => $f['url_to'] );
		}
	}
	$url_origen = home_url( '/' . $o );
	$c_origen   = pd_seo_comprobar( $url_origen, false );
	if ( 200 === (int) $c_origen['codigo'] && ! $forzar ) {
		return new WP_Error( 'pd_seo_origen_vivo', 'La dirección de origen carga una página (200). Redirigirla la ocultaría.' );
	}
	if ( $codigo < 400 ) {
		$c_destino = pd_seo_url_propia( $destino ) ? pd_seo_comprobar( $destino, false ) : pd_seo_comprobar_externo( $destino );
		if ( 200 !== (int) $c_destino['codigo'] ) {
			return new WP_Error( 'pd_seo_destino', 'El destino no carga bien (código ' . $c_destino['codigo'] . ').' );
		}
	}
	if ( $simular ) {
		return array( 'simulado' => true, 'origen' => $o, 'origen_hoy' => $c_origen['codigo'], 'destino' => $destino, 'codigo' => $codigo );
	}
	return pd_seo_transaccion(
		array(
			'accion'    => 'redireccion-crear',
			'detalle'   => '/' . $o . ' → ' . $destino . ' (' . $codigo . ')',
			'objetos'   => array(),
			'urls'      => array(),
			'aplicar'   => function ( $tx ) use ( $o, $destino, $codigo ) {
				global $wpdb;
				$t  = pd_seo_redir_tabla();
				$id = 0;
				// Primero con la clase de Rank Math, que normaliza como él quiere.
				if ( class_exists( '\RankMath\Redirections\Redirection' ) && method_exists( '\RankMath\Redirections\Redirection', 'from' ) ) {
					try {
						$r  = \RankMath\Redirections\Redirection::from(
							array(
								'sources'     => array( array( 'pattern' => $o, 'comparison' => 'exact' ) ),
								'url_to'      => $destino,
								'header_code' => $codigo,
								'status'      => 'active',
							)
						);
						$id = (int) $r->save();
					} catch ( Throwable $e ) {
						$id = 0;
					}
				}
				if ( ! $id || ! pd_seo_redir_fila( $id ) ) {
					$ahora = current_time( 'mysql' );
					$wpdb->insert(
						$t,
						array(
							'sources'       => maybe_serialize( array( array( 'ignore' => '', 'pattern' => trim( $o, '/' ), 'comparison' => 'exact' ) ) ),
							'url_to'        => $destino,
							'header_code'   => $codigo,
							'hits'          => 0,
							'status'        => 'active',
							'created'       => $ahora,
							'updated'       => $ahora,
							'last_accessed' => '0000-00-00 00:00:00',
						)
					);
					$id = (int) $wpdb->insert_id;
				}
				if ( ! $id ) {
					return new WP_Error( 'pd_seo_redir', 'No se ha podido crear la regla.' );
				}
				// Para deshacer: la regla no existía (foto null = borrarla).
				$tx->objetos[] = array( 'tipo' => 'redireccion', 'id' => $id );
				$tx->fotos[]   = null;
				pd_seo_redir_limpiar_cache( $id, $o );
				return array( 'regla' => $id );
			},
			'verificar' => function () use ( $o, $destino, $codigo ) {
				$c = pd_seo_comprobar( home_url( '/' . $o ), false );
				if ( (int) $c['codigo'] !== $codigo ) {
					return 'la redirección no responde con ' . $codigo . ' (responde ' . $c['codigo'] . ')';
				}
				if ( $codigo < 400 && ! pd_seo_misma_url( $c['destino'], $destino ) ) {
					return 'la redirección lleva a ' . $c['destino'] . ' en vez de a ' . $destino;
				}
				return '';
			},
		)
	);
}

/** Activa o desactiva una regla. $origen_contiene es una comprobación de seguridad opcional. */
function pd_seo_op_redir_estado( $id, $estado, $origen_contiene = '', $simular = false ) {
	global $wpdb;
	$f = pd_seo_redir_fila( $id );
	if ( ! $f ) {
		return new WP_Error( 'pd_seo_redir_no', 'No existe la regla ' . (int) $id . '.' );
	}
	if ( ! in_array( $estado, array( 'active', 'inactive' ), true ) ) {
		return new WP_Error( 'pd_seo_redir_estado', 'Estado no permitido (active o inactive). Nunca se borran reglas.' );
	}
	if ( '' !== $origen_contiene && false === strpos( (string) $f['sources'], $origen_contiene ) ) {
		return new WP_Error( 'pd_seo_redir_otra', 'La regla ' . (int) $id . ' no es la esperada (su origen no contiene «' . $origen_contiene . '»).' );
	}
	if ( $f['status'] === $estado ) {
		return array( 'sin_cambios' => true, 'regla' => (int) $id, 'estado' => $estado );
	}
	if ( $simular ) {
		return array( 'simulado' => true, 'regla' => (int) $id, 'origen' => pd_seo_deserializar( $f['sources'] ), 'destino' => $f['url_to'], 'antes' => $f['status'], 'despues' => $estado );
	}
	return pd_seo_transaccion(
		array(
			'accion'  => 'redireccion-estado',
			'detalle' => 'Regla ' . (int) $id . ': ' . $f['status'] . ' → ' . $estado,
			'objetos' => array( array( 'tipo' => 'redireccion', 'id' => (int) $id ) ),
			'urls'    => array( $f['url_to'] ),
			'aplicar' => function () use ( $id, $estado ) {
				global $wpdb;
				$wpdb->update( pd_seo_redir_tabla(), array( 'status' => $estado, 'updated' => current_time( 'mysql' ) ), array( 'id' => (int) $id ) );
				pd_seo_redir_limpiar_cache( $id );
				return array( 'regla' => (int) $id, 'estado' => $estado );
			},
		)
	);
}

/* -------------------------------------------------------------------------
 * robots.txt
 * ---------------------------------------------------------------------- */

/** ¿Bloquea toda la web a Google o a todos? */
/** Escribe robots.txt de forma atómica (archivo temporal y renombrado). */
function pd_seo_escribir_robots( $f, $contenido ) {
	if ( ! is_writable( dirname( $f ) ) ) {
		// Sin permiso en la carpeta no se puede usar un temporal: se escribe directamente.
		return false !== file_put_contents( $f, $contenido ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	$tmp = $f . '.pd-seo-tmp';
	if ( false === file_put_contents( $tmp, $contenido ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		return false;
	}
	if ( ! rename( $tmp, $f ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return false;
	}
	return true;
}

/** Deserializa sin crear objetos (los orígenes de Rank Math son arrays). */
function pd_seo_deserializar( $s ) {
	if ( is_array( $s ) ) {
		return $s;
	}
	if ( ! is_string( $s ) || ! is_serialized( $s ) ) {
		return $s;
	}
	$r = @unserialize( trim( $s ), array( 'allowed_classes' => false ) ); // phpcs:ignore
	return false === $r ? array() : $r;
}

function pd_seo_robots_bloquea_todo( $txt ) {
	$grupo   = array();
	$nuevo   = true;
	$lineas  = preg_split( '/\r\n|\r|\n/', $txt );
	foreach ( $lineas as $l ) {
		$l = trim( preg_replace( '/#.*/', '', $l ) );
		if ( '' === $l ) {
			continue;
		}
		if ( preg_match( '/^user-agent:\s*(.+)$/i', $l, $m ) ) {
			if ( ! $nuevo ) {
				$grupo = array();
			}
			$grupo[] = strtolower( trim( $m[1] ) );
			$nuevo   = true;
			continue;
		}
		$nuevo = false;
		$bots = array_filter(
			$grupo,
			function ( $g ) {
				return '*' === $g || 0 === strpos( $g, 'googlebot' ) || 0 === strpos( $g, 'bingbot' ) || 0 === strpos( $g, 'adsbot-google' );
			}
		);
		if ( preg_match( '#^disallow:\s*/\**\$?\s*$#i', $l ) && $bots ) {
			return true;
		}
	}
	return false;
}

function pd_seo_op_robots( $contenido, $simular = true, $forzar = false ) {
	$contenido = str_replace( array( "\r\n", "\r" ), "\n", (string) $contenido );
	if ( '' === trim( $contenido ) ) {
		return new WP_Error( 'pd_seo_robots_vacio', 'El contenido está vacío.' );
	}
	if ( pd_seo_robots_bloquea_todo( $contenido ) && ! $forzar ) {
		return new WP_Error( 'pd_seo_robots_bloqueo', 'Ese robots.txt bloquea toda la web a Google, Bing o a todos. No lo aplico.' );
	}
	$f      = ABSPATH . 'robots.txt';
	$actual = file_exists( $f ) ? str_replace( array( "\r\n", "\r" ), "\n", (string) file_get_contents( $f ) ) : '';
	if ( trim( $actual ) === trim( $contenido ) ) {
		return array( 'sin_cambios' => true );
	}
	if ( $simular ) {
		$a = array_map( 'trim', explode( "\n", $actual ) );
		$b = array_map( 'trim', explode( "\n", $contenido ) );
		return array(
			'simulado'        => true,
			'archivo_fisico'  => file_exists( $f ),
			'lineas_antes'    => count( $a ),
			'lineas_despues'  => count( $b ),
			'quitadas'        => array_values( array_diff( $a, $b ) ),
			'nuevas'          => array_values( array_diff( $b, $a ) ),
		);
	}
	if ( is_multisite() && ! is_super_admin() ) {
		return new WP_Error( 'pd_seo_robots_red', 'En una red de sitios el robots.txt es común a todos: solo lo cambia el superadministrador.' );
	}
	if ( ( file_exists( $f ) && ! is_writable( $f ) ) || ( ! file_exists( $f ) && ! is_writable( ABSPATH ) ) ) {
		return new WP_Error( 'pd_seo_robots_permisos', 'No hay permiso para escribir robots.txt.' );
	}
	$url = home_url( '/robots.txt' );
	return pd_seo_transaccion(
		array(
			'accion'    => 'robots',
			'detalle'   => 'robots.txt reemplazado',
			'objetos'   => array( array( 'tipo' => 'robots', 'id' => 0 ) ),
			'urls'      => array( $url ),
			'aplicar'   => function () use ( $f, $contenido ) {
				return pd_seo_escribir_robots( $f, rtrim( $contenido ) . "\n" ) ? true : new WP_Error( 'pd_seo_robots', 'No se ha podido escribir el archivo.' );
			},
			'verificar' => function () use ( $url, $contenido ) {
				$c = pd_seo_comprobar( $url, false );
				if ( 200 !== (int) $c['codigo'] ) {
					return 'robots.txt no carga (' . $c['codigo'] . ')';
				}
				$servido = trim( str_replace( array( "\r\n", "\r" ), "\n", $c['cuerpo'] ) );
				return $servido === trim( $contenido ) ? '' : 'el robots.txt que se sirve no coincide con el escrito (puede haber otro que lo sobrescribe)';
			},
		)
	);
}
