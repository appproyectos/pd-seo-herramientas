<?php
/**
 * Utilidades: posts, Elementor, cachés e imágenes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Meta donde se guarda el schema propio de cada página (lo usan schema.php y las copias de seguridad).
if ( ! defined( 'PD_SEO_SCHEMA_META' ) ) {
	define( 'PD_SEO_SCHEMA_META', '_pd_seo_schema' );
}

/** Solo administradores. */
function pd_seo_permiso() {
	return current_user_can( 'manage_options' );
}

/** Devuelve el post (página, entrada, plantilla…) o un WP_Error claro. */
function pd_seo_post( $id ) {
	$post = get_post( (int) $id );
	if ( ! $post || ! in_array( $post->post_type, pd_seo_tipos_permitidos(), true ) ) {
		return new WP_Error( 'pd_seo_no_existe', 'No existe ninguna página o entrada con ese ID (solo se trabaja con contenido público y plantillas de Elementor).' );
	}
	if ( '' !== (string) $post->post_password ) {
		return new WP_Error( 'pd_seo_protegido', 'Ese contenido está protegido con contraseña y no se toca desde aquí.' );
	}
	return $post;
}

/** Tipos de contenido con los que se puede trabajar: los públicos (sin adjuntos) y las plantillas de Elementor. */
function pd_seo_tipos_permitidos() {
	$tipos   = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
	$tipos[] = 'elementor_library';
	return array_values( array_unique( (array) apply_filters( 'pd_seo_tipos_permitidos', $tipos ) ) );
}

/** Oculta datos sensibles (correos de destino, claves, webhooks) de unos ajustes de Elementor. */
function pd_seo_ocultar_sensibles( $a ) {
	if ( ! is_array( $a ) ) {
		return $a;
	}
	foreach ( $a as $k => $v ) {
		if ( is_string( $k ) && preg_match( '/email|api_?key|webhook|secret|token|password|clave/i', $k ) && 'elements' !== $k ) {
			$a[ $k ] = '[oculto]';
		} elseif ( is_array( $v ) ) {
			$a[ $k ] = pd_seo_ocultar_sensibles( $v );
		}
	}
	return $a;
}

/** Dirección pública de un post si está publicado y es de un tipo público; si no, cadena vacía. */
function pd_seo_url_publica( $id ) {
	$p = get_post( $id );
	if ( ! $p || 'publish' !== $p->post_status ) {
		return '';
	}
	$tipo = get_post_type_object( $p->post_type );
	if ( ! $tipo || ! $tipo->public || 'elementor_library' === $p->post_type ) {
		return '';
	}
	$url = get_permalink( $p );
	return $url ? $url : '';
}

/** ¿Está hecho con Elementor? */
function pd_seo_es_elementor( $id ) {
	return '' !== (string) get_post_meta( $id, '_elementor_data', true );
}

/** Datos de Elementor decodificados (array) o null. */
function pd_seo_elementor_datos( $id ) {
	$raw = get_post_meta( $id, '_elementor_data', true );
	if ( is_array( $raw ) ) {
		return $raw;
	}
	if ( ! is_string( $raw ) || '' === $raw ) {
		return null;
	}
	$datos = json_decode( $raw, true );
	return is_array( $datos ) ? $datos : null;
}

