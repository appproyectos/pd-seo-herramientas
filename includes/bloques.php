<?php
/**
 * Bloques de Elementor: leer la estructura de una página e insertar bloques nuevos
 * (por ejemplo, un formulario de presupuesto) antes o después de un elemento.
 *
 * Igual que el resto de operaciones: por defecto simula, comprueba la página antes
 * y después, y si algo falla vuelve sola a la versión anterior.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Tipos de elemento que se aceptan en un bloque nuevo. */
function pd_seo_el_tipos_validos() {
	return array( 'container', 'section', 'column', 'widget' );
}

/** Texto corto que identifica a un elemento (para la estructura). */
function pd_seo_el_etiqueta( $el ) {
	$s = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
	foreach ( array( 'title', 'editor', 'text', 'tab_title', 'form_id', '_title', '_element_id' ) as $k ) {
		if ( isset( $s[ $k ] ) && is_scalar( $s[ $k ] ) && '' !== (string) $s[ $k ] ) {
			return $k . ': ' . mb_substr( trim( wp_strip_all_tags( (string) $s[ $k ] ) ), 0, 70 );
		}
	}
	return '';
}

/** Estructura plana de una página: id, tipo, profundidad y etiqueta de cada elemento. */
function pd_seo_el_estructura( $elementos, $nivel = 0, &$out = array(), $max = 400 ) {
	foreach ( (array) $elementos as $el ) {
		if ( count( $out ) >= $max ) {
			break;
		}
		$out[] = array(
			'id'     => isset( $el['id'] ) ? $el['id'] : '',
			'tipo'   => isset( $el['elType'] ) ? $el['elType'] : '',
			'widget' => isset( $el['widgetType'] ) ? $el['widgetType'] : '',
			'nivel'  => $nivel,
			'texto'  => pd_seo_el_etiqueta( $el ),
		);
		if ( ! empty( $el['elements'] ) ) {
			pd_seo_el_estructura( $el['elements'], $nivel + 1, $out, $max );
		}
	}
	return $out;
}

/** Busca un elemento por id (en cualquier nivel) y devuelve una copia o null. */
function pd_seo_el_obtener( $elementos, $elid ) {
	foreach ( (array) $elementos as $el ) {
		if ( isset( $el['id'] ) && $el['id'] === $elid ) {
			return $el;
		}
		if ( ! empty( $el['elements'] ) ) {
			$r = pd_seo_el_obtener( $el['elements'], $elid );
			if ( null !== $r ) {
				return $r;
			}
		}
	}
	return null;
}

/** Todos los ids de un árbol (para no repetir). */
function pd_seo_el_ids( $elementos, &$ids = array() ) {
	foreach ( (array) $elementos as $el ) {
		if ( isset( $el['id'] ) ) {
			$ids[ $el['id'] ] = true;
		}
		if ( ! empty( $el['elements'] ) ) {
			pd_seo_el_ids( $el['elements'], $ids );
		}
	}
	return $ids;
}

/** Id nuevo de 7 caracteres hexadecimales, como los de Elementor, que no exista ya. */
function pd_seo_el_id_nuevo( &$usados ) {
	do {
		$id = substr( md5( wp_generate_password( 20, false ) . microtime() ), 0, 7 );
	} while ( isset( $usados[ $id ] ) );
	$usados[ $id ] = true;
	return $id;
}

/** Tipo del padre del elemento $ancla ('' = raíz) y si es interior, o null si no existe. */
function pd_seo_el_padre( $elementos, $ancla, $padre = '', $padre_inner = false ) {
	foreach ( (array) $elementos as $el ) {
		if ( isset( $el['id'] ) && $el['id'] === $ancla ) {
			return array( $padre, $padre_inner );
		}
		if ( ! empty( $el['elements'] ) ) {
			$r = pd_seo_el_padre( $el['elements'], $ancla, isset( $el['elType'] ) ? $el['elType'] : '', ! empty( $el['isInner'] ) );
			if ( null !== $r ) {
				return $r;
			}
		}
	}
	return null;
}

/** Hijos permitidos según el padre ('' = raíz de la página). */
function pd_seo_el_hijos_validos( $padre ) {
	$mapa = array(
		''          => array( 'container', 'section' ),
		'container' => array( 'container', 'widget' ),
		'section'   => array( 'column' ),
		'column'    => array( 'widget', 'section' ),
	);
	return isset( $mapa[ $padre ] ) ? $mapa[ $padre ] : array();
}

