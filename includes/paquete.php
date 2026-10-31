<?php
/**
 * Paquetes de correcciones propuestas (data/*.json).
 * Solo se cargan los del dominio de la web. Nada se aplica solo: hay que pedirlo
 * bloque a bloque y, por defecto, en simulación.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pd_seo_dominio() {
	return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
}

/** Carpeta de paquetes de esta web (uploads/pd-seo/paquetes), protegida contra acceso directo. */
function pd_seo_paquetes_dir( $crear = false ) {
	$up  = wp_upload_dir();
	$dir = trailingslashit( $up['basedir'] ) . 'pd-seo/paquetes/';
	if ( $crear && ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
		file_put_contents( dirname( $dir ) . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( dirname( $dir ) . '/index.php', "<?php // Silencio.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( $dir . 'index.php', "<?php // Silencio.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	return $dir;
}

/** Paquetes del dominio actual: nombre de archivo => datos. Primero los de uploads, después los de data/ del plugin. */
function pd_seo_paquetes() {
	$out = array();
	$ficheros = array_merge( (array) glob( pd_seo_paquetes_dir() . '*.json' ), (array) glob( PD_SEO_DIR . 'data/*.json' ) );
	foreach ( $ficheros as $f ) {
		$d = json_decode( (string) file_get_contents( $f ), true );
		if ( is_array( $d ) && isset( $d['dominio'] ) && ( pd_seo_dominio() === $d['dominio'] || apply_filters( 'pd_seo_paquete_cualquier_dominio', false ) ) ) {
			$clave = basename( $f, '.json' );
			if ( ! isset( $out[ $clave ] ) ) {
				$out[ $clave ] = $d;
			}
		}
	}
	return $out;
}

/** Guarda (o borra) un paquete de correcciones de esta web en uploads/pd-seo/paquetes/<nombre>.json. */
function pd_seo_paquete_guardar( $nombre, $datos ) {
	$nombre = sanitize_file_name( strtolower( (string) $nombre ) );
	$nombre = preg_replace( '/\.json$/', '', $nombre );
	if ( '' === $nombre ) {
		return new WP_Error( 'pd_seo_paquete_nombre', 'Hace falta un nombre de paquete (por ejemplo 2026-11-correcciones).' );
	}
	$ruta = pd_seo_paquetes_dir( true ) . $nombre . '.json';
	if ( null === $datos ) {
		if ( file_exists( $ruta ) ) {
			wp_delete_file( $ruta );
		}
		return array( 'borrado' => true, 'paquete' => $nombre );
	}
	if ( ! is_array( $datos ) || empty( $datos['bloques'] ) || ! is_array( $datos['bloques'] ) ) {
		return new WP_Error( 'pd_seo_paquete_formato', 'El paquete tiene que ser un objeto con «nombre», «dominio» y «bloques».' );
	}
	if ( empty( $datos['dominio'] ) || pd_seo_dominio() !== $datos['dominio'] ) {
		return new WP_Error( 'pd_seo_paquete_dominio', 'El campo «dominio» del paquete tiene que ser ' . pd_seo_dominio() . '.' );
	}
	$json = wp_json_encode( $datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	if ( false === file_put_contents( $ruta, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		return new WP_Error( 'pd_seo_paquete_escritura', 'No se pudo escribir el paquete en uploads/pd-seo/paquetes/.' );
	}
	$n = 0;
	foreach ( $datos['bloques'] as $b ) {
		$n += isset( $b['items'] ) && is_array( $b['items'] ) ? count( $b['items'] ) : 0;
	}
	return array( 'guardado' => true, 'paquete' => $nombre, 'bloques' => count( $datos['bloques'] ), 'elementos' => $n );
}

/** Busca un post por slug en cualquier tipo. */
function pd_seo_post_por_slug( $slug ) {
	$q = get_posts( array( 'name' => sanitize_title( $slug ), 'post_type' => 'any', 'post_status' => array( 'publish', 'draft', 'private', 'pending' ), 'numberposts' => 1 ) );
	return $q ? $q[0] : null;
}

/** Estado de un elemento del paquete: pendiente, hecho o no-existe (+ detalle). */
function pd_seo_paquete_estado( $bloque, $it ) {
	switch ( $bloque ) {
		case 'redirecciones':
			foreach ( pd_seo_redir_buscar_origen( $it['origen'] ) as $f ) {
				if ( 'active' === $f['status'] ) {
					return array( 'hecho', 'regla ' . $f['id'] . ' → ' . $f['url_to'] );
				}
			}
			return array( 'pendiente', '' );
		case 'desactivar_redirecciones':
			$f = pd_seo_redir_fila( $it['id'] );
			if ( ! $f ) {
				return array( 'no-existe', '' );
			}
			return array( 'inactive' === $f['status'] ? 'hecho' : 'pendiente', 'origen ' . implode( ', ', wp_list_pluck( (array) pd_seo_deserializar( $f['sources'] ), 'pattern' ) ) );
		case 'alt_imagenes':
		case 'alt_catering_casero':
			$id = isset( $it['id'] ) ? (int) $it['id'] : pd_seo_id_por_archivo( $it['archivo'] );
			if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
				return array( 'no-existe', '' );
			}
			$alt = trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
			return array( '' === $alt ? 'pendiente' : 'hecho', '' === $alt ? 'imagen ' . $id . ' sin texto' : 'ya tiene: ' . $alt );
		case 'textos':
			if ( ! empty( $it['global'] ) ) {
				// Solo cuentan los textos que se pueden cambiar (no las direcciones ni los ajustes).
				$ids = array();
				foreach ( pd_seo_buscar_posts( $it['buscar'] ) as $pid ) {
					list( $cuentas ) = pd_seo_preparar_sustitucion( get_post( $pid ), $it['buscar'], $it['reemplazar'], $it['campos'] );
					if ( array_sum( $cuentas ) ) {
						$ids[] = $pid;
					}
				}
				return array( $ids ? 'pendiente' : 'hecho', $ids ? 'aparece en: ' . implode( ', ', $ids ) : '' );
			}
			$p = pd_seo_post_por_slug( $it['slug'] );
			if ( ! $p ) {
				return array( 'no-existe', '' );
			}
			list( $cuentas ) = pd_seo_preparar_sustitucion( $p, $it['buscar'], $it['reemplazar'], $it['campos'] );
			return array( array_sum( $cuentas ) ? 'pendiente' : 'hecho', 'post ' . $p->ID );
		case 'seo':
			if ( ! get_post( (int) $it['id'] ) ) {
				return array( 'no-existe', '' );
			}
			$r = pd_seo_op_editar_seo( $it['id'], $it, true );
			if ( is_wp_error( $r ) ) {
				return array( 'no-existe', $r->get_error_message() );
			}
			return array( ! empty( $r['sin_cambios'] ) ? 'hecho' : 'pendiente', ! empty( $r['diferencias'] ) ? implode( ', ', array_keys( $r['diferencias'] ) ) : '' );
	}
	return array( 'desconocido', '' );
}

/** Aplica (o simula) un elemento. */
function pd_seo_paquete_aplicar_item( $bloque, $it, $simular, $linea_base = array() ) {
	switch ( $bloque ) {
		case 'redirecciones':
			return pd_seo_op_redir_crear( $it['origen'], $it['destino'], isset( $it['codigo'] ) ? $it['codigo'] : 301, $simular );
		case 'desactivar_redirecciones':
			return pd_seo_op_redir_estado( $it['id'], 'inactive', isset( $it['origen_contiene'] ) ? $it['origen_contiene'] : '', $simular );
		case 'alt_imagenes':
		case 'alt_catering_casero':
			return pd_seo_op_alt( array( $it ), true, $simular );
		case 'textos':
			if ( ! empty( $it['global'] ) ) {
				$res = array();
				foreach ( pd_seo_buscar_posts( $it['buscar'] ) as $id ) {
					$r     = pd_seo_op_sustituir( $id, $it['buscar'], $it['reemplazar'], $it['campos'], null, $simular );
					$res[] = is_wp_error( $r ) ? array( 'id' => $id, 'error' => $r->get_error_message() ) : $r;
				}
				return $res;
			}
			$p = pd_seo_post_por_slug( $it['slug'] );
			return $p ? pd_seo_op_sustituir( $p->ID, $it['buscar'], $it['reemplazar'], $it['campos'], null, $simular ) : new WP_Error( 'pd_seo_no_existe', 'No existe ' . $it['slug'] );
		case 'seo':
			return pd_seo_op_editar_seo( $it['id'], $it, $simular, $linea_base );
	}
	return new WP_Error( 'pd_seo_bloque', 'Bloque desconocido.' );
}
