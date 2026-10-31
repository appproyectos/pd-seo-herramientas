<?php
/**
 * Datos estructurados (schema) que completan los de Rank Math:
 *
 * 1. En las páginas, Rank Math solo pone las migas de pan si su tipo de schema por
 *    defecto es «Ninguno». Aquí se activan las entidades globales (organización,
 *    web y página) en todas las páginas públicas, como ya hace en la portada y entradas.
 * 2. Servicio (Service) y preguntas frecuentes (FAQPage) por página, guardados con la
 *    ability «schema-pagina». Las preguntas solo se aceptan si están escritas en la página:
 *    el schema nunca describe algo que el visitante no ve (política de Google).
 *
 * Se puede desactivar con: add_filter( 'pd_seo_schema_activo', '__return_false' );
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'PD_SEO_SCHEMA_META' ) ) {
	define( 'PD_SEO_SCHEMA_META', '_pd_seo_schema' );
}

/** ¿Se añaden entidades en esta petición? */
function pd_seo_schema_activo() {
	return (bool) apply_filters( 'pd_seo_schema_activo', true );
}

// 1. Organización, web y página también en las páginas (no solo en la portada y las entradas).
add_filter(
	'rank_math/schema/add_global_entities',
	function ( $puede ) {
		if ( ! $puede && pd_seo_schema_activo() && is_singular() ) {
			$p = get_queried_object();
			if ( $p instanceof WP_Post && 'publish' === $p->post_status && '' === (string) $p->post_password ) {
				$tipo = get_post_type_object( $p->post_type );
				return $tipo && $tipo->public;
			}
		}
		return $puede;
	}
);

// 2. Servicio y preguntas frecuentes de la página.
add_filter(
	'rank_math/json_ld',
	function ( $data, $jsonld = null ) {
		if ( ! pd_seo_schema_activo() || ! is_singular() ) {
			return $data;
		}
		$p = get_queried_object();
		if ( ! $p instanceof WP_Post || '' !== (string) $p->post_password ) {
			return $data;
		}
		$s = get_post_meta( $p->ID, PD_SEO_SCHEMA_META, true );
		if ( ! is_array( $s ) ) {
			return $data;
		}
		// La misma URL que usa Rank Math para #webpage (su canónica), no el enlace permanente.
		$url = '';
		if ( is_object( $jsonld ) && ! empty( $jsonld->parts['canonical'] ) ) {
			$url = $jsonld->parts['canonical'];
		} elseif ( class_exists( '\RankMath\Paper\Paper' ) ) {
			$url = \RankMath\Paper\Paper::get()->get_canonical();
		}
		if ( ! $url ) {
			$url = get_permalink( $p );
		}
		if ( ! $url ) {
			return $data;
		}
		// ¿Hay ya preguntas frecuentes marcadas (bloque FAQ de Rank Math, schema FAQ)? Entonces no se duplican.
		$ya_faq = false !== strpos( wp_json_encode( $data ), 'FAQPage' );
		// La organización (o persona) que publica, con el @id que use Rank Math.
		$editor = isset( $data['publisher']['@id'] ) ? $data['publisher']['@id'] : '';
		// En entradas con artículo (u otro schema principal), el servicio no se declara entidad principal.
		$principal = isset( $data['richSnippet'] ) || (bool) array_filter( array_keys( $data ), function ( $k ) { return 0 === strpos( (string) $k, 'schema-' ); } );
		foreach ( pd_seo_schema_entidades( $s, $url, $editor, ! $principal ) as $clave => $entidad ) {
			if ( 'pdSeoFAQ' === $clave && $ya_faq ) {
				continue;
			}
			$data[ $clave ] = $entidad;
		}
		return $data;
	},
	98,
	2
);

/** Convierte los datos guardados en entidades schema.org. */
function pd_seo_schema_entidades( $s, $url, $editor = '', $principal = true ) {
	$out = array();
	if ( ! empty( $s['servicio']['nombre'] ) ) {
		$sv  = $s['servicio'];
		$ent = array(
			'@type' => 'Service',
			'@id'   => $url . '#servicio',
			'name'  => $sv['nombre'],
			'url'   => $url,
		);
		if ( '' !== $editor ) {
			$ent['provider'] = array( '@id' => $editor );
		}
		if ( $principal ) {
			$ent['mainEntityOfPage'] = array( '@id' => $url . '#webpage' );
		}
		if ( ! empty( $sv['tipo'] ) ) {
			$ent['serviceType'] = $sv['tipo'];
		}
		if ( ! empty( $sv['descripcion'] ) ) {
			$ent['description'] = $sv['descripcion'];
		}
		if ( ! empty( $sv['zonas'] ) ) {
			$ent['areaServed'] = array_map(
				function ( $z ) {
					return array( '@type' => 'AdministrativeArea', 'name' => $z );
				},
				$sv['zonas']
			);
		}
		$out['pdSeoService'] = $ent;
	}
	if ( ! empty( $s['faq'] ) ) {
		$preguntas = array();
		foreach ( $s['faq'] as $f ) {
			$preguntas[] = array(
				'@type'          => 'Question',
				'name'           => $f['p'],
				'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $f['r'] ),
			);
		}
		$out['pdSeoFAQ'] = array(
			'@type'      => 'FAQPage',
			'@id'        => $url . '#faq',
			'isPartOf'   => array( '@id' => $url . '#webpage' ),
			'mainEntity' => $preguntas,
		);
	}
	return $out;
}

