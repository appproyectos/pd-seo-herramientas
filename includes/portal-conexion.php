<?php
/**
 * Conexión con la app de clientes en un clic (1.5.0).
 *
 * El portal publica las entradas del blog con un usuario propio, «pd-portal», que nunca es
 * administrador: Editor, o Gestor de la tienda si la web tiene WooCommerce y el cliente usa la Tienda.
 * Aquí se crea ese usuario y su contraseña de aplicación «PD Portal» y se le entregan al portal
 * por uno de estos dos caminos:
 *
 * 1. Desde el portal, si la web está en su Flota: el portal llama a POST pd-seo/v1/portal-conectar
 *    con el acceso de la Flota (administrador) y recibe el usuario y la contraseña de aplicación.
 * 2. Desde aquí (Herramientas → PD SEO): se pega la «clave de conexión» que da la ficha del cliente
 *    en el portal (sirve una vez y caduca en una hora) y esta web se la envía al portal.
 *
 * Cada conexión nueva anula la contraseña «PD Portal» anterior. El usuario no tiene contraseña de
 * acceso conocida: solo entra por la contraseña de aplicación, que se revoca en su perfil.
 *
 * Además, si la web no tiene plantilla propia de entradas, da un aspecto cuidado a las partes de
 * la plantilla de la casa (entradilla, cita, preguntas frecuentes y cierre), con los colores de la web.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'PD_SEO_SIN_PORTAL' ) && PD_SEO_SIN_PORTAL ) {
	return;
}

define( 'PD_SEO_PORTAL_USUARIO', 'pd-portal' );
define( 'PD_SEO_PORTAL_APP', 'PD Portal' );

/**
 * Crea (o pone al día) el usuario «pd-portal» y le da una contraseña de aplicación nueva.
 * $tienda = true: Gestor de la tienda si existe ese perfil. Devuelve array( url, usuario, clave, perfil ) o WP_Error.
 */
function pd_seo_portal_preparar_usuario( $tienda = false, $revocar = true ) {
	if ( ! class_exists( 'WP_Application_Passwords' ) || ! wp_is_application_passwords_available() ) {
		return new WP_Error( 'pd_seo_portal', 'Las contraseñas de aplicación están desactivadas en esta web (WordPress solo las permite con HTTPS o en local, y algún plugin de seguridad las apaga).' );
	}
	$perfil = $tienda && get_role( 'shop_manager' ) ? 'shop_manager' : 'editor';
	$u      = get_user_by( 'login', PD_SEO_PORTAL_USUARIO );
	if ( $u && ( user_can( $u, 'manage_options' ) || is_super_admin( $u->ID ) ) ) {
		return new WP_Error( 'pd_seo_portal', 'Ya existe un usuario «' . PD_SEO_PORTAL_USUARIO . '» y es administrador. Por seguridad no se usa: cámbiale el perfil a Editor o bórralo y vuelve a conectar.' );
	}
	if ( ! $u ) {
		$id = wp_insert_user(
			array(
				'user_login'   => PD_SEO_PORTAL_USUARIO,
				'user_pass'    => wp_generate_password( 40, true, true ),
				'display_name' => 'PD Portal (Proyectos Digitales)',
				'nickname'     => 'PD Portal',
				'role'         => $perfil,
				'description'  => 'Usuario de la app de clientes de Proyectos Digitales para publicar las entradas del blog. No es administrador.',
			)
		);
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'pd_seo_portal', 'No se ha podido crear el usuario: ' . $id->get_error_message() );
		}
		$u = get_user_by( 'id', $id );
	} elseif ( ! in_array( $perfil, (array) $u->roles, true ) ) {
		$u->set_role( $perfil );
	}
	$nueva = WP_Application_Passwords::create_new_application_password( $u->ID, array( 'name' => PD_SEO_PORTAL_APP ) );
	if ( is_wp_error( $nueva ) ) {
		return new WP_Error( 'pd_seo_portal', 'No se ha podido crear la contraseña de aplicación: ' . $nueva->get_error_message() );
	}
	if ( $revocar ) {
		pd_seo_portal_revocar( $u->ID, $nueva[1]['uuid'] );
	}
	return array(
		'url'     => home_url( '/' ),
		'usuario' => PD_SEO_PORTAL_USUARIO,
		'clave'   => $nueva[0],
		'perfil'  => $perfil,
		'user_id' => $u->ID,
		'uuid'    => $nueva[1]['uuid'],
	);
}

