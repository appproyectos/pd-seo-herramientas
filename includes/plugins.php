<?php
/**
 * Instalación y actualización de plugins desde el MCP.
 *
 * Solo desde dos orígenes: la carpeta de descargas de la agencia (PD_SEO_DESCARGAS)
 * y el directorio oficial de WordPress.org. Nunca desde una dirección libre.
 * Comprueba la portada antes y después; si la web empeora, desactiva el plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Carpeta de la agencia con los zips. Se puede cambiar en wp-config.php.
if ( ! defined( 'PD_SEO_DESCARGAS' ) ) {
	define( 'PD_SEO_DESCARGAS', 'https://proyectosdigitales.es/Descargas/' );
}
define( 'PD_SEO_PLUGINS_LOG', 'pd_seo_plugins_historial' ); // Últimas instalaciones hechas por aquí.

/** ¿Es un zip de la carpeta de descargas de la agencia? (https, sin subcarpetas, nombre simple). */
function pd_seo_zip_permitido( $url ) {
	$url  = (string) $url;
	$base = trailingslashit( PD_SEO_DESCARGAS );
	if ( 'https' !== wp_parse_url( $base, PHP_URL_SCHEME ) || 0 !== strpos( $url, $base ) ) {
		return false;
	}
	return (bool) preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*\.zip$/', substr( $url, strlen( $base ) ) );
}

/** Resuelve de dónde se descarga. Devuelve array( origen, url, nombre, version, slug ) o WP_Error. */
function pd_seo_plugin_origen( $in ) {
	$origen = isset( $in['origen'] ) ? sanitize_key( $in['origen'] ) : '';
	if ( 'descargas' === $origen ) {
		$archivo = isset( $in['archivo'] ) ? trim( (string) $in['archivo'] ) : '';
		$url     = trailingslashit( PD_SEO_DESCARGAS ) . $archivo;
		if ( ! pd_seo_zip_permitido( $url ) ) {
			return new WP_Error( 'pd_seo_zip', 'Indica en «archivo» el nombre de un zip de la carpeta de descargas (solo letras, números, punto, guion y guion bajo; sin carpetas). Por ejemplo: pd-seo-herramientas-1.2.0.zip' );
		}
		return array( 'origen' => 'descargas', 'url' => $url, 'nombre' => $archivo, 'version' => '', 'slug' => '' );
	}
	if ( 'wordpress' === $origen ) {
		$slug = isset( $in['slug'] ) ? sanitize_key( $in['slug'] ) : '';
		if ( '' === $slug ) {
			return new WP_Error( 'pd_seo_slug', 'Indica en «slug» el identificador del plugin en WordPress.org (por ejemplo: mainwp-child).' );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		$info = plugins_api( 'plugin_information', array( 'slug' => $slug, 'fields' => array( 'sections' => false ) ) );
		if ( is_wp_error( $info ) ) {
			return new WP_Error( 'pd_seo_wporg', 'WordPress.org no devuelve el plugin «' . $slug . '»: ' . $info->get_error_message() );
		}
		$url = isset( $info->download_link ) ? (string) $info->download_link : '';
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || 'downloads.wordpress.org' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new WP_Error( 'pd_seo_wporg', 'La descarga de «' . $slug . '» no viene de downloads.wordpress.org: no la instalo.' );
		}
		return array( 'origen' => 'wordpress', 'url' => $url, 'nombre' => isset( $info->name ) ? wp_strip_all_tags( html_entity_decode( (string) $info->name, ENT_QUOTES, 'UTF-8' ) ) : $slug, 'version' => isset( $info->version ) ? (string) $info->version : '', 'slug' => $slug );
	}
	return new WP_Error( 'pd_seo_origen', 'Origen no válido: usa «descargas» (zip de la carpeta de la agencia) o «wordpress» (directorio oficial).' );
}