/** Texto visible de una página (Elementor o contenido), sin etiquetas y con espacios normalizados. */
function pd_seo_texto_visible( $p ) {
	$datos = pd_seo_elementor_datos( $p->ID );
	// En páginas de Elementor el contenido clásico puede estar desfasado: solo cuenta lo de Elementor.
	$partes = $datos ? array( $p->post_title ) : array( $p->post_title, $p->post_content );
	if ( $datos ) {
		$t = array();
		pd_seo_elementor_textos_completos( $datos, $t );
		$partes = array_merge( $partes, $t );
	}
	return pd_seo_normalizar_texto( implode( ' ', $partes ) );
}

/** Todos los textos de Elementor sin recortar (solo claves de texto). */
function pd_seo_elementor_textos_completos( $nodo, &$out ) {
	if ( ! is_array( $nodo ) ) {
		return;
	}
	// Elementos ocultos en todos los dispositivos: no se ven, no cuentan.
	if ( isset( $nodo['settings'] ) && is_array( $nodo['settings'] ) ) {
		$st = $nodo['settings'];
		if ( ! empty( $st['hide_desktop'] ) && ! empty( $st['hide_tablet'] ) && ! empty( $st['hide_mobile'] ) ) {
			return;
		}
	}
	foreach ( $nodo as $k => $v ) {
		if ( is_array( $v ) ) {
			pd_seo_elementor_textos_completos( $v, $out );
		} elseif ( is_string( $v ) && is_string( $k ) && in_array( $k, array( 'title', 'editor', 'text', 'description_text', 'title_text', 'tab_title', 'tab_content', 'item_title', 'item_content' ), true ) ) {
			$out[] = $v;
		}
	}
}