/** Guarda los datos de Elementor igual que Elementor (wp_json_encode + wp_slash). */
function pd_seo_elementor_guardar( $id, $datos ) {
	global $wpdb;
	update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $datos ) ) );
	// Fecha de modificación al día (lastmod del sitemap) sin disparar save_post ni la precarga de cachés.
	$wpdb->update( $wpdb->posts, array( 'post_modified' => current_time( 'mysql' ), 'post_modified_gmt' => current_time( 'mysql', true ) ), array( 'ID' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	clean_post_cache( (int) $id );
	if ( class_exists( '\RankMath\Sitemap\Cache' ) && method_exists( '\RankMath\Sitemap\Cache', 'invalidate_storage' ) ) {
		\RankMath\Sitemap\Cache::invalidate_storage();
	}
}

/** Cuerpo de la página ya pedido en la comprobación posterior; si no está, se pide. */
function pd_seo_cuerpo_comprobado( $tx, $url ) {
	if ( is_object( $tx ) && isset( $tx->cuerpos[ $url ] ) && '' !== $tx->cuerpos[ $url ] ) {
		return $tx->cuerpos[ $url ];
	}
	$c = pd_seo_comprobar( $url );
	return isset( $c['cuerpo'] ) ? $c['cuerpo'] : '';
}

/**
 * Limpia cachés de un post: Elementor (CSS y elementos), WordPress, WP Rocket y LiteSpeed.
 * Si es una plantilla de Elementor (cabecera, pie…), limpia la caché de todo el sitio.
 */
function pd_seo_limpiar_cache( $id ) {
	$id = (int) $id;
	if ( $id ) {
		delete_post_meta( $id, '_elementor_css' );
		delete_post_meta( $id, '_elementor_element_cache' );
		delete_post_meta( $id, '_elementor_page_assets' );
		clean_post_cache( $id );
	}
	$global = $id && 'elementor_library' === get_post_type( $id );
	if ( $global && class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
		\Elementor\Plugin::$instance->files_manager->clear_cache();
	}
	if ( $global || ! $id ) {
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		do_action( 'litespeed_purge_all' );
	} else {
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $id );
		}
		do_action( 'litespeed_purge_post', $id );
	}
}

/** Claves de ajustes de Elementor que nunca son texto visible: no se tocan al sustituir. */
function pd_seo_claves_no_texto() {
	return array( 'id', '_id', 'url', 'link', 'source', 'library', 'image', 'background_image', 'custom_css', '_css_classes', '_element_id', 'html_tag', 'header_size', 'size', 'unit', 'icon', 'selected_icon', 'value', 'is_external', 'nofollow', 'custom_attributes', 'video_type', 'youtube_url', 'vimeo_url', 'hosted_url', 'external_url', 'form_id', 'email_to', 'elType', 'widgetType', 'image_size', 'thumbnail_size' );
}

/** ¿Parece una dirección o ruta y no un texto? */
function pd_seo_parece_url( $s ) {
	return (bool) preg_match( '#^(https?:)?//|^/wp-content/|^\#|^mailto:|^tel:#i', trim( $s ) );
}

/** Sustituye un texto exacto en los ajustes de texto de Elementor. Cuenta las sustituciones. */
function pd_seo_elementor_sustituir( $nodo, $buscar, $reemplazar, &$cuenta ) {
	if ( is_array( $nodo ) ) {
		// Widgets que pintan código sin escapar: nunca se tocan.
		if ( isset( $nodo['widgetType'] ) && in_array( $nodo['widgetType'], array( 'html', 'shortcode', 'code-highlight' ), true ) ) {
			return $nodo;
		}
		foreach ( $nodo as $k => $v ) {
			if ( is_string( $k ) && in_array( $k, pd_seo_claves_no_texto(), true ) && ! is_array( $v ) ) {
				continue;
			}
			$nodo[ $k ] = pd_seo_elementor_sustituir( $v, $buscar, $reemplazar, $cuenta );
		}
		return $nodo;
	}
	if ( is_string( $nodo ) && '' !== $buscar && ! pd_seo_parece_url( $nodo ) && false !== strpos( $nodo, $buscar ) ) {
		$cuenta  += substr_count( $nodo, $buscar );
		$resultado = str_replace( $buscar, $reemplazar, $nodo );
		// El resultado completo se filtra si el usuario no puede publicar HTML sin filtrar (p. ej. multisitio).
		return current_user_can( 'unfiltered_html' ) ? $resultado : wp_kses_post( $resultado );
	}
	return $nodo;
}

