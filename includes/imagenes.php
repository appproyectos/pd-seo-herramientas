<?php
/**
 * Importar a la biblioteca las imágenes de un artículo que están alojadas fuera de la web
 * (por ejemplo en el servidor de pruebas de una herramienta de redacción).
 *
 * Qué hace con cada imagen externa del contenido:
 *  1. La descarga con las funciones seguras de WordPress (sin direcciones privadas, máximo 10 MB).
 *  2. Comprueba que de verdad es una imagen (tipo y cabecera del archivo).
 *  3. La guarda en la biblioteca con un nombre legible, texto alternativo y los tamaños de WordPress
 *     (Imagify la optimiza si tiene activada la optimización al subir).
 *  4. Cambia la etiqueta <img> del artículo: dirección nueva, clase wp-image-ID (para que WordPress
 *     añada srcset), ancho y alto, y alt si estaba vacío.
 *
 * Todo dentro de pd_seo_transaccion: si algo falla, el artículo vuelve a como estaba y las imágenes
 * recién subidas se borran (objeto «adjunto-nuevo»).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Tamaño máximo de descarga por imagen. */
define( 'PD_SEO_IMG_MAX_BYTES', 10 * MB_IN_BYTES );

/** Extensiones de imagen que se importan. */
function pd_seo_img_extensiones() {
	return array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' );
}

/** ¿La URL apunta fuera de esta web y es http(s)? */
function pd_seo_img_es_externa( $url ) {
	$p = wp_parse_url( $url );
	if ( ! $p || empty( $p['host'] ) || empty( $p['scheme'] ) || ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) {
		return false;
	}
	return ! pd_seo_url_propia( $url );
}

/**
 * Etiquetas <img> del contenido con dirección externa.
 * Devuelve lista de array( 'tag' => etiqueta completa, 'src' => url, 'alt' => alt actual ).
 */
function pd_seo_img_externas( $html ) {
	$out = array();
	if ( ! preg_match_all( '/<img\b[^>]*>/i', (string) $html, $m ) ) {
		return $out;
	}
	foreach ( $m[0] as $tag ) {
		if ( ! preg_match( '/(?<![\w-])src\s*=\s*(["\'])(.*?)\1/i', $tag, $s ) ) {
			continue;
		}
		// Con carga diferida guardada en el contenido, la dirección real va en data-src.
		if ( preg_match( '/(?<![\w-])data-src\s*=\s*(["\'])(.*?)\1/i', $tag, $d ) && pd_seo_img_es_externa( html_entity_decode( trim( $d[2] ), ENT_QUOTES, 'UTF-8' ) ) ) {
			$s = $d;
		}
		$src = html_entity_decode( trim( $s[2] ), ENT_QUOTES, 'UTF-8' );
		if ( ! pd_seo_img_es_externa( $src ) ) {
			continue;
		}
		$alt = '';
		if ( preg_match( '/(?<![\w-])alt\s*=\s*(["\'])(.*?)\1/i', $tag, $a ) ) {
			$alt = html_entity_decode( $a[2], ENT_QUOTES, 'UTF-8' );
		}
		$out[] = array( 'tag' => $tag, 'src' => $src, 'alt' => $alt );
	}
	return $out;
}

/** Nombre de archivo legible: slug del artículo acortado + número. */
function pd_seo_img_nombre( $p, $n, $ext ) {
	$base = sanitize_title( $p->post_name ? $p->post_name : $p->post_title );
	$base = implode( '-', array_slice( array_filter( explode( '-', $base ) ), 0, 6 ) );
	if ( '' === $base ) {
		$base = 'imagen';
	}
	return $base . '-' . (int) $n . '.' . $ext;
}

/**
 * Descarga una imagen externa y la mete en la biblioteca. Devuelve el ID del adjunto o WP_Error.
 * No toca el artículo: eso lo hace quien la llama.
 */