/** Ids nuevos para los elementos repetidos dentro de un widget (campos de formulario, listas…). */
function pd_seo_el_renovar_repetidores( $a ) {
	foreach ( $a as $k => $v ) {
		if ( is_array( $v ) ) {
			if ( isset( $v['_id'] ) ) {
				$v['_id'] = substr( md5( wp_generate_password( 20, false ) . microtime() ), 0, 7 );
			}
			$a[ $k ] = pd_seo_el_renovar_repetidores( $v );
		}
	}
	return $a;
}

/**
 * Valida un elemento nuevo y lo prepara: estructura correcta según el padre, ids nuevos,
 * isInner calculado y ajustes revisados (se rechaza el código peligroso, no se recorta).
 */
function pd_seo_el_preparar( $el, &$usados, $padre = '', $padre_inner = false, $nivel = 0, &$total = 0 ) {
	if ( ! is_array( $el ) || empty( $el['elType'] ) || ! is_string( $el['elType'] ) ) {
		return new WP_Error( 'pd_seo_bloque', 'Elemento no válido: falta elType.' );
	}
	$tipo = $el['elType'];
	if ( ! in_array( $tipo, pd_seo_el_hijos_validos( $padre ), true ) ) {
		return new WP_Error( 'pd_seo_bloque', sprintf( 'Un «%s» no puede ir dentro de «%s».', $tipo, '' === $padre ? 'la raíz de la página' : $padre ) );
	}
	if ( $nivel > 8 || ++$total > 150 ) {
		return new WP_Error( 'pd_seo_bloque', 'El bloque es demasiado grande (máximo 8 niveles y 150 elementos).' );
	}
	if ( 'widget' === $tipo ) {
		$w = isset( $el['widgetType'] ) ? $el['widgetType'] : '';
		if ( ! is_string( $w ) || ! preg_match( '/^[a-z0-9_\-]+$/', $w ) ) {
			return new WP_Error( 'pd_seo_bloque', 'Widget sin widgetType válido.' );
		}
		if ( 0 === strpos( $w, 'e-' ) || in_array( $w, array( 'html' ), true ) ) {
			return new WP_Error( 'pd_seo_bloque', 'El widget «' . $w . '» no se puede insertar con esta herramienta.' );
		}
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->widgets_manager ) && ! \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $w ) ) {
			return new WP_Error( 'pd_seo_bloque', 'El widget «' . $w . '» no existe en esta web.' );
		}
		if ( ! empty( $el['elements'] ) ) {
			return new WP_Error( 'pd_seo_bloque', 'Un widget no puede tener elementos dentro.' );
		}
	}
	$ajustes = isset( $el['settings'] ) && is_array( $el['settings'] ) ? pd_seo_el_limpiar_ajustes( $el['settings'] ) : array();
	if ( is_wp_error( $ajustes ) ) {
		return $ajustes;
	}
	$inner  = ( 'container' === $tipo && 'container' === $padre )
		|| ( 'section' === $tipo && 'column' === $padre )
		|| ( 'column' === $tipo && $padre_inner );
	$limpio = array(
		'id'       => pd_seo_el_id_nuevo( $usados ),
		'elType'   => $tipo,
		'settings' => pd_seo_el_renovar_repetidores( $ajustes ),
		'elements' => array(),
		'isInner'  => $inner,
	);
	if ( 'widget' === $tipo ) {
		$limpio['widgetType'] = $el['widgetType'];
	}
	foreach ( array_values( (array) ( isset( $el['elements'] ) ? $el['elements'] : array() ) ) as $hijo ) {
		$h = pd_seo_el_preparar( $hijo, $usados, $tipo, $inner, $nivel + 1, $total );
		if ( is_wp_error( $h ) ) {
			return $h;
		}
		$limpio['elements'][] = $h;
	}
	return $limpio;
}

