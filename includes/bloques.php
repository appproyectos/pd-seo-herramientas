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

/**
 * Widgets que se pueden insertar (lista cerrada). Nada que ejecute código, shortcodes,
 * HTML libre ni formularios que envíen datos a destinos configurables.
 */
function pd_seo_el_widgets_permitidos() {
	return (array) apply_filters( 'pd_seo_widgets_permitidos', array( 'heading', 'text-editor', 'image', 'button', 'icon-list', 'divider', 'spacer', 'icon', 'icon-box', 'image-box', 'fluent-form-widget' ) );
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
		if ( ! in_array( $w, pd_seo_el_widgets_permitidos(), true ) ) {
			return new WP_Error( 'pd_seo_bloque', 'El widget «' . $w . '» no se puede insertar con esta herramienta. Permitidos: ' . implode( ', ', pd_seo_el_widgets_permitidos() ) . '.' );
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
		// Los enlaces de Elementor siempre llevan custom_attributes; se admite solo vacío.
		if ( 'custom_attributes' === $k && is_string( $v ) && '' === trim( $v ) ) {
			$out[ $k ] = '';
			continue;
		}
		if ( is_string( $k ) && ( in_array( $k, array( 'custom_css', 'custom_attributes', '_attributes', '__dynamic__', 'shortcode', 'html' ), true ) || preg_match( '/email|api_?key|webhook|secret|token|password|submit_actions/i', $k ) ) ) {
			return new WP_Error( 'pd_seo_bloque', 'El ajuste ' . $ruta . $k . ' no se puede poner con esta herramienta (CSS propio, atributos, código o destinos de envío).' );
		}
		if ( is_array( $v ) ) {
			$h = pd_seo_el_limpiar_ajustes( $v, $ruta . $k . '.' );
			if ( is_wp_error( $h ) ) {
				return $h;
			}
			$out[ $k ] = $h;
		} elseif ( is_string( $v ) ) {
			// Se compara también con las entidades HTML decodificadas, para no dejar pasar variantes codificadas.
			$plano = html_entity_decode( rawurldecode( $v ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			// Elementor ejecuta los shortcodes escritos en los textos: no se admiten.
			if ( function_exists( 'get_shortcode_regex' ) && false !== strpos( $plano, '[' ) && preg_match( '/' . get_shortcode_regex() . '/', $plano ) ) {
				return new WP_Error( 'pd_seo_bloque', 'El ajuste ' . $ruta . $k . ' contiene un shortcode. No se pueden insertar con esta herramienta.' );
			}
			if ( preg_match( '#<\s*/?\s*(script|style|iframe|object|embed|applet|meta|link|base)\b|\bon[a-z]{3,}\s*=|(java|vb)script\s*:|data\s*:\s*text/html|expression\s*\(#i', $plano )
				|| ( 'custom_attributes' === $k && preg_match( '/^\s*on/mi', $v ) ) ) {
				return new WP_Error( 'pd_seo_bloque', 'El ajuste ' . $ruta . $k . ' contiene código no permitido (script, iframe, eventos on…, javascript:).' );
			}
			// El HTML se normaliza con las reglas de las entradas de WordPress (no se rechaza por detalles de formato).
			$out[ $k ] = false !== strpos( $v, '<' ) ? wp_kses_post( $v ) : $v;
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
	$bloqueo = pd_seo_editando( $p->ID );
	if ( $bloqueo ) {
		return new WP_Error( 'pd_seo_bloqueada', 'La página está abierta en el editor' . ( $bloqueo['nombre'] ? ' (' . $bloqueo['nombre'] . ')' : '' ) . '. Ciérrala antes de cambiarla desde aquí, o espera un par de minutos.' );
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
				// Se guarda igual que al sustituir textos (solo _elementor_data): el guardado
				// completo de Elementor dispara procesos que bloquean el servidor unos segundos.
				pd_seo_elementor_guardar( $p->ID, $nuevo_arbol );
				$g = pd_seo_elementor_datos( $p->ID );
				foreach ( $nuevos as $n ) {
					if ( ! is_array( $g ) || null === pd_seo_el_obtener( $g, $n['id'] ) ) {
						return new WP_Error( 'pd_seo_elementor', 'Elementor ha descartado el elemento ' . $n['id'] . ' al guardar.' );
					}
				}
				return true;
			},
			'verificar' => function ( $tx ) use ( $url, $nuevos ) {
				if ( '' === $url ) {
					return '';
				}
				$cuerpo = pd_seo_cuerpo_comprobado( $tx, $url );
				foreach ( $nuevos as $n ) {
					if ( false === strpos( $cuerpo, 'data-id="' . $n['id'] . '"' ) ) {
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

/* -------------------------------------------------------------------------
 * Ajustes de diseño de elementos existentes (lista cerrada)
 * ---------------------------------------------------------------------- */

/**
 * Claves de diseño permitidas y la forma de su valor. Solo maquetación: nunca textos, enlaces ni código.
 * escalar = número o selección; medida = unit/size/sizes; espacios = top/right/bottom/left/unit/isLinked;
 * dimension = width/height; huecos = column/row/unit/isLinked.
 */
function pd_seo_el_tipo_diseno( $k ) {
	static $tipos = null;
	if ( null === $tipos ) {
		$tipos = array(
			'escalar'   => 'columns|aspect_ratio|gallery_layout|thumbnail_image_size|image_size|object-fit|object_fit|align|image_spacing|slides_to_show|slides_to_scroll|flex_direction|flex_wrap|content_width|order_by|lazyload|typography_typography|flex_justify_content|flex_align_items|_flex_size|_element_width',
			'medida'    => 'gap|ideal_row_height|width|height|max_width|min_height|image_spacing_custom|typography_font_size|typography_line_height|boxed_width|_element_custom_width|space',
			'espacios'  => '_padding|_margin|padding|margin',
			'dimension' => 'image_custom_dimension|thumbnail_image_custom_dimension',
			'huecos'    => 'flex_gap',
		);
	}
	foreach ( $tipos as $tipo => $claves ) {
		if ( preg_match( '/^(' . $claves . ')(_widescreen|_laptop|_tablet_extra|_tablet|_mobile_extra|_mobile)?$/', $k ) ) {
			return $tipo;
		}
	}
	return '';
}

function pd_seo_el_clave_diseno( $k ) {
	return '' !== pd_seo_el_tipo_diseno( $k );
}

/**
 * ¿Hay alguien con la página abierta en el editor? Lee _edit_lock directamente
 * (wp_check_post_lock no se carga en REST/MCP y no avisa si el bloqueo es del propio usuario).
 */
function pd_seo_editando( $id ) {
	$lock = (string) get_post_meta( $id, '_edit_lock', true );
	if ( '' === $lock ) {
		return false;
	}
	$partes = explode( ':', $lock );
	$tiempo = (int) $partes[0];
	$user   = isset( $partes[1] ) ? (int) $partes[1] : 0;
	if ( $tiempo && $tiempo > time() - (int) apply_filters( 'wp_check_post_lock_window', 150 ) ) {
		$u = $user ? get_userdata( $user ) : null;
		return array( 'usuario' => $user, 'nombre' => $u ? $u->display_name : '' );
	}
	return false;
}

/** Escalar seguro: número, booleano o texto corto sin símbolos. */
function pd_seo_el_escalar_seguro( $v ) {
	if ( is_bool( $v ) || is_int( $v ) || is_float( $v ) ) {
		return true;
	}
	return is_string( $v ) && strlen( $v ) <= 40 && (bool) preg_match( '/^[A-Za-z0-9_\-\.:%# ]*$/', $v );
}

/** Número o texto numérico (o vacío). */
function pd_seo_el_numerico( $v ) {
	return is_int( $v ) || is_float( $v ) || ( is_string( $v ) && (bool) preg_match( '/^-?(\d+\.?\d*|\.\d+)?$/', $v ) );
}

/** Valida la forma del valor según el tipo de la clave. null = volver al valor por defecto. */
function pd_seo_el_valor_diseno( $v, $k = '' ) {
	if ( null === $v ) {
		return true;
	}
	$tipo = '' === $k ? 'escalar' : pd_seo_el_tipo_diseno( $k );
	$unidades = array( 'px', '%', 'em', 'rem', 'vw', 'vh', 'custom', '' );
	$forma    = array(
		'medida'    => array( 'unit', 'size', 'sizes' ),
		'espacios'  => array( 'unit', 'top', 'right', 'bottom', 'left', 'isLinked' ),
		'dimension' => array( 'width', 'height' ),
		'huecos'    => array( 'unit', 'column', 'row', 'isLinked', 'size' ),
	);
	if ( 'escalar' === $tipo ) {
		return pd_seo_el_escalar_seguro( $v );
	}
	if ( ! isset( $forma[ $tipo ] ) || ! is_array( $v ) || ! $v ) {
		return false;
	}
	foreach ( $v as $kk => $vv ) {
		if ( ! in_array( $kk, $forma[ $tipo ], true ) ) {
			return false;
		}
		if ( 'sizes' === $kk ) {
			if ( ! is_array( $vv ) || $vv ) {
				return false;
			}
		} elseif ( 'unit' === $kk ) {
			if ( ! in_array( $vv, $unidades, true ) ) {
				return false;
			}
		} elseif ( 'isLinked' === $kk ) {
			if ( ! is_bool( $vv ) ) {
				return false;
			}
		} elseif ( ! pd_seo_el_numerico( $vv ) ) {
			return false;
		}
	}
	return true;
}

/** Aplica $ajustes a los elementos indicados. Devuelve el número de elementos cambiados. */
function pd_seo_el_aplicar_ajustes( &$elementos, $ids, $ajustes, &$antes ) {
	$n = 0;
	foreach ( $elementos as &$el ) {
		if ( isset( $el['id'] ) && in_array( $el['id'], $ids, true ) ) {
			$prev = array();
			if ( ! isset( $el['settings'] ) || ! is_array( $el['settings'] ) ) {
				$el['settings'] = array();
			}
			foreach ( $ajustes as $k => $v ) {
				$prev[ $k ] = array_key_exists( $k, $el['settings'] ) ? $el['settings'][ $k ] : null;
				if ( null === $v ) {
					unset( $el['settings'][ $k ] );
				} else {
					$el['settings'][ $k ] = $v;
				}
			}
			$antes[ $el['id'] ] = array( 'widget' => isset( $el['widgetType'] ) ? $el['widgetType'] : $el['elType'], 'antes' => $prev );
			$n++;
		}
		if ( ! empty( $el['elements'] ) ) {
			$n += pd_seo_el_aplicar_ajustes( $el['elements'], $ids, $ajustes, $antes );
		}
	}
	unset( $el );
	return $n;
}

function pd_seo_op_ajustar_elementos( $id, $elementos, $ajustes, $simular = true ) {
	$p = pd_seo_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	$datos = pd_seo_elementor_datos( $p->ID );
	if ( ! is_array( $datos ) ) {
		return new WP_Error( 'pd_seo_no_elementor', 'Esta página no está hecha con Elementor.' );
	}
	$bloqueo = pd_seo_editando( $p->ID );
	if ( $bloqueo ) {
		return new WP_Error( 'pd_seo_bloqueada', 'La página está abierta en el editor' . ( $bloqueo['nombre'] ? ' (' . $bloqueo['nombre'] . ')' : '' ) . '. Ciérrala antes de cambiarla desde aquí, o espera un par de minutos.' );
	}
	if ( is_string( $ajustes ) ) {
		$ajustes = json_decode( $ajustes, true );
	}
	$ids = array_values( array_unique( array_map( 'strval', (array) $elementos ) ) );
	if ( ! $ids || count( $ids ) > 60 ) {
		return new WP_Error( 'pd_seo_ajustes', 'Indica entre 1 y 60 elementos.' );
	}
	if ( ! is_array( $ajustes ) || ! $ajustes || count( $ajustes ) > 20 ) {
		return new WP_Error( 'pd_seo_ajustes', 'Indica entre 1 y 20 ajustes.' );
	}
	foreach ( $ajustes as $k => $v ) {
		if ( ! is_string( $k ) || ! pd_seo_el_clave_diseno( $k ) ) {
			return new WP_Error( 'pd_seo_ajustes', 'Ajuste no permitido: ' . $k . '. Solo se pueden cambiar ajustes de diseño (columnas, tamaños, espacios…).' );
		}
		if ( ! pd_seo_el_valor_diseno( $v, $k ) ) {
			return new WP_Error( 'pd_seo_ajustes', 'Valor no válido para ' . $k . '.' );
		}
	}
	foreach ( $ids as $e ) {
		if ( null === pd_seo_el_obtener( $datos, $e ) ) {
			return new WP_Error( 'pd_seo_no_existe', 'No existe el elemento ' . $e . ' en esta página.' );
		}
	}
	$nuevo = $datos;
	$antes = array();
	$n     = pd_seo_el_aplicar_ajustes( $nuevo, $ids, $ajustes, $antes );
	$res   = array( 'id' => $p->ID, 'titulo' => $p->post_title, 'elementos' => $n, 'ajustes' => $ajustes, 'valores_anteriores' => $antes );
	if ( $simular ) {
		return array_merge( $res, array( 'aplicado' => false, 'simulado' => true ) );
	}
	$url = pd_seo_url_publica( $p->ID );
	$r   = pd_seo_transaccion(
		array(
			'accion'  => 'ajustar-elementos',
			'detalle' => $p->post_title . ': ' . implode( ', ', array_keys( $ajustes ) ) . ' en ' . $n . ' elemento/s',
			'objetos' => array( array( 'tipo' => 'post', 'id' => $p->ID ) ),
			'urls'    => array( $url ),
			'aplicar' => function () use ( $p, $nuevo ) {
				pd_seo_elementor_guardar( $p->ID, $nuevo );
				return is_array( pd_seo_elementor_datos( $p->ID ) ) ? true : new WP_Error( 'pd_seo_elementor', 'Los datos de Elementor no se han guardado bien.' );
			},
			'verificar' => function ( $tx ) use ( $url, $ids ) {
				if ( '' === $url ) {
					return '';
				}
				$cuerpo = pd_seo_cuerpo_comprobado( $tx, $url );
				foreach ( $ids as $e ) {
					if ( false === strpos( $cuerpo, 'data-id="' . $e . '"' ) ) {
						return 'el elemento ' . $e . ' ha dejado de aparecer en la página';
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
				$p = pd_seo_post( (int) $in['id'] );
				if ( is_wp_error( $p ) ) {
					return $p;
				}
				$d = pd_seo_elementor_datos( $p->ID );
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
				$p = pd_seo_post( (int) $in['id'] );
				if ( is_wp_error( $p ) ) {
					return $p;
				}
				$d  = pd_seo_elementor_datos( $p->ID );
				$el = is_array( $d ) ? pd_seo_el_obtener( $d, (string) $in['elemento'] ) : null;
				return null === $el ? new WP_Error( 'pd_seo_no_existe', 'No existe ese elemento.' ) : pd_seo_ocultar_sensibles( $el );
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
		pd_seo_registrar(
			'ajustar-elementos',
			'Cambiar ajustes de diseño de elementos de Elementor',
			'Cambia ajustes de diseño (columnas, tamaño de imagen, alto, espacios, por dispositivo con _tablet/_mobile) de uno o varios elementos existentes. No permite tocar textos, enlaces ni código. null devuelve un ajuste a su valor por defecto. Por defecto simula y devuelve los valores anteriores. Comprueba la página y se deshace solo si algo falla.',
			array(
				'id'        => $id,
				'elementos' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Ids de los elementos.' ),
				'ajustes'   => array( 'type' => array( 'object', 'string' ), 'description' => 'Objeto clave => valor.' ),
				'simular'   => array( 'type' => 'boolean', 'default' => true ),
			),
			array( 'id', 'elementos', 'ajustes' ),
			function ( $in ) {
				return pd_seo_op_ajustar_elementos( (int) $in['id'], (array) $in['elementos'], $in['ajustes'], ! isset( $in['simular'] ) || ! empty( $in['simular'] ) );
			},
			false,
			true
		);
	},
	20
);