function pd_seo_img_descargar( $url, $nombre, $post_id, $alt ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	// wp_safe_remote_get rechaza direcciones privadas y redirecciones raras; se descarga a archivo con tope de tamaño.
	$tmp = wp_tempnam( $url );
	$r   = wp_safe_remote_get( $url, array( 'timeout' => 15, 'stream' => true, 'filename' => $tmp, 'limit_response_size' => PD_SEO_IMG_MAX_BYTES + 1 ) );
	if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return new WP_Error( 'pd_seo_descarga', 'No se pudo descargar: ' . ( is_wp_error( $r ) ? $r->get_error_message() : 'código ' . wp_remote_retrieve_response_code( $r ) ) );
	}
	$bytes = (int) @filesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	if ( $bytes <= 0 || $bytes > PD_SEO_IMG_MAX_BYTES ) {
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return new WP_Error( 'pd_seo_tamano', 'Archivo vacío o de más de 10 MB (' . size_format( $bytes ) . ').' );
	}
	// Tipo real por la cabecera del archivo, no por la extensión de la URL.
	$info = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	$mime = $info && ! empty( $info['mime'] ) ? $info['mime'] : '';
	$ext  = $mime ? array_search( $mime, wp_get_mime_types(), true ) : false;
	$ext  = $ext ? explode( '|', $ext )[0] : '';
	if ( ! $ext || ! in_array( $ext, pd_seo_img_extensiones(), true ) ) {
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return new WP_Error( 'pd_seo_tipo', 'No es una imagen admitida (' . ( $mime ? $mime : 'tipo desconocido' ) . ').' );
	}
	$nombre = preg_replace( '/\.[a-z0-9]+$/i', '', $nombre ) . '.' . $ext;
	$archivo = array(
		'name'     => sanitize_file_name( $nombre ),
		'type'     => $mime,
		'tmp_name' => $tmp,
		'error'    => 0,
		'size'     => $bytes,
	);
	$att = media_handle_sideload( $archivo, $post_id, null, array( 'post_title' => wp_slash( sanitize_text_field( $alt ) ) ) );
	if ( is_wp_error( $att ) ) {
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return new WP_Error( 'pd_seo_biblioteca', 'No se pudo guardar en la biblioteca: ' . $att->get_error_message() );
	}
	if ( '' !== trim( $alt ) ) {
		update_post_meta( $att, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $alt ) ) );
	}
	return (int) $att;
}

/** Construye la etiqueta <img> nueva a partir de la antigua. */
function pd_seo_img_etiqueta( $tag, $att, $alt ) {
	$src  = wp_get_attachment_url( $att );
	$meta = wp_get_attachment_metadata( $att );
	$w    = is_array( $meta ) && ! empty( $meta['width'] ) ? (int) $meta['width'] : 0;
	$h    = is_array( $meta ) && ! empty( $meta['height'] ) ? (int) $meta['height'] : 0;

	$nuevo = preg_replace( '/(?<![\w-])src\s*=\s*(["\']).*?\1/i', 'src="' . esc_url( $src ) . '"', $tag, 1 );
	// Sin srcset ni sizes antiguos: WordPress los genera para la imagen nueva.
	$nuevo = preg_replace( '/\s+(srcset|sizes|data-src|data-srcset|loading|decoding)\s*=\s*(["\']).*?\2/i', '', $nuevo );
	// Clase wp-image-ID: así WordPress añade srcset y sizes al mostrar el artículo.
	if ( preg_match( '/\bclass\s*=\s*(["\'])(.*?)\1/i', $nuevo, $c ) ) {
		$clases = preg_replace( '/\bwp-image-\d+\b/', '', $c[2] );
		$nuevo  = str_replace( $c[0], 'class="' . esc_attr( trim( $clases . ' wp-image-' . $att ) ) . '"', $nuevo );
	} else {
		$nuevo = preg_replace( '/^<img\b/i', '<img class="wp-image-' . $att . '"', $nuevo, 1 );
	}
	// Ancho y alto para que la página no salte al cargar.
	if ( $w && $h ) {
		$nuevo = preg_replace( '/\s+(width|height)\s*=\s*(["\']).*?\2/i', '', $nuevo );
		$nuevo = preg_replace( '/^<img\b/i', '<img width="' . $w . '" height="' . $h . '"', $nuevo, 1 );
	}
	// Alt solo si estaba vacío o no existía.
	if ( preg_match( '/(?<![\w-])alt\s*=\s*(["\'])(.*?)\1/i', $nuevo, $a ) ) {
		if ( '' === trim( $a[2] ) && '' !== $alt ) {
			$nuevo = str_replace( $a[0], 'alt="' . esc_attr( $alt ) . '"', $nuevo );
		}
	} elseif ( '' !== $alt ) {
		$nuevo = preg_replace( '/^<img\b/i', '<img alt="' . esc_attr( $alt ) . '"', $nuevo, 1 );
	}
	return $nuevo;
}

