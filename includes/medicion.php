<?php
/**
 * Medición de solicitudes (leads) en Google Analytics 4.
 *
 * Envía a GA4 un evento cuando:
 * - se envía con éxito un formulario de Fluent Forms → generate_lead
 * - se pulsa un enlace de teléfono (tel:)          → click_telefono
 * - se pulsa un enlace de WhatsApp (wa.me / api.whatsapp.com) → click_whatsapp
 * - se pulsa un enlace de correo (mailto:)          → click_email
 *
 * Solo envía eventos si el visitante ha aceptado las cookies de estadística
 * (WP Consent API, que alimenta Complianz). Sin consentimiento o tras
 * «Rechazar» no se envía nada. No carga librerías: usa el gtag de Site Kit.
 *
 * Se puede desactivar con: add_filter( 'pd_seo_medicion_activa', '__return_false' );
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// WP Rocket no debe retrasar este script: si no, se pierden los clics que sean la primera interacción.
add_filter(
	'rocket_delay_js_exclusions',
	function ( $excluidos ) {
		$excluidos   = (array) $excluidos;
		$excluidos[] = 'pd-seo-medicion';
		return $excluidos;
	}
);

add_action(
	'wp_footer',
	function () {
		if ( is_admin() || ! apply_filters( 'pd_seo_medicion_activa', true ) ) {
			return;
		}
		// No medir en el editor de Elementor ni en el personalizador.
		if ( is_customize_preview() || isset( $_GET['elementor-preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		?>
<script id="pd-seo-medicion">
(function () {
	'use strict';
	// ¿Ha aceptado el visitante las cookies de estadística?
	function pdConsentimiento() {
		if (typeof window.wp_has_consent !== 'function') {
			return false;
		}
		try {
			// Solo «statistics»: Complianz marca «statistics-anonymous» como permitido incluso tras «Rechazar».
			return window.wp_has_consent('statistics');
		} catch (e) {
			return false;
		}
	}

	// Envía el evento a GA4 solo con consentimiento.
	function pdEvento(nombre, datos) {
		if (typeof window.gtag !== 'function' || !pdConsentimiento()) {
			return;
		}
		try {
			window.gtag('event', nombre, datos || {});
		} catch (e) {}
	}

	// Fluent Forms lanza este evento nativo en document tras un envío correcto.
	document.addEventListener('fluentform_submission_success', function (e) {
		var f = e && e.detail ? e.detail.form : null;
		var id = f && f.getAttribute ? String(f.getAttribute('data-form_id') || '') : '';
		pdEvento('generate_lead', { form_id: id, lead_source: 'formulario' });
	});

	// Clics en teléfono, WhatsApp y correo (también si el enlace está en un shadow DOM).
	document.addEventListener('click', function (evento) {
		var p = evento.composedPath ? evento.composedPath() : [];
		var enlace = null;
		for (var i = 0; i < p.length; i++) {
			if (p[i] && p[i].tagName === 'A' && p[i].hasAttribute('href')) {
				enlace = p[i];
				break;
			}
		}
		if (!enlace && evento.target && evento.target.closest) {
			enlace = evento.target.closest('a[href]');
		}
		if (!enlace) {
			return;
		}
		var href = (enlace.getAttribute('href') || '').toLowerCase();
		if (href.indexOf('tel:') === 0) {
			pdEvento('click_telefono', { lead_source: 'telefono' });
		} else if (href.indexOf('wa.me/') !== -1 || href.indexOf('api.whatsapp.com') !== -1 || href.indexOf('whatsapp://') === 0) {
			pdEvento('click_whatsapp', { lead_source: 'whatsapp' });
		} else if (href.indexOf('mailto:') === 0) {
			pdEvento('click_email', { lead_source: 'email' });
		}
	}, true);
})();
</script>
		<?php
	},
	100
);
