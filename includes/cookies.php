<?php
/**
 * Cookies (LSSI): las etiquetas de Google que pone Site Kit no se cargan hasta que
 * el visitante acepta las cookies de estadística en Complianz.
 *
 * Por qué: con Site Kit, Complianz solo permite el «modo de consentimiento avanzado»,
 * que carga Google Analytics y Tag Manager antes de elegir (y después de «Denegar»)
 * y envía visitas sin cookies. Aquí se marcan esas etiquetas igual que Complianz marca
 * las que bloquea (type="text/plain" + data-category="statistics"), y Complianz las
 * activa él mismo cuando el visitante acepta estadísticas.
 *
 * Se mantiene sin bloquear la configuración del modo de consentimiento (valores por
 * defecto «denegado»), para que al aceptar Google reciba el consentimiento correcto.
 *
 * Se puede desactivar con: add_filter( 'pd_seo_bloquear_google_sin_consentimiento', '__return_false' );
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** ¿Hay que bloquear? Solo con Complianz y Site Kit activos, en la parte pública. */
function pd_seo_bloquear_google_activo() {
	static $activo = null;
	if ( null !== $activo ) {
		return $activo;
	}
	$base = ! is_admin()
		&& defined( 'GOOGLESITEKIT_VERSION' )
		&& ( defined( 'CMPLZ_VERSION' ) || class_exists( 'COMPLIANZ' ) )
		&& (bool) apply_filters( 'pd_seo_bloquear_google_sin_consentimiento', true );
	if ( ! did_action( 'wp_enqueue_scripts' ) ) {
		// Aún no se sabe si Complianz mostrará su aviso: se bloquea por prudencia y no se guarda la respuesta.
		return $base;
	}
	// Solo si Complianz va a mostrar su aviso en esta página (si no, nadie desbloquearía las etiquetas).
	$activo = $base && wp_script_is( 'cmplz-cookiebanner', 'enqueued' );
	return $activo;
}

/** Marca un script como bloqueado por Complianz hasta el consentimiento de estadística. */
function pd_seo_marcar_bloqueado( $attr, $categoria = 'statistics' ) {
	if ( isset( $attr['src'] ) ) {
		$attr['data-cmplz-src'] = $attr['src'];
		unset( $attr['src'] );
	}
	unset( $attr['async'], $attr['defer'] );
	$attr['type']          = 'text/plain';
	$attr['data-category'] = $categoria;
	$attr['data-service']  = 'google-analytics';
	return $attr;
}

// La librería gtag.js de Site Kit (handle «google_gtagjs»).
add_filter(
	'wp_script_attributes',
	function ( $attr ) {
		// «google_gtagjs-js» y, con Google tag gateway, «google_gtagjs-<ID>-js» (uno por etiqueta).
		$id = isset( $attr['id'] ) ? (string) $attr['id'] : '';
		if ( pd_seo_bloquear_google_activo() && 0 === strpos( $id, 'google_gtagjs' ) && '-js' === substr( $id, -3 ) ) {
			// Las etiquetas de Google Ads (AW-) son de márketing, no de estadística.
			return pd_seo_marcar_bloqueado( $attr, false !== strpos( $id, '-AW-' ) ? 'marketing' : 'statistics' );
		}
		return $attr;
	},
	20
);

// La configuración de Analytics (gtag('config'…)) y el fragmento de Tag Manager.
add_filter(
	'wp_inline_script_attributes',
	function ( $attr, $js ) {
		if ( ! pd_seo_bloquear_google_activo() ) {
			return $attr;
		}
		$id = isset( $attr['id'] ) ? (string) $attr['id'] : '';
		if ( 0 === strpos( $id, 'google_gtagjs' ) && '-js-after' === substr( $id, -9 ) ) {
			// Siempre «estadística»: este script mezcla Analytics y, si lo hay, Ads. El modo de consentimiento
			// ya mantiene ad_storage denegado hasta que el visitante acepte márketing.
			return pd_seo_marcar_bloqueado( $attr );
		}
		if ( false !== strpos( (string) $js, 'googletagmanager.com/gtm.js' ) ) {
			return pd_seo_marcar_bloqueado( $attr );
		}
		return $attr;
	},
	20,
	2
);

// Sin JavaScript, el iframe de Tag Manager (noscript) también se cargaría sin consentimiento: Site Kit lo omite con esto.
add_filter(
	'googlesitekit_tagmanager_tag_block_on_consent',
	function ( $v ) {
		return pd_seo_bloquear_google_activo() ? true : $v;
	}
);