/** Anula las contraseñas «PD Portal» del usuario salvo $menos (uuid). */
function pd_seo_portal_revocar( $user_id, $menos = '' ) {
	foreach ( WP_Application_Passwords::get_user_application_passwords( $user_id ) as $ap ) {
		if ( PD_SEO_PORTAL_APP === $ap['name'] && $ap['uuid'] !== $menos ) {
			WP_Application_Passwords::delete_application_password( $user_id, $ap['uuid'] );
		}
	}
}

/**
 * Recorta lo que puede hacer «pd-portal» aunque sea Editor o Gestor de la tienda: solo crear y
 * editar sus propias entradas, subir fotos y (con Tienda) los productos. Así, si alguien se hiciera
 * con el portal, no podría meter código en la web (unfiltered_html), tocar ni borrar páginas,
 * borrar o cambiar entradas de otros, ni tocar usuarios, temas o plugins.
 */
function pd_seo_portal_permisos_vetados() {
	return (array) apply_filters(
		'pd_seo_portal_permisos_vetados',
		array(
			'unfiltered_html', 'unfiltered_upload',
			'edit_others_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts', 'edit_private_posts', 'read_private_posts',
			'edit_pages', 'edit_others_pages', 'edit_published_pages', 'edit_private_pages', 'publish_pages',
			'delete_pages', 'delete_others_pages', 'delete_published_pages', 'delete_private_pages', 'read_private_pages',
			'moderate_comments', 'manage_links', 'edit_theme_options', 'edit_dashboard', 'import', 'export',
			'list_users', 'edit_users', 'create_users', 'delete_users', 'promote_users', 'remove_users',
			'manage_options', 'install_plugins', 'activate_plugins', 'edit_plugins', 'update_plugins', 'delete_plugins',
			'switch_themes', 'edit_themes', 'install_themes', 'update_themes', 'delete_themes', 'update_core', 'edit_files',
		)
	);
}

add_filter(
	'user_has_cap',
	function ( $allcaps, $caps, $args, $user ) {
		if ( $user instanceof WP_User && PD_SEO_PORTAL_USUARIO === $user->user_login ) {
			foreach ( pd_seo_portal_permisos_vetados() as $cap ) {
				$allcaps[ $cap ] = false;
			}
		}
		return $allcaps;
	},
	20,
	4
);

/* ---------- Camino 1: el portal la pide con el acceso de la Flota ---------- */

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'pd-seo/v1',
			'/portal-conectar',
			array(
				'methods'             => 'POST',
				'permission_callback' => function () {
					return current_user_can( 'manage_options' ) && current_user_can( 'create_users' );
				},
				'args'                => array( 'tienda' => array( 'type' => 'boolean', 'default' => false ) ),
				'callback'            => function ( WP_REST_Request $req ) {
					$r = pd_seo_portal_preparar_usuario( (bool) $req['tienda'] );
					if ( is_wp_error( $r ) ) {
						return new WP_Error( $r->get_error_code(), $r->get_error_message(), array( 'status' => 400 ) );
					}
					update_option( 'pd_seo_portal_conexion', array( 'fecha' => current_time( 'Y-m-d H:i' ), 'como' => 'Flota del portal', 'perfil' => $r['perfil'] ), false );
					unset( $r['user_id'], $r['uuid'] );
					return rest_ensure_response( $r );
				},
			)
		);
	}
);

/* ---------- Camino 2: clave de conexión pegada aquí ---------- */

/**
 * Lee la clave de conexión del portal: «pdp1.» + base64url de { p: dirección del portal, t: código }.
 * Devuelve array( portal, codigo ) o WP_Error.
 */