/**
 * Si la etiqueta está dentro de un bloque de imagen del editor, se pone el id en el JSON del bloque
 * (si no, el editor avisa de «contenido inesperado») y el enlace <a> que la envuelve, si apuntaba
 * a la imagen externa, pasa a la nueva.
 */
function pd_seo_img_bloque( $contenido, $nuevo_tag, $att, $url_antigua ) {
	$pos = strpos( $contenido, $nuevo_tag );
	if ( false === $pos ) {
		return $contenido;
	}
	$ini = strrpos( substr( $contenido, 0, $pos ), '<!-- wp:image' );
	if ( false !== $ini && preg_match( '/<!-- wp:image(?: (\{.*?\}))? -->/s', $contenido, $b, PREG_OFFSET_CAPTURE, $ini ) && $b[0][1] === $ini ) {
		$j = ! empty( $b[1][0] ) ? json_decode( $b[1][0], true ) : array();
		if ( ! is_array( $j ) ) {
			$j = array();
		}
		if ( empty( $j['id'] ) ) {
			$j['id']  = (int) $att;
			$contenido = substr_replace( $contenido, '<!-- wp:image ' . wp_json_encode( $j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . ' -->', $ini, strlen( $b[0][0] ) );
		}
	}
	// Enlace que envuelve la imagen y apunta a la imagen antigua.
	$href = esc_attr( $url_antigua );
	foreach ( array_unique( array( $url_antigua, $href ) ) as $v ) {
		$contenido = str_replace( 'href="' . $v . '"', 'href="' . esc_url( wp_get_attachment_url( $att ) ) . '"', $contenido );
	}
	return $contenido;
}

/**
 * Operación: importar las imágenes externas de un artículo.
 *
 * @param int   $id      Artículo.
 * @param array $alts    url => texto alternativo (opcional). Si falta, se usa el alt que tenga la etiqueta o el título del artículo.
 * @param bool  $simular Solo listar.
 * @param int   $max     Imágenes por llamada (las descargas tardan; el resto se hace en otra llamada).
 */
function pd_seo_op_importar_imagenes( $id, $alts = array(), $simular = true, $max = 2 ) {
	$p = pd_seo_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	if ( pd_seo_es_elementor( $p->ID ) ) {
		return new WP_Error( 'pd_seo_elementor', 'La página «' . $p->post_title . '» está hecha con Elementor: sus imágenes van en los widgets, no en el contenido clásico. No se importa.' );
	}
	$max      = max( 1, min( 10, (int) $max ) );
	$externas = pd_seo_img_externas( $p->post_content );
	$vistas   = array();
	$lista    = array();
	foreach ( $externas as $e ) {
		if ( isset( $vistas[ $e['src'] ] ) ) {
			continue; // La misma imagen repetida en el artículo se sube una vez.
		}
		$vistas[ $e['src'] ] = true;
		$alt = isset( $alts[ $e['src'] ] ) ? sanitize_text_field( $alts[ $e['src'] ] ) : ( '' !== trim( $e['alt'] ) ? $e['alt'] : $p->post_title );
		$lista[] = array( 'url' => $e['src'], 'alt' => $alt );
	}
	$res = array(
		'id'        => $p->ID,
		'titulo'    => $p->post_title,
		'externas'  => count( $lista ),
		'imagenes'  => $lista,
	);
	if ( $simular || ! $lista ) {
		$res['aplicado'] = false;
		$res['simulado'] = (bool) $simular;
		if ( count( $lista ) > $max ) {
			$res['nota'] = 'Se importan ' . $max . ' por llamada; repite la llamada para el resto.';
		}
		return $res;
	}
	$pendientes = array_slice( $lista, 0, $max );
	$url        = pd_seo_url_publica( $p->ID );
	$r          = pd_seo_transaccion(
		array(
			'accion'  => 'importar-imagenes',
			'detalle' => $p->post_title . ': ' . count( $pendientes ) . ' imagen/es externas a la biblioteca',
			'objetos' => array( array( 'tipo' => 'post', 'id' => $p->ID ) ),
			'urls'    => array( $url ),
			'aplicar' => function ( $tx ) use ( $p, $pendientes, $externas ) {
				$contenido = $p->post_content;
				$hechas    = array();
				$fallidas  = array();
				// Números libres para los nombres de archivo (si ya hay imagen-1, se sigue por imagen-2…).
				$n = count( get_posts( array( 'post_type' => 'attachment', 'post_parent' => $p->ID, 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
				foreach ( $pendientes as $img ) {
					// Presupuesto de tiempo: el hosting corta la petición; lo que no quepa va en la siguiente llamada.
					if ( $hechas && microtime( true ) - $GLOBALS['pd_seo_inicio'] > 9 ) {
						break;
					}
					$n++;
					$att = pd_seo_img_descargar( $img['url'], pd_seo_img_nombre( $p, $n, 'jpg' ), $p->ID, $img['alt'] );
					if ( is_wp_error( $att ) ) {
						$n--;
						$fallidas[] = array( 'url' => $img['url'], 'error' => $att->get_error_message() );
						continue;
					}
					// Se apunta como objeto nuevo (y se guarda ya en la copia): si hay que deshacer, se quita de la biblioteca.
					$tx->objetos[] = array( 'tipo' => 'adjunto-nuevo', 'id' => $att );
					$tx->fotos[]   = null;
					pd_seo_copia_objetos( $tx );
					foreach ( $externas as $e ) {
						if ( $e['src'] !== $img['url'] ) {
							continue;
						}
						$nuevo_tag = pd_seo_img_etiqueta( $e['tag'], $att, $img['alt'] );
						$contenido = str_replace( $e['tag'], $nuevo_tag, $contenido );
						$contenido = pd_seo_img_bloque( $contenido, $nuevo_tag, $att, $e['src'] );
					}
					$hechas[] = array( 'url' => $img['url'], 'adjunto' => $att, 'nueva' => wp_get_attachment_url( $att ), 'alt' => $img['alt'] );
				}
				if ( ! $hechas ) {
					return new WP_Error( 'pd_seo_descarga', 'No se pudo importar ninguna imagen: ' . wp_json_encode( $fallidas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
				}
				if ( $contenido === $p->post_content ) {
					return new WP_Error( 'pd_seo_sin_cambio', 'No se pudo sustituir ninguna etiqueta en el contenido.' );
				}
				kses_remove_filters();
				$ok = wp_update_post( wp_slash( array( 'ID' => $p->ID, 'post_content' => $contenido ) ), true );
				kses_init();
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
				return array( 'hechas' => $hechas, 'fallidas' => $fallidas );
			},
			'verificar' => function ( $tx, $hechas ) use ( $url ) {
				// En la página publicada tienen que verse las direcciones nuevas y no las antiguas.
				$cuerpo = isset( $tx->cuerpos[ $url ] ) ? $tx->cuerpos[ $url ] : '';
				if ( '' === $cuerpo ) {
					return '';
				}
				foreach ( (array) ( isset( $hechas['hechas'] ) ? $hechas['hechas'] : array() ) as $h ) {
					if ( false === strpos( $cuerpo, basename( $h['nueva'] ) ) ) {
						return 'la imagen nueva ' . basename( $h['nueva'] ) . ' no aparece en la página publicada';
					}
				}
				return '';
			},
		)
	);
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$res['aplicado']     = true;
	$res['cambio']       = $r['cambio'];
	$res['importadas']   = $r['resultado']['hechas'];
	$res['fallidas']     = $r['resultado']['fallidas'];
	$res['quedan']       = count( $lista ) - count( $r['resultado']['hechas'] ) - count( $r['resultado']['fallidas'] );
	$res['comprobacion'] = $r['comprobacion'];
	return $res;
}