/** Revisa los ajustes sin modificarlos: si hay código peligroso o claves raras, rechaza con error. */
function pd_seo_el_limpiar_ajustes( $ajustes, $ruta = '' ) {
	$out = array();
	foreach ( $ajustes as $k => $v ) {
		if ( is_string( $k ) && ! preg_match( '/^[A-Za-z0-9_\-\$]{1,80}$/', $k ) ) {
			return new WP_Error( 'pd_seo_bloque', 'Clave de ajuste no válida: ' . $ruta . $k );
		}
		if ( is_array( $v ) ) {
			$h = pd_seo_el_limpiar_ajustes( $v, $ruta . $k . '.' );
			if ( is_wp_error( $h ) ) {
				return $h;
			}
			$out[ $k ] = $h;
		} elseif ( is_string( $v ) ) {
			if ( preg_match( '#<\s*/?\s*(script|style|iframe|object|embed|applet|meta|link|base)\b|\bon[a-z]{3,}\s*=|(java|vb)script\s*:|data\s*:\s*text/html|expression\s*\(#i', $v )
				|| ( 'custom_attributes' === $k && preg_match( '/^\s*on/mi', $v ) ) ) {
				return new WP_Error( 'pd_seo_bloque', 'El ajuste ' . $ruta . $k . ' contiene código no permitido (script, iframe, eventos on…, javascript:).' );
			}
			$out[ $k ] = $v;
		} elseif ( is_scalar( $v ) || null === $v ) {
			$out[ $k ] = $v;
		}
	}
	return $out;
}

/** Inserta $nuevos antes o después del elemento $ancla, en cualquier nivel. Devuelve true si lo encontró. */
function pd_seo_el_insertar( &$elementos, $ancla, $nuevos, $posicion ) {
	$elementos = array_values( $elementos );
	foreach ( $elementos as $i => &$el ) {
		if ( isset( $el['id'] ) && $el['id'] === $ancla ) {
			$pos = 'antes' === $posicion ? $i : $i + 1;
			array_splice( $elementos, $pos, 0, $nuevos );
			return true;
		}
		if ( ! empty( $el['elements'] ) && pd_seo_el_insertar( $el['elements'], $ancla, $nuevos, $posicion ) ) {
			return true;
		}
	}
	unset( $el );
	return false;
}

/**
 * Inserta un bloque (uno o varios elementos de Elementor) antes o después de un elemento.
 *
 * @param int    $id       Página o plantilla.
 * @param string $ancla    Id del elemento de referencia (de pd-seo/elementor-estructura).
 * @param string $posicion antes | despues.
 * @param array  $bloque   Elemento o lista de elementos (elType, widgetType, settings, elements).
 * @param bool   $simular  true: solo valida y dice qué haría.
 */