function pd_seo_portal_leer_clave( $clave ) {
	$clave = trim( (string) $clave );
	if ( 0 !== strpos( $clave, 'pdp1.' ) ) {
		return new WP_Error( 'pd_seo_portal', 'Esa no es una clave de conexión del portal (empieza por «pdp1.»).' );
	}
	$json = base64_decode( strtr( substr( $clave, 5 ), '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	$d    = $json ? json_decode( $json, true ) : null;
	if ( ! is_array( $d ) || empty( $d['p'] ) || empty( $d['t'] ) || ! preg_match( '/^[A-Za-z0-9]{20,64}$/', (string) $d['t'] ) ) {
		return new WP_Error( 'pd_seo_portal', 'La clave de conexión está incompleta. Cópiala entera desde la ficha del cliente.' );
	}
	$portal = esc_url_raw( (string) $d['p'], array( 'https', 'http' ) );
	$host   = wp_parse_url( $portal, PHP_URL_HOST );
	if ( ! $portal || ! $host || ( 'https' !== wp_parse_url( $portal, PHP_URL_SCHEME ) && 'local' !== wp_get_environment_type() ) ) {
		return new WP_Error( 'pd_seo_portal', 'La dirección del portal de la clave no es válida (tiene que ser https).' );
	}
	// Solo el portal de la agencia (se puede cambiar con el filtro), salvo pruebas en local.
	$permitidos = (array) apply_filters( 'pd_seo_portales', array( 'clientes.proyectosdigitales.es' ) );
	if ( ! in_array( $host, $permitidos, true ) && 'local' !== wp_get_environment_type() ) {
		return new WP_Error( 'pd_seo_portal', 'Esa clave es de un portal que no es el de Proyectos Digitales (' . $host . ').' );
	}
	return array( 'portal' => $portal, 'codigo' => (string) $d['t'] );
}

/** Conecta esta web con el portal usando la clave pegada. Devuelve el texto para el aviso. */
function pd_seo_portal_conectar_con_clave( $clave, $tienda ) {
	$k = pd_seo_portal_leer_clave( $clave );
	if ( is_wp_error( $k ) ) {
		return $k;
	}
	// La contraseña anterior sigue valiendo hasta que el portal acepte la nueva.
	$u = pd_seo_portal_preparar_usuario( $tienda, false );
	if ( is_wp_error( $u ) ) {
		return $u;
	}
	$descartar = function () use ( $u ) {
		WP_Application_Passwords::delete_application_password( $u['user_id'], $u['uuid'] );
	};
	$resp = wp_remote_post(
		untrailingslashit( $k['portal'] ) . '/wp-json/pd-portal/v1/conectar-web',
		array(
			'timeout' => 30,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'codigo' => $k['codigo'], 'url' => $u['url'], 'usuario' => $u['usuario'], 'clave' => $u['clave'] ) ),
		)
	);
	if ( is_wp_error( $resp ) ) {
		$descartar();
		return new WP_Error( 'pd_seo_portal', 'No se ha podido hablar con el portal: ' . $resp->get_error_message() );
	}
	$d = json_decode( wp_remote_retrieve_body( $resp ), true );
	if ( 200 !== (int) wp_remote_retrieve_response_code( $resp ) || empty( $d['ok'] ) ) {
		$descartar();
		return new WP_Error( 'pd_seo_portal', 'El portal no ha aceptado la conexión: ' . ( is_array( $d ) && ! empty( $d['message'] ) ? $d['message'] : 'respuesta ' . wp_remote_retrieve_response_code( $resp ) ) );
	}
	pd_seo_portal_revocar( $u['user_id'], $u['uuid'] );
	update_option( 'pd_seo_portal_conexion', array( 'fecha' => current_time( 'Y-m-d H:i' ), 'como' => 'clave de conexión', 'perfil' => $u['perfil'], 'cliente' => sanitize_text_field( (string) $d['cliente'] ) ), false );
	return 'Web conectada con la app de ' . sanitize_text_field( (string) $d['cliente'] ) . '. El portal ya puede publicar entradas con el usuario «' . PD_SEO_PORTAL_USUARIO . '» (' . ( 'editor' === $u['perfil'] ? 'Editor' : 'Gestor de la tienda' ) . ').';
}