function pd_seo_normalizar_texto( $t ) {
	// Los cierres de párrafo, saltos y bloques separan palabras.
	$t = preg_replace( '/<(br|\/p|\/li|\/h[1-6]|\/div|\/td)[^>]*>/i', ' ', (string) $t );
	$t = html_entity_decode( wp_strip_all_tags( $t ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$t = str_replace( array( "\xC2\xA0", "\xE2\x80\x8B", '“', '”', '„', '«', '»', '‘', '’' ), array( ' ', '', '"', '"', '"', '"', '"', "'", "'" ), $t );
	return trim( preg_replace( '/\s+/u', ' ', mb_strtolower( $t ) ) );
}

/** Limpia y valida los datos de schema de una página. Devuelve array o WP_Error. */
function pd_seo_schema_validar( $p, $servicio, $faq ) {
	$limpio = array();
	if ( is_array( $servicio ) && ! empty( $servicio['nombre'] ) ) {
		$zonas = array();
		foreach ( array_slice( (array) ( isset( $servicio['zonas'] ) ? $servicio['zonas'] : array() ), 0, 10 ) as $z ) {
			$z = sanitize_text_field( $z );
			if ( '' !== $z ) {
				$zonas[] = $z;
			}
		}
		$limpio['servicio'] = array(
			'nombre'      => sanitize_text_field( $servicio['nombre'] ),
			'tipo'        => isset( $servicio['tipo'] ) ? sanitize_text_field( $servicio['tipo'] ) : '',
			'descripcion' => isset( $servicio['descripcion'] ) ? sanitize_text_field( $servicio['descripcion'] ) : '',
			'zonas'       => $zonas,
		);
	}
	if ( is_array( $faq ) && $faq ) {
		if ( count( $faq ) > 20 ) {
			return new WP_Error( 'pd_seo_schema', 'Máximo 20 preguntas por página.' );
		}
		$raw = (string) get_post_meta( $p->ID, '_elementor_data', true );
		if ( function_exists( 'has_block' ) && has_block( 'rank-math/faq-block', $p ) ) {
			return new WP_Error( 'pd_seo_schema_faq_bloque', 'Esta página ya tiene el bloque de preguntas frecuentes de Rank Math, que pone su propio schema: no se duplica.' );
		}
		if ( preg_match( '/"faq_schema"\s*:\s*"yes"/', $raw ) ) {
			return new WP_Error( 'pd_seo_schema_faq_elementor', 'Esta página ya marca sus preguntas frecuentes desde un acordeón de Elementor: no se duplican.' );
		}
		$visible = pd_seo_texto_visible( $p );
		$lista   = array();
		foreach ( $faq as $i => $f ) {
			$q = isset( $f['p'] ) ? sanitize_text_field( $f['p'] ) : '';
			$r = isset( $f['r'] ) ? sanitize_textarea_field( wp_strip_all_tags( $f['r'] ) ) : '';
			if ( '' === $q || '' === $r ) {
				return new WP_Error( 'pd_seo_schema', 'La pregunta ' . ( $i + 1 ) . ' está incompleta (falta p o r).' );
			}
			// Pregunta y respuesta tienen que verse en la página (la respuesta, al menos su principio).
			if ( false === strpos( $visible, pd_seo_normalizar_texto( $q ) ) ) {
				return new WP_Error( 'pd_seo_schema_no_visible', 'La pregunta «' . $q . '» no está escrita en la página. El schema solo puede describir lo que se ve.' );
			}
			if ( false === strpos( $visible, pd_seo_normalizar_texto( $r ) ) ) {
				return new WP_Error( 'pd_seo_schema_no_visible', 'La respuesta a «' . $q . '» no coincide exactamente con el texto de la página (tiene que estar escrita entera).' );
			}
			$lista[] = array( 'p' => $q, 'r' => $r );
		}
		$limpio['faq'] = $lista;
	}
	return $limpio;
}

/** Guarda (o borra, con datos vacíos) el schema de una página, con transacción y comprobación. */
function pd_seo_op_schema( $id, $servicio, $faq, $simular = true ) {
	$p = pd_seo_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	$nuevo = pd_seo_schema_validar( $p, $servicio, $faq );
	if ( is_wp_error( $nuevo ) ) {
		return $nuevo;
	}
	$url   = pd_seo_url_publica( $p->ID );
	$res   = array( 'id' => $p->ID, 'titulo' => $p->post_title, 'schema' => $nuevo, 'vista_previa' => $url ? array_values( pd_seo_schema_entidades( $nuevo, $url ) ) : array() );
	if ( $simular ) {
		return array_merge( $res, array( 'aplicado' => false, 'simulado' => true ) );
	}
	$r = pd_seo_transaccion(
		array(
			'accion'    => 'schema-pagina',
			'detalle'   => $p->post_title . ': ' . ( isset( $nuevo['servicio'] ) ? 'servicio' : '' ) . ( isset( $nuevo['faq'] ) ? ' + ' . count( $nuevo['faq'] ) . ' preguntas' : '' ),
			'objetos'   => array( array( 'tipo' => 'post', 'id' => $p->ID ) ),
			'urls'      => array( $url ),
			'aplicar'   => function () use ( $p, $nuevo ) {
				if ( $nuevo ) {
					update_post_meta( $p->ID, PD_SEO_SCHEMA_META, wp_slash( $nuevo ) );
				} else {
					delete_post_meta( $p->ID, PD_SEO_SCHEMA_META );
				}
				return true;
			},
			'verificar' => function ( $tx ) use ( $url, $nuevo ) {
				if ( '' === $url ) {
					return '';
				}
				$cuerpo = pd_seo_cuerpo_comprobado( $tx, $url );
				if ( isset( $nuevo['servicio'] ) && false === strpos( $cuerpo, '"@type":"Service"' ) ) {
					return 'el schema de servicio no aparece en la página';
				}
				if ( isset( $nuevo['faq'] ) && ! preg_match( '/"@type":(?:"FAQPage"|\[[^\]]*"FAQPage")/', $cuerpo ) ) {
					return 'el schema de preguntas frecuentes no aparece en la página';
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

add_action(
	'wp_abilities_api_init',
	function () {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'pd_seo_registrar' ) ) {
			return;
		}
		pd_seo_registrar(
			'schema-pagina',
			'Poner el schema de servicio y preguntas frecuentes de una página',
			'Guarda el schema Service (nombre, tipo, descripción, zonas) y FAQPage (preguntas y respuestas) de una página; se añade al de Rank Math. Las preguntas y respuestas tienen que estar escritas enteras en la página. Sustituye todo lo anterior de esa página: envía siempre servicio y faq juntos. Con los dos vacíos lo quita. Por defecto simula y devuelve la vista previa. Comprueba la página y se deshace solo si algo falla.',
			array(
				'id'       => array( 'type' => 'integer' ),
				'servicio' => array(
					'type'       => 'object',
					'properties' => array(
						'nombre'      => array( 'type' => 'string' ),
						'tipo'        => array( 'type' => 'string' ),
						'descripcion' => array( 'type' => 'string' ),
						'zonas'       => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					),
				),
				'faq'      => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object', 'properties' => array( 'p' => array( 'type' => 'string' ), 'r' => array( 'type' => 'string' ) ) ),
				),
				'simular'  => array( 'type' => 'boolean', 'default' => true ),
			),
			array( 'id' ),
			function ( $in ) {
				return pd_seo_op_schema(
					(int) $in['id'],
					isset( $in['servicio'] ) ? $in['servicio'] : array(),
					isset( $in['faq'] ) ? $in['faq'] : array(),
					! isset( $in['simular'] ) || ! empty( $in['simular'] )
				);
			},
			false,
			true
		);
	},
	20
);