/** Textos visibles de Elementor: widget, campo y texto (sin etiquetas). */
function pd_seo_elementor_textos( $nodo, &$out, $widget = '' ) {
	if ( ! is_array( $nodo ) ) {
		return;
	}
	if ( isset( $nodo['widgetType'] ) ) {
		$widget = $nodo['widgetType'];
	}
	foreach ( $nodo as $k => $v ) {
		if ( is_string( $k ) && preg_match( '/email|api_?key|webhook|secret|token|password|clave/i', $k ) ) {
			continue;
		}
		if ( is_array( $v ) ) {
			pd_seo_elementor_textos( $v, $out, $widget );
			continue;
		}
		if ( ! is_string( $v ) || ! is_string( $k ) || in_array( $k, pd_seo_claves_no_texto(), true ) || preg_match( '/email|api_?key|webhook|secret|token|password|clave/i', $k ) ) {
			continue;
		}
		$t = trim( wp_strip_all_tags( $v ) );
		if ( mb_strlen( $t ) < 3 || pd_seo_parece_url( $t ) || preg_match( '/^[\d\.\-#%a-z_]+$/', $t ) ) {
			continue;
		}
		$out[] = array( 'widget' => $widget, 'campo' => $k, 'texto' => mb_substr( $t, 0, 400 ) );
	}
}

/** Imágenes usadas por un post: Elementor, contenido clásico e imagen destacada. */
function pd_seo_imagenes( $id ) {
	$ids   = array();
	$donde = array();

	$recoger = function ( $nodo, $widget ) use ( &$recoger, &$ids, &$donde ) {
		if ( ! is_array( $nodo ) ) {
			return;
		}
		if ( isset( $nodo['widgetType'] ) ) {
			$widget = $nodo['widgetType'];
		}
		if ( isset( $nodo['id'], $nodo['url'] ) && is_numeric( $nodo['id'] ) && (int) $nodo['id'] > 0 && is_string( $nodo['url'] ) && false !== strpos( $nodo['url'], '/uploads/' ) ) {
			$ids[]                        = (int) $nodo['id'];
			$donde[ (int) $nodo['id'] ][] = $widget ? $widget : 'elementor';
		}
		foreach ( $nodo as $v ) {
			$recoger( $v, $widget );
		}
	};
	$datos = pd_seo_elementor_datos( $id );
	if ( $datos ) {
		$recoger( $datos, '' );
	}

	$post = get_post( $id );
	if ( $post && preg_match_all( '/wp-image-(\d+)/', $post->post_content, $m ) ) {
		foreach ( $m[1] as $i ) {
			$ids[]               = (int) $i;
			$donde[ (int) $i ][] = 'contenido';
		}
	}
	$dest = (int) get_post_thumbnail_id( $id );
	if ( $dest ) {
		$ids[]            = $dest;
		$donde[ $dest ][] = 'imagen destacada';
	}

	$out = array();
	foreach ( array_unique( $ids ) as $i ) {
		$archivo = get_attached_file( $i );
		$out[]   = array(
			'id'             => $i,
			'url'            => wp_get_attachment_url( $i ),
			'archivo_existe' => $archivo ? file_exists( $archivo ) : false,
			'texto_alt'      => (string) get_post_meta( $i, '_wp_attachment_image_alt', true ),
			'titulo'         => get_the_title( $i ),
			'donde'          => array_values( array_unique( $donde[ $i ] ) ),
		);
	}
	return $out;
}

/** Campos de Rank Math que maneja el plugin. */
function pd_seo_campos_rank_math() {
	return array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword', 'rank_math_robots', 'rank_math_canonical_url' );
}

/** Valores actuales de Rank Math de un post. */
function pd_seo_rank_math( $id ) {
	$out = array();
	foreach ( pd_seo_campos_rank_math() as $k ) {
		$out[ $k ] = get_post_meta( $id, $k, true );
	}
	return $out;
}