/** Caja de la pantalla Herramientas → PD SEO. */
function pd_seo_portal_caja() {
	$c = get_option( 'pd_seo_portal_conexion' );
	echo '<div class="card" style="max-width:820px;margin:16px 0"><h2>App de clientes (PD Portal)</h2>';
	if ( is_array( $c ) && ! empty( $c['fecha'] ) ) {
		echo '<p>Conectada el ' . esc_html( $c['fecha'] ) . ' (' . esc_html( $c['como'] ) . ( ! empty( $c['cliente'] ) ? ', app de ' . esc_html( $c['cliente'] ) : '' ) . '). Usuario «' . esc_html( PD_SEO_PORTAL_USUARIO ) . '», nunca administrador. Para cortarla: Usuarios → ' . esc_html( PD_SEO_PORTAL_USUARIO ) . ' → «Contraseñas de aplicación» → Revocar.</p>';
	} else {
		echo '<p>Para que el portal publique las entradas del blog de esta web: en el portal, ficha del cliente → «Web del cliente» → «Generar clave de conexión», cópiala y pégala aquí. Se crea solo un usuario «' . esc_html( PD_SEO_PORTAL_USUARIO ) . '» con perfil Editor (nunca administrador).</p>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'pd_seo_accion' );
	echo '<input type="hidden" name="action" value="pd_seo"><input type="hidden" name="hacer" value="portal_conectar">';
	echo '<p><label for="pd-seo-clave">Clave de conexión</label><br><input type="text" id="pd-seo-clave" name="clave" class="large-text code" autocomplete="off" placeholder="pdp1.…" style="max-width:100%"></p>';
	if ( class_exists( 'WooCommerce' ) ) {
		echo '<p><label><input type="checkbox" name="tienda" value="1"> El cliente usa la Tienda de la app (perfil Gestor de la tienda en vez de Editor)</label></p>';
	}
	echo '<p><button class="button button-primary">' . ( $c ? 'Volver a conectar' : 'Conectar con el portal' ) . '</button></p></form></div>';
}

/* ---------- Aspecto por defecto de las entradas con la plantilla de la casa ---------- */

/** ¿La web tiene una plantilla propia de entradas de Elementor Pro («Entrada individual»)? */
function pd_seo_portal_hay_plantilla_entrada() {
	if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
		return false;
	}
	$c = get_option( 'elementor_pro_theme_builder_conditions', array() );
	// Plantillas «Individual» cuyas condiciones cubren las entradas (todas, todo lo individual o
	// «singular/post…»). Una plantilla solo para páginas no cuenta.
	foreach ( array( 'single', 'single-post' ) as $lugar ) {
		if ( empty( $c[ $lugar ] ) || ! is_array( $c[ $lugar ] ) ) {
			continue;
		}
		foreach ( $c[ $lugar ] as $condiciones ) {
			foreach ( (array) $condiciones as $cond ) {
				if ( preg_match( '#^include/(general|singular$|singular/(post|in_|post_by_author|by_author))#', (string) $cond ) ) {
					return true;
				}
			}
		}
	}
	return false;
}

add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! is_singular( 'post' ) || apply_filters( 'pd_seo_estilo_entradas', pd_seo_portal_hay_plantilla_entrada() ? 'propio' : 'casa' ) !== 'casa' ) {
			return;
		}
		$p = get_post();
		if ( ! $p || false === strpos( $p->post_content, 'pd-entradilla' ) ) {
			return; // Solo las entradas hechas con la plantilla de la casa.
		}
		$c = 'var(--e-global-color-primary, var(--wp--preset--color--primary, var(--wp--preset--color--contrast, #222)))';
		$css = '.pd-entradilla{font-size:1.15em;line-height:1.6;opacity:.9;margin-bottom:1.6em}'
			. '.pd-entradilla~.wp-block-image img{border-radius:12px;width:100%;height:auto}'
			. '.pd-cita{border-left:4px solid ' . $c . ';margin:2em 0;padding:.6em 1.2em;font-style:italic}.pd-cita cite{display:block;margin-top:.5em;font-style:normal;font-size:.9em;opacity:.75}'
			. '.pd-faq{border-bottom:1px solid rgba(0,0,0,.12);padding:.9em 0}.pd-faq summary{cursor:pointer;font-weight:600;list-style-position:outside;min-height:44px;display:flex;align-items:center}.pd-faq p{margin:.6em 0 0}'
			. '.pd-cierre{margin:2.5em 0 1em;padding:1.6em;border-radius:14px;background:rgba(0,0,0,.04);text-align:center}.pd-cierre .wp-block-buttons{justify-content:center}'
			. '.pd-cierre .wp-block-button__link{background:' . $c . ';color:#fff;border-radius:999px;padding:.8em 1.6em;text-decoration:none;display:inline-block;min-height:44px}'
			. '@media (max-width:600px){.pd-cierre{padding:1.2em}.pd-entradilla{font-size:1.05em}}';
		wp_register_style( 'pd-seo-entradas', false, array(), PD_SEO_VER );
		wp_enqueue_style( 'pd-seo-entradas' );
		wp_add_inline_style( 'pd-seo-entradas', $css );
	},
	30
);