function pd_seo_op_insertar_bloque( $id, $ancla, $posicion, $bloque, $simular = true ) {
	$p = pd_seo_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	$datos = pd_seo_elementor_datos( $p->ID );
	if ( ! is_array( $datos ) ) {
		return new WP_Error( 'pd_seo_no_elementor', 'Esta página no está hecha con Elementor.' );
	}
	$posicion = 'antes' === $posicion ? 'antes' : 'despues';
	$ancla    = (string) $ancla;
	$ctx = pd_seo_el_padre( $datos, $ancla );
	if ( null === $ctx ) {
		return new WP_Error( 'pd_seo_ancla', 'No existe el elemento de referencia ' . $ancla . ' en esta página.' );
	}
	if ( is_string( $bloque ) ) {
		$bloque = json_decode( $bloque, true );
	}
	if ( ! is_array( $bloque ) || ! $bloque ) {
		return new WP_Error( 'pd_seo_bloque', 'El bloque está vacío o no es JSON válido.' );
	}
	$lista  = isset( $bloque['elType'] ) ? array( $bloque ) : array_values( $bloque );
	$usados = pd_seo_el_ids( $datos );
	$nuevos = array();
	$total  = 0;
	foreach ( $lista as $el ) {
		$n = pd_seo_el_preparar( $el, $usados, $ctx[0], $ctx[1], 0, $total );
		if ( is_wp_error( $n ) ) {
			return $n;
		}
		$nuevos[] = $n;
	}
	$nuevo_arbol = $datos;
	if ( ! pd_seo_el_insertar( $nuevo_arbol, $ancla, $nuevos, $posicion ) ) {
		return new WP_Error( 'pd_seo_ancla', 'No se ha podido insertar junto a ' . $ancla . '.' );
	}

	$res = array(
		'id'        => $p->ID,
		'titulo'    => $p->post_title,
		'ancla'     => $ancla,
		'posicion'  => $posicion,
		'dentro_de' => '' === $ctx[0] ? 'raíz' : $ctx[0],
		'elementos' => pd_seo_el_estructura( $nuevos ),
		'nota'      => 'Los ids son provisionales; al aplicar se generan otros.',
	);
	if ( $simular ) {
		return array_merge( $res, array( 'aplicado' => false, 'simulado' => true ) );
	}
	$url = pd_seo_url_publica( $p->ID );
	$r   = pd_seo_transaccion(
		array(
			'accion'  => 'insertar-bloque',
			'detalle' => $p->post_title . ': bloque ' . $posicion . ' de ' . $ancla . ' (' . count( $nuevos ) . ' elemento/s)',
			'objetos' => array( array( 'tipo' => 'post', 'id' => $p->ID ) ),
			'urls'    => array( $url ),
			'aplicar'   => function () use ( $p, $nuevo_arbol, $nuevos ) {
				$ok = pd_seo_elementor_guardar_documento( $p->ID, $nuevo_arbol );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
				$g = pd_seo_elementor_datos( $p->ID );
				foreach ( $nuevos as $n ) {
					if ( ! is_array( $g ) || null === pd_seo_el_obtener( $g, $n['id'] ) ) {
						return new WP_Error( 'pd_seo_elementor', 'Elementor ha descartado el elemento ' . $n['id'] . ' al guardar.' );
					}
				}
				return true;
			},
			'verificar' => function () use ( $url, $nuevos ) {
				if ( '' === $url ) {
					return '';
				}
				$c = pd_seo_comprobar( $url );
				foreach ( $nuevos as $n ) {
					if ( false === strpos( isset( $c['cuerpo'] ) ? $c['cuerpo'] : '', 'data-id="' . $n['id'] . '"' ) ) {
						return 'el bloque nuevo (' . $n['id'] . ') no aparece en la página';
					}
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
		$id = array( 'type' => 'integer', 'description' => 'ID de la página, entrada o plantilla.' );

		pd_seo_registrar(
			'elementor-estructura',
			'Ver la estructura de Elementor',
			'Lista los elementos de una página de Elementor en orden (id, tipo, widget, nivel y un texto para reconocerlo). Sirve para elegir dónde insertar un bloque.',
			array( 'id' => $id ),
			array( 'id' ),
			function ( $in ) {
				$d = pd_seo_elementor_datos( (int) $in['id'] );
				return is_array( $d ) ? pd_seo_el_estructura( $d ) : new WP_Error( 'pd_seo_no_elementor', 'Esta página no está hecha con Elementor.' );
			},
			true
		);

		pd_seo_registrar(
			'elementor-elemento',
			'Ver un elemento de Elementor completo',
			'Devuelve el JSON completo de un elemento (ajustes e hijos), por ejemplo para copiar la configuración de un formulario existente.',
			array( 'id' => $id, 'elemento' => array( 'type' => 'string' ) ),
			array( 'id', 'elemento' ),
			function ( $in ) {
				$d  = pd_seo_elementor_datos( (int) $in['id'] );
				$el = is_array( $d ) ? pd_seo_el_obtener( $d, (string) $in['elemento'] ) : null;
				return null === $el ? new WP_Error( 'pd_seo_no_existe', 'No existe ese elemento.' ) : $el;
			},
			true
		);

		pd_seo_registrar(
			'insertar-bloque',
			'Insertar un bloque de Elementor',
			'Inserta uno o varios elementos de Elementor (JSON con elType, widgetType, settings y elements) antes o después de un elemento de la página. Los ids se generan nuevos y los textos se limpian. Por defecto simula. Comprueba la página antes y después y se deshace solo si algo falla.',
			array(
				'id'       => $id,
				'ancla'    => array( 'type' => 'string', 'description' => 'Id del elemento de referencia.' ),
				'posicion' => array( 'type' => 'string', 'enum' => array( 'antes', 'despues' ), 'default' => 'despues' ),
				'bloque'   => array( 'type' => array( 'object', 'array', 'string' ), 'description' => 'Elemento o lista de elementos de Elementor (objeto, lista o texto JSON).' ),
				'simular'  => array( 'type' => 'boolean', 'default' => true ),
			),
			array( 'id', 'ancla', 'bloque' ),
			function ( $in ) {
				return pd_seo_op_insertar_bloque(
					(int) $in['id'],
					(string) $in['ancla'],
					isset( $in['posicion'] ) ? $in['posicion'] : 'despues',
					$in['bloque'],
					! isset( $in['simular'] ) || ! empty( $in['simular'] )
				);
			},
			false,
			false
		);
	},
	20
);
