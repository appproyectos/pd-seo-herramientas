<?php
/**
 * Pantalla Herramientas > PD SEO: estado, pausa, historial y botón de deshacer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'admin_menu',
	function () {
		add_management_page( 'PD SEO Herramientas', 'PD SEO', 'manage_options', 'pd-seo', 'pd_seo_pantalla' );
	}
);

/** Acciones de la pantalla (con nonce). */
add_action(
	'admin_post_pd_seo',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Sin permiso.' );
		}
		check_admin_referer( 'pd_seo_accion' );
		$hacer = isset( $_POST['hacer'] ) ? sanitize_key( wp_unslash( $_POST['hacer'] ) ) : '';
		$msg   = '';
		if ( 'deshacer' === $hacer ) {
			$r   = pd_seo_revertir( isset( $_POST['cambio'] ) ? absint( $_POST['cambio'] ) : 0, 'deshecho', 'Deshecho desde el escritorio', ! empty( $_POST['forzar'] ) );
			$msg = is_wp_error( $r ) ? $r->get_error_message() : 'Deshechos los cambios: ' . implode( ', ', $r ) . '.';
		} elseif ( 'pausa' === $hacer ) {
			pd_seo_poner_pausa( true, 'Pausa puesta desde el escritorio.' );
			$msg = 'Pausa activada.';
		} elseif ( 'quitar_pausa' === $hacer ) {
			pd_seo_poner_pausa( false );
			delete_option( 'pd_seo_aviso' );
			$msg = 'Pausa quitada.';
		} elseif ( 'portal_conectar' === $hacer && function_exists( 'pd_seo_portal_conectar_con_clave' ) ) {
			$r   = pd_seo_portal_conectar_con_clave( isset( $_POST['clave'] ) ? sanitize_text_field( wp_unslash( $_POST['clave'] ) ) : '', ! empty( $_POST['tienda'] ) );
			$msg = is_wp_error( $r ) ? 'No se ha conectado: ' . $r->get_error_message() : $r;
		} elseif ( 'revisar' === $hacer ) {
			$r   = pd_seo_vigilar_todo();
			$msg = 'Revisados ' . count( $r ) . ' cambios de las últimas 24 horas.';
		}
		set_transient( 'pd_seo_msg_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( admin_url( 'tools.php?page=pd-seo' ) );
		exit;
	}
);

/** Aviso en el escritorio si las herramientas están en pausa. */
add_action(
	'admin_notices',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$p = pd_seo_en_pausa();
		if ( $p ) {
			printf(
				'<div class="notice notice-error"><p><strong>PD SEO Herramientas en pausa:</strong> %s <a href="%s">Revisar</a></p></div>',
				esc_html( $p['motivo'] ),
				esc_url( admin_url( 'tools.php?page=pd-seo' ) )
			);
		}
	}
);

function pd_seo_boton( $hacer, $texto, $extra = array(), $clase = 'button' ) {
	$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
	$html .= wp_nonce_field( 'pd_seo_accion', '_wpnonce', true, false );
	$html .= '<input type="hidden" name="action" value="pd_seo"><input type="hidden" name="hacer" value="' . esc_attr( $hacer ) . '">';
	foreach ( $extra as $k => $v ) {
		$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
	}
	$html .= '<button class="' . esc_attr( $clase ) . '">' . esc_html( $texto ) . '</button></form>';
	return $html;
}

function pd_seo_pantalla() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$msg = get_transient( 'pd_seo_msg_' . get_current_user_id() );
	delete_transient( 'pd_seo_msg_' . get_current_user_id() );
	$pausa = pd_seo_en_pausa();
	$log   = array_slice( array_reverse( pd_seo_log() ), 0, 100 );
	$nombres = array(
		'aplicado'            => 'Aplicado',
		'revertido-auto'      => 'Deshecho solo (fallaba al aplicarlo)',
		'revertido-vigilante' => 'Deshecho solo (falló en la revisión)',
		'deshecho'            => 'Deshecho a petición',
		'deshecho-en-cadena'  => 'Deshecho en cadena',
		'en-curso'            => 'En curso (pendiente de comprobar)',
		'no-aplicado'         => 'No aplicado (error al aplicar)',
	);
	echo '<div class="wrap"><h1>PD SEO Herramientas</h1>';
	if ( $msg ) {
		echo '<div class="notice notice-info"><p>' . esc_html( $msg ) . '</p></div>';
	}
	echo '<p>Cada cambio se comprueba antes y después de aplicarlo, y otra vez a los 5 y a los 60 minutos. Si la página falla, el cambio se deshace solo y se avisa por correo a ' . esc_html( get_option( 'admin_email' ) ) . '.</p>';
	echo '<p><strong>Estado:</strong> ' . ( $pausa ? '<span style="color:#b32d2e">En pausa: ' . esc_html( $pausa['motivo'] ) . '</span> ' . pd_seo_boton( 'quitar_pausa', 'Quitar la pausa', array(), 'button button-primary' ) : '<span style="color:#008a20">Activo</span> ' . pd_seo_boton( 'pausa', 'Poner en pausa' ) ) . ' ' . pd_seo_boton( 'revisar', 'Revisar ahora los cambios recientes' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- pd_seo_boton escapa.
	if ( function_exists( 'pd_seo_portal_caja' ) ) {
		pd_seo_portal_caja();
	}
	echo '<table class="widefat striped"><thead><tr><th>Nº</th><th>Fecha</th><th>Usuario</th><th>Acción</th><th>Detalle</th><th>Estado</th><th></th></tr></thead><tbody>';
	if ( ! $log ) {
		echo '<tr><td colspan="7">Todavía no hay cambios.</td></tr>';
	}
	foreach ( $log as $e ) {
		$estado = isset( $nombres[ $e['estado'] ] ) ? $nombres[ $e['estado'] ] : $e['estado'];
		echo '<tr><td>' . (int) $e['n'] . '</td><td>' . esc_html( $e['fecha'] ) . '</td><td>' . esc_html( $e['usuario'] ) . '</td><td>' . esc_html( $e['accion'] ) . '</td><td>' . esc_html( $e['detalle'] ) . ( $e['motivo'] ? '<br><em>' . esc_html( $e['motivo'] ) . '</em>' : '' ) . '</td><td>' . esc_html( $estado ) . '</td><td>';
		if ( 'aplicado' === $e['estado'] ) {
			echo pd_seo_boton( 'deshacer', 'Deshacer', array( 'cambio' => (int) $e['n'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</td></tr>';
	}
	echo '</tbody></table></div>';
}