/** Plugins instalados: archivo, nombre, versión y si está activo. */
function pd_seo_plugins_instalados() {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$out = array();
	foreach ( get_plugins() as $archivo => $p ) {
		$out[] = array(
			'plugin'  => $archivo,
			'nombre'  => isset( $p['Name'] ) ? $p['Name'] : $archivo,
			'version' => isset( $p['Version'] ) ? $p['Version'] : '',
			'activo'  => is_plugin_active( $archivo ),
		);
	}
	return $out;
}

/** Apunta una instalación (se guardan las 50 últimas). */
function pd_seo_plugins_apuntar( $e ) {
	$log   = get_option( PD_SEO_PLUGINS_LOG, array() );
	$log   = is_array( $log ) ? $log : array();
	$u     = wp_get_current_user();
	$log[] = array_merge(
		array( 'fecha' => current_time( 'mysql' ), 'usuario' => $u && $u->exists() ? $u->user_login : 'sistema' ),
		$e
	);
	update_option( PD_SEO_PLUGINS_LOG, array_slice( $log, -50 ), false );
}

/**
 * Instala (o actualiza, si ya está) un plugin y, si se pide, lo activa.
 * $in: origen (descargas|wordpress), archivo, slug, activar (true), simular (true).
 */
function pd_seo_instalar_plugin( $in ) {
	$simular = ! isset( $in['simular'] ) || (bool) $in['simular'];
	$activar = ! isset( $in['activar'] ) || (bool) $in['activar'];

	if ( ! current_user_can( 'install_plugins' ) || ( $activar && ! current_user_can( 'activate_plugins' ) ) ) {
		return new WP_Error( 'pd_seo_permiso', 'Este usuario no puede instalar o activar plugins en esta web.' );
	}
	if ( ! wp_is_file_mod_allowed( 'pd_seo_instalar_plugin' ) ) {
		return new WP_Error( 'pd_seo_bloqueado', 'Esta web tiene bloqueada la instalación de plugins (DISALLOW_FILE_MODS).' );
	}
	$pausa = pd_seo_en_pausa();
	if ( $pausa && ! $simular ) {
		return new WP_Error( 'pd_seo_pausa', 'Las herramientas están en pausa de seguridad: ' . $pausa['motivo'] );
	}

	$o = pd_seo_plugin_origen( $in );
	if ( is_wp_error( $o ) ) {
		return $o;
	}

	// ¿Ya está instalado? Solo se puede saber de antemano con los de WordPress.org (por su carpeta).
	$ya = null;
	if ( '' !== $o['slug'] ) {
		foreach ( pd_seo_plugins_instalados() as $p ) {
			if ( 0 === strpos( $p['plugin'], $o['slug'] . '/' ) ) {
				$ya = $p;
				break;
			}
		}
	}

	if ( $simular ) {
		return array(
			'simulado'      => true,
			'origen'        => $o['origen'],
			'descarga'      => $o['url'],
			'nombre'        => $o['nombre'],
			'version_nueva' => $o['version'],
			'ya_instalado'  => $ya ? $ya : ( '' !== $o['slug'] ? false : 'se sabrá al instalar' ),
			'se_activaria'  => $activar,
			'nota'          => 'No se ha instalado nada. Repite con simular=false para aplicarlo.',
		);
	}

	if ( get_transient( 'pd_seo_instalando' ) ) {
		return new WP_Error( 'pd_seo_en_curso', 'Hay otra instalación en curso en esta web; espera unos minutos.' );
	}
	set_transient( 'pd_seo_instalando', 1, 5 * MINUTE_IN_SECONDS );

	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	// 1. La portada antes. Sin comprobación no se instala nada.
	$inicio = home_url( '/' );
	$antes  = pd_seo_resumen( pd_seo_comprobar( $inicio ) );
	if ( ! empty( $antes['error'] ) && ! defined( 'PD_SEO_SIN_COMPROBACION' ) ) {
		delete_transient( 'pd_seo_instalando' );
		return new WP_Error( 'pd_seo_sin_comprobacion', 'El servidor no puede comprobar su propia web (' . $antes['error'] . '). Sin comprobación no instalo plugins.' );
	}

	// 2. Instalar con el instalador de WordPress (sobrescribe si ya estaba: sirve para actualizar).
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

	$skin     = new WP_Ajax_Upgrader_Skin();
	$upgrader = new Plugin_Upgrader( $skin );
	ob_start();
	$r = $upgrader->install( $o['url'], array( 'overwrite_package' => true ) );
	ob_end_clean();

	$error = '';
	if ( is_wp_error( $r ) ) {
		$error = $r->get_error_message();
	} elseif ( is_wp_error( $skin->result ) ) {
		$error = $skin->result->get_error_message();
	} elseif ( $skin->get_errors()->has_errors() ) {
		$error = $skin->get_error_messages();
	} elseif ( ! $r ) {
		$error = 'WordPress no ha podido escribir en la carpeta de plugins (permisos o credenciales de archivos).';
	}
	$archivo = $error ? '' : (string) $upgrader->plugin_info();
	if ( ! $error && '' === $archivo ) {
		$error = 'El zip se ha descomprimido pero no contiene un plugin de WordPress reconocible.';
	}
	if ( $error ) {
		delete_transient( 'pd_seo_instalando' );
		pd_seo_plugins_apuntar( array( 'origen' => $o['origen'], 'descarga' => $o['url'], 'plugin' => '', 'estado' => 'error', 'motivo' => $error ) );
		return new WP_Error( 'pd_seo_instalar', 'No se ha instalado: ' . $error );
	}

	// 3. Activar (WordPress carga el plugin en modo de prueba: si da error fatal, no queda activo).
	$estaba_activo = is_plugin_active( $archivo );
	$estado        = $estaba_activo ? 'actualizado-activo' : 'instalado-sin-activar';
	$motivo        = '';
	if ( $activar && ! $estaba_activo ) {
		$a = activate_plugin( $archivo );
		if ( is_wp_error( $a ) ) {
			$estado = 'instalado-sin-activar';
			$motivo = 'No se ha podido activar: ' . $a->get_error_message();
		} else {
			$estado = 'instalado-y-activo';
		}
	}

	// 4. La portada después. Si empeora, el plugin se desactiva (no se borra).
	$despues = $antes;
	if ( is_plugin_active( $archivo ) ) {
		$despues = pd_seo_resumen( pd_seo_comprobar( $inicio ) );
		$peor    = pd_seo_empeora( $antes, $despues );
		if ( $peor ) {
			deactivate_plugins( $archivo );
			$estado = 'desactivado-por-fallo';
			$motivo = 'La portada empeoró tras activarlo (' . $peor . '). El plugin queda instalado pero desactivado.';
			pd_seo_avisar( 'Plugin desactivado tras instalarlo', "Se instaló el plugin {$archivo} y la portada empeoró: {$peor}\nSe ha desactivado automáticamente. Sigue instalado." );
		}
	}

	$datos = get_plugin_data( WP_PLUGIN_DIR . '/' . $archivo, false, false );
	$res   = array(
		'simulado'        => false,
		'origen'          => $o['origen'],
		'descarga'        => $o['url'],
		'plugin'          => $archivo,
		'nombre'          => isset( $datos['Name'] ) ? $datos['Name'] : $archivo,
		'version'         => isset( $datos['Version'] ) ? $datos['Version'] : '',
		'estado'          => $estado,
		'motivo'          => $motivo,
		'activo'          => is_plugin_active( $archivo ),
		'portada_antes'   => $antes,
		'portada_despues' => $despues,
	);
	pd_seo_plugins_apuntar( array( 'origen' => $o['origen'], 'descarga' => $o['url'], 'plugin' => $archivo, 'version' => $res['version'], 'estado' => $estado, 'motivo' => $motivo ) );
	delete_transient( 'pd_seo_instalando' );
	return $res;
}
