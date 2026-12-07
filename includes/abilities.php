<?php
/**
 * Funciones (abilities) para el MCP de WordPress. Categoría «pd-seo».
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'wp_abilities_api_categories_init',
	function () {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				'pd-seo',
				array(
					'label'       => 'PD SEO Herramientas',
					'description' => 'Revisión y corrección del SEO página a página, con comprobación antes y después de cada cambio y reversión automática.',
				)
			);
		}
	}
);

/** Registra una función con los valores comunes. */
function pd_seo_registrar( $nombre, $label, $descripcion, $propiedades, $requeridos, $callback, $lectura, $idempotente = true ) {
	$schema = array( 'type' => 'object', 'properties' => $propiedades ? $propiedades : new stdClass() );
	if ( $requeridos ) {
		$schema['required'] = $requeridos;
	}
	wp_register_ability(
		'pd-seo/' . $nombre,
		array(
			'label'               => $label,
			'description'         => $descripcion,
			'category'            => 'pd-seo',
			'input_schema'        => $schema,
			'execute_callback'    => function ( $input = array() ) use ( $callback ) {
				return call_user_func( $callback, is_array( $input ) ? $input : array() );
			},
			'permission_callback' => 'pd_seo_permiso',
			'meta'                => array(
				'annotations'  => array( 'readonly' => $lectura, 'destructive' => ! $lectura, 'idempotent' => $idempotente ),
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
			),
		)
	);
}

add_action(
	'wp_abilities_api_init',
	function () {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$id      = array( 'type' => 'integer', 'description' => 'ID de la página, entrada, menú o plantilla.' );
		$simular = array( 'type' => 'boolean', 'default' => true, 'description' => 'true: solo dice qué cambiaría. false: lo aplica.' );
		$nota    = ' Cada cambio comprueba la página antes y después y se deshace solo si algo falla.';

		/* ---------- Lectura ---------- */

		pd_seo_registrar(
			'listar-contenido',
			'Listar contenido',
			'Lista páginas, entradas y otros tipos públicos con ID, tipo, estado, slug, título, fecha de modificación y SEO de Rank Math.',
			array(
				'tipos'      => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'estados'    => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'buscar'     => array( 'type' => 'string' ),
				'pagina'     => array( 'type' => 'integer', 'default' => 1 ),
				'por_pagina' => array( 'type' => 'integer', 'default' => 100 ),
			),
			array(),
			function ( $in ) {
				$permitidos = pd_seo_tipos_permitidos();
				$tipos      = ! empty( $in['tipos'] ) ? array_values( array_intersect( array_map( 'sanitize_key', (array) $in['tipos'] ), $permitidos ) ) : $permitidos;
				if ( ! $tipos ) {
					return new WP_Error( 'pd_seo_tipos', 'Tipos permitidos: ' . implode( ', ', $permitidos ) );
				}
				$estados_ok = array( 'publish', 'draft', 'private', 'pending', 'future' );
				$estados    = ! empty( $in['estados'] ) ? array_values( array_intersect( array_map( 'sanitize_key', (array) $in['estados'] ), $estados_ok ) ) : array( 'publish', 'draft', 'private', 'pending' );
				$q     = new WP_Query(
					array(
						'post_type'      => $tipos,
						'post_status'    => $estados ? $estados : array( 'publish' ),
						'has_password'   => false,
						's'              => isset( $in['buscar'] ) ? sanitize_text_field( $in['buscar'] ) : '',
						'posts_per_page' => min( 200, max( 1, (int) ( isset( $in['por_pagina'] ) ? $in['por_pagina'] : 100 ) ) ),
						'paged'          => max( 1, (int) ( isset( $in['pagina'] ) ? $in['pagina'] : 1 ) ),
						'orderby'        => 'modified',
						'order'          => 'DESC',
					)
				);
				$items = array();
				foreach ( $q->posts as $p ) {
					$items[] = array(
						'id'         => $p->ID,
						'tipo'       => $p->post_type,
						'estado'     => $p->post_status,
						'slug'       => $p->post_name,
						'titulo'     => $p->post_title,
						'modificado' => $p->post_modified,
						'elementor'  => pd_seo_es_elementor( $p->ID ),
						'seo_titulo' => get_post_meta( $p->ID, 'rank_math_title', true ),
						'seo_desc'   => get_post_meta( $p->ID, 'rank_math_description', true ),
						'seo_robots' => get_post_meta( $p->ID, 'rank_math_robots', true ),
					);
				}
				return array( 'total' => (int) $q->found_posts, 'paginas' => (int) $q->max_num_pages, 'items' => $items );
			},
			true
		);

		pd_seo_registrar(
			'ver-contenido',
			'Ver contenido de una página',
			'Devuelve de una página o entrada: título, estado, enlace, categorías, SEO de Rank Math, textos visibles (Elementor o contenido) e imágenes con su texto alternativo.',
			array( 'id' => $id ),
			array( 'id' ),
			function ( $in ) {
				$p = pd_seo_post( isset( $in['id'] ) ? $in['id'] : 0 );
				if ( is_wp_error( $p ) ) {
					return $p;
				}
				$textos = array();
				$datos  = pd_seo_elementor_datos( $p->ID );
				if ( $datos ) {
					pd_seo_elementor_textos( $datos, $textos );
				}
				return array(
					'id'         => $p->ID,
					'tipo'       => $p->post_type,
					'estado'     => $p->post_status,
					'slug'       => $p->post_name,
					'enlace'     => get_permalink( $p ),
					'titulo'     => $p->post_title,
					'extracto'   => $p->post_excerpt,
					'elementor'  => (bool) $datos,
					'categorias' => 'post' === $p->post_type ? wp_get_post_terms( $p->ID, 'category', array( 'fields' => 'slugs' ) ) : array(),
					'seo'        => pd_seo_rank_math( $p->ID ),
					'textos'     => $textos,
					'contenido'  => $datos ? '' : mb_substr( wp_strip_all_tags( $p->post_content ), 0, 8000 ),
					'imagenes'   => pd_seo_imagenes( $p->ID ),
				);
			},
			true
		);

		pd_seo_registrar(
			'buscar-texto',
			'Buscar un texto en toda la web',
			'Devuelve las páginas, entradas y plantillas de Elementor (cabecera, pie…) que contienen un texto exacto.',
			array( 'texto' => array( 'type' => 'string' ) ),
			array( 'texto' ),
			function ( $in ) {
				$out = array();
				foreach ( pd_seo_buscar_posts( (string) $in['texto'] ) as $pid ) {
					$p     = get_post( $pid );
					$out[] = array( 'id' => $pid, 'tipo' => $p->post_type, 'estado' => $p->post_status, 'titulo' => $p->post_title );
				}
				return $out;
			},
			true
		);

		pd_seo_registrar(
			'historial',
			'Historial de cambios',
			'Últimos cambios: número, fecha, usuario, acción, detalle, estado (aplicado, revertido-auto, revertido-vigilante, deshecho…) y motivo.',
			array( 'ultimos' => array( 'type' => 'integer', 'default' => 50 ), 'objeto' => array( 'type' => 'string', 'description' => 'Filtra por objeto, p. ej. post:123.' ) ),
			array(),
			function ( $in ) {
				$log = pd_seo_log();
				if ( ! empty( $in['objeto'] ) ) {
					$log = array_filter( $log, function ( $e ) use ( $in ) { return in_array( $in['objeto'], $e['objetos'], true ); } );
				}
				$log = array_slice( array_reverse( array_values( $log ) ), 0, max( 1, (int) ( isset( $in['ultimos'] ) ? $in['ultimos'] : 50 ) ) );
				return array_map( function ( $e ) { unset( $e['antes'], $e['momento'] ); return $e; }, $log );
			},
			true
		);

		pd_seo_registrar(
			'seguridad',
			'Estado de la red de seguridad',
			'Dice si las herramientas están en pausa, el último aviso, las revisiones programadas y si el servidor puede comprobar su propia web.',
			array(),
			array(),
			function () {
				$c = pd_seo_comprobar( home_url( '/' ) );
				$p = array();
				foreach ( (array) _get_cron_array() as $t => $hooks ) {
					if ( isset( $hooks['pd_seo_vigilar'] ) ) {
						foreach ( $hooks['pd_seo_vigilar'] as $ev ) {
							$p[] = array( 'cuando' => wp_date( 'Y-m-d H:i', $t ), 'cambio' => $ev['args'][0] );
						}
					}
				}
				return array(
					'pausa'                 => pd_seo_en_pausa(),
					'ultimo_aviso'          => get_option( 'pd_seo_aviso' ),
					'revisiones_pendientes' => $p,
					'comprobacion_portada'  => pd_seo_resumen( $c ),
					'version'               => PD_SEO_VER,
				);
			},
			true
		);

		pd_seo_registrar(
			'paquete-ver',
			'Ver las correcciones propuestas',
			'Muestra los paquetes de correcciones propuestas para esta web, bloque a bloque, con el estado de cada elemento (pendiente, hecho, no-existe).',
			array( 'bloque' => array( 'type' => 'string' ), 'detalle' => array( 'type' => 'boolean', 'default' => false ) ),
			array(),
			function ( $in ) {
				$out = array();
				foreach ( pd_seo_paquetes() as $clave => $pk ) {
					$bloques = array();
					foreach ( $pk['bloques'] as $b => $def ) {
						if ( ! empty( $in['bloque'] ) && $in['bloque'] !== $b ) {
							continue;
						}
						$cuenta = array( 'pendiente' => 0, 'hecho' => 0, 'no-existe' => 0 );
						$items  = array();
						foreach ( $def['items'] as $i => $it ) {
							list( $est, $det ) = pd_seo_paquete_estado( $b, $it );
							$cuenta[ $est ]    = isset( $cuenta[ $est ] ) ? $cuenta[ $est ] + 1 : 1;
							if ( ! empty( $in['detalle'] ) ) {
								$items[] = array( 'indice' => $i, 'estado' => $est, 'detalle' => $det, 'opcional' => ! empty( $it['opcional'] ), 'propuesta' => $it );
							}
						}
						$bloques[ $b ] = array( 'titulo' => $def['titulo'], 'total' => count( $def['items'] ), 'estados' => $cuenta, 'items' => $items );
					}
					$out[ $clave ] = array( 'nombre' => $pk['nombre'], 'version' => $pk['version'], 'bloques' => $bloques );
				}
				return $out ? $out : array( 'mensaje' => 'No hay correcciones propuestas para ' . pd_seo_dominio() . '.' );
			},
			true
		);

		/* ---------- Escritura ---------- */

		pd_seo_registrar(
			'editar-seo',
			'Editar SEO de una página',
			'Cambia en Rank Math el título SEO, la descripción, la palabra clave, la indexación (robots) o la canónica de una página. Solo los campos enviados.' . $nota,
			array(
				'id'            => $id,
				'titulo'        => array( 'type' => 'string' ),
				'descripcion'   => array( 'type' => 'string' ),
				'palabra_clave' => array( 'type' => 'string', 'description' => 'Varias separadas por comas; la primera es la principal.' ),
				'robots'        => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ) ) ),
				'canonica'      => array( 'type' => 'string', 'description' => 'Vacía para usar la automática.' ),
				'simular'       => array( 'type' => 'boolean', 'default' => false ),
			),
			array( 'id' ),
			function ( $in ) {
				return pd_seo_op_editar_seo( $in['id'], $in, ! empty( $in['simular'] ) );
			},
			false
		);

		pd_seo_registrar(
			'texto-alternativo',
			'Poner texto alternativo a imágenes',
			'Escribe el texto alternativo de imágenes de la biblioteca (por ID o por ruta dentro de uploads, p. ej. 2024/11/foto.jpg). Con solo_vacias (por defecto) no pisa los que ya tienen texto.' . $nota,
			array(
				'imagenes'    => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array( 'id' => array( 'type' => 'integer' ), 'archivo' => array( 'type' => 'string' ), 'alt' => array( 'type' => 'string' ) ),
						'required'   => array( 'alt' ),
					),
				),
				'solo_vacias' => array( 'type' => 'boolean', 'default' => true ),
				'url'         => array( 'type' => 'string', 'description' => 'Página donde se ven, para comprobarla.' ),
				'simular'     => array( 'type' => 'boolean', 'default' => false ),
			),
			array( 'imagenes' ),
			function ( $in ) {
				return pd_seo_op_alt( $in['imagenes'], ! isset( $in['solo_vacias'] ) || $in['solo_vacias'], ! empty( $in['simular'] ), isset( $in['url'] ) ? esc_url_raw( $in['url'] ) : '' );
			},
			false
		);

		pd_seo_registrar(
			'sustituir-texto',
			'Sustituir un texto',
			'Sustituye un texto exacto en el título, extracto, contenido o textos de Elementor de una página (id) o de todas las que lo contengan (todas=true, incluye cabecera y pie). Por defecto simula. Con «esperadas» solo aplica si el número de apariciones coincide. Nunca toca direcciones, IDs ni CSS.' . $nota,
			array(
				'id'         => $id,
				'todas'      => array( 'type' => 'boolean', 'default' => false ),
				'buscar'     => array( 'type' => 'string' ),
				'reemplazar' => array( 'type' => 'string' ),
				'campos'     => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array( 'titulo', 'extracto', 'contenido', 'elementor' ) ) ),
				'esperadas'  => array( 'type' => 'integer' ),
				'simular'    => $simular,
			),
			array( 'buscar', 'reemplazar' ),
			function ( $in ) {
				$sim  = ! isset( $in['simular'] ) || $in['simular'];
				$esp  = isset( $in['esperadas'] ) ? (int) $in['esperadas'] : null;
				$camp = isset( $in['campos'] ) ? (array) $in['campos'] : array();
				if ( ! empty( $in['todas'] ) ) {
					$out = array();
					foreach ( pd_seo_buscar_posts( (string) $in['buscar'] ) as $pid ) {
						$r     = pd_seo_op_sustituir( $pid, $in['buscar'], $in['reemplazar'], $camp, null, $sim );
						$out[] = is_wp_error( $r ) ? array( 'id' => $pid, 'error' => $r->get_error_message() ) : $r;
					}
					return $out;
				}
				if ( empty( $in['id'] ) ) {
					return new WP_Error( 'pd_seo_falta_id', 'Indica id o todas=true.' );
				}
				return pd_seo_op_sustituir( $in['id'], $in['buscar'], $in['reemplazar'], $camp, $esp, $sim );
			},
			false
		);

		pd_seo_registrar(
			'categorias',
			'Cambiar categorías de una entrada',
			'Fija las categorías de una entrada por su slug (sustituye las que tenga). Si alguna no existe, devuelve la lista de las existentes.' . $nota,
			array( 'id' => $id, 'categorias' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ), 'simular' => array( 'type' => 'boolean', 'default' => false ) ),
			array( 'id', 'categorias' ),
			function ( $in ) {
				return pd_seo_op_categorias( $in['id'], $in['categorias'], ! empty( $in['simular'] ) );
			},
			false
		);

		pd_seo_registrar(
			'importar-imagenes',
			'Importar a la biblioteca las imágenes externas de un artículo',
			'Busca en el contenido de un artículo las imágenes alojadas en otros servidores, las descarga a la biblioteca (con nombre legible, alt, ancho y alto, y optimización de Imagify si está activa) y cambia las etiquetas del artículo. Por defecto simula y lista las imágenes. Importa «max» (2) por llamada: repite la llamada hasta que «quedan» sea 0. Si se deshace, las imágenes subidas se borran de la biblioteca. No revisa widgets de Elementor.' . $nota,
			array(
				'id'      => $id,
				'alts'    => array( 'type' => 'object', 'description' => 'Texto alternativo por URL de imagen: { "https://…/foto.jpg": "texto" }. Si falta, se usa el alt de la etiqueta o el título del artículo.', 'additionalProperties' => array( 'type' => 'string' ) ),
				'max'     => array( 'type' => 'integer', 'default' => 2, 'minimum' => 1, 'maximum' => 10 ),
				'simular' => $simular,
			),
			array( 'id' ),
			function ( $in ) {
				$alts = array();
				if ( ! empty( $in['alts'] ) && ( is_array( $in['alts'] ) || is_object( $in['alts'] ) ) ) {
					foreach ( (array) $in['alts'] as $u => $t ) {
						$alts[ html_entity_decode( trim( (string) $u ), ENT_QUOTES, 'UTF-8' ) ] = sanitize_text_field( (string) $t );
					}
				}
				return pd_seo_op_importar_imagenes( (int) $in['id'], $alts, ! isset( $in['simular'] ) || $in['simular'], isset( $in['max'] ) ? (int) $in['max'] : 2 );
			},
			false,
			false
		);

		pd_seo_registrar(
			'estado',
			'Cambiar estado de una página',
			'Cambia el estado entre publicada, borrador, pendiente y privada. Nunca borra.' . $nota,
			array( 'id' => $id, 'estado' => array( 'type' => 'string', 'enum' => array( 'publish', 'draft', 'pending', 'private' ) ) ),
			array( 'id', 'estado' ),
			function ( $in ) {
				return pd_seo_op_estado( $in['id'], $in['estado'] );
			},
			false
		);

		pd_seo_registrar(
			'redireccion-crear',
			'Crear una redirección',
			'Crea una redirección en Rank Math. Se niega si el origen carga una página, si el destino no carga o si el destino es la portada. Tras crearla comprueba que redirige al destino; si no, la quita.' . $nota,
			array(
				'origen'  => array( 'type' => 'string', 'description' => 'Ruta antigua, p. ej. menus-de-catering/' ),
				'destino' => array( 'type' => 'string' ),
				'codigo'  => array( 'type' => 'integer', 'enum' => array( 301, 302, 307, 410, 451 ), 'default' => 301 ),
				'simular' => $simular,
			),
			array( 'origen', 'destino' ),
			function ( $in ) {
				return pd_seo_op_redir_crear( $in['origen'], $in['destino'], isset( $in['codigo'] ) ? $in['codigo'] : 301, ! isset( $in['simular'] ) || $in['simular'] );
			},
			false
		);

		pd_seo_registrar(
			'redireccion-estado',
			'Activar o desactivar una redirección',
			'Activa o desactiva una regla de Rank Math por su ID. Nunca borra reglas.' . $nota,
			array(
				'id'              => array( 'type' => 'integer' ),
				'estado'          => array( 'type' => 'string', 'enum' => array( 'active', 'inactive' ) ),
				'origen_contiene' => array( 'type' => 'string', 'description' => 'Comprobación: el origen de la regla debe contener este texto.' ),
				'simular'         => $simular,
			),
			array( 'id', 'estado' ),
			function ( $in ) {
				return pd_seo_op_redir_estado( $in['id'], $in['estado'], isset( $in['origen_contiene'] ) ? $in['origen_contiene'] : '', ! isset( $in['simular'] ) || $in['simular'] );
			},
			false
		);

		pd_seo_registrar(
			'robots',
			'Reemplazar robots.txt',
			'Escribe el archivo robots.txt. Por defecto simula y muestra las líneas que se quitan y se añaden. Se niega si bloquea toda la web a Google, Bing o a todos. Tras escribirlo comprueba que se sirve tal cual; si no, restaura el anterior.' . $nota,
			array( 'contenido' => array( 'type' => 'string' ), 'simular' => $simular ),
			array( 'contenido' ),
			function ( $in ) {
				return pd_seo_op_robots( $in['contenido'], ! isset( $in['simular'] ) || $in['simular'] );
			},
			false
		);

		pd_seo_registrar(
			'paquete-guardar',
			'Guardar un paquete de correcciones propuestas',
			'Guarda en esta web (uploads/pd-seo/paquetes) un paquete de correcciones propuestas en JSON, con el mismo formato que muestra paquete-ver: {"nombre", "dominio", "version", "bloques": {clave: {"titulo", "items": [...]}}}. El campo «dominio» tiene que coincidir con el de la web. No aplica nada: después se revisa con paquete-ver y se aplica con paquete-aplicar. Con borrar=true elimina el paquete.',
			array(
				'nombre' => array( 'type' => 'string', 'description' => 'Nombre del paquete, sin extensión (por ejemplo 2026-11-correcciones).' ),
				'datos'  => array( 'type' => 'object', 'description' => 'El paquete completo.' ),
				'borrar' => array( 'type' => 'boolean', 'default' => false ),
			),
			array( 'nombre' ),
			function ( $in ) {
				return pd_seo_paquete_guardar( $in['nombre'], ! empty( $in['borrar'] ) ? null : ( isset( $in['datos'] ) ? $in['datos'] : array() ) );
			},
			false
		);

		pd_seo_registrar(
			'paquete-aplicar',
			'Aplicar correcciones propuestas',
			'Aplica (o simula, por defecto) un bloque de las correcciones propuestas para esta web, elemento a elemento: cada uno es un cambio independiente con su comprobación y reversión. Salta los ya hechos y los opcionales salvo incluir_opcionales. Procesa como máximo «max» elementos por llamada.',
			array(
				'bloque'             => array( 'type' => 'string' ),
				'paquete'            => array( 'type' => 'string', 'description' => 'Por defecto, el primero.' ),
				'indices'            => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
				'incluir_opcionales' => array( 'type' => 'boolean', 'default' => false ),
				'max'                => array( 'type' => 'integer', 'default' => 3, 'description' => 'Máximo 10.' ),
				'simular'            => $simular,
			),
			array( 'bloque' ),
			function ( $in ) {
				$pks = pd_seo_paquetes();
				if ( ! $pks ) {
					return new WP_Error( 'pd_seo_sin_paquete', 'No hay correcciones propuestas para esta web.' );
				}
				$pk = ! empty( $in['paquete'] ) && isset( $pks[ $in['paquete'] ] ) ? $pks[ $in['paquete'] ] : reset( $pks );
				$b  = (string) $in['bloque'];
				if ( ! isset( $pk['bloques'][ $b ] ) ) {
					return new WP_Error( 'pd_seo_bloque', 'Bloques: ' . implode( ', ', array_keys( $pk['bloques'] ) ) );
				}
				$sim    = ! isset( $in['simular'] ) || $in['simular'];
				$max    = max( 1, min( 10, (int) ( isset( $in['max'] ) ? $in['max'] : 3 ) ) );
				$hechos = 0;
				$out    = array();
				$quedan = 0;
				$base   = array( home_url( '/' ) => pd_seo_resumen( pd_seo_comprobar( home_url( '/' ) ) ) );
				foreach ( $pk['bloques'][ $b ]['items'] as $i => $it ) {
					if ( ! empty( $in['indices'] ) && ! in_array( $i, array_map( 'intval', (array) $in['indices'] ), true ) ) {
						continue;
					}
					if ( ! empty( $it['opcional'] ) && empty( $in['incluir_opcionales'] ) ) {
						$out[] = array( 'indice' => $i, 'estado' => 'opcional-saltado', 'nota' => isset( $it['nota'] ) ? $it['nota'] : '' );
						continue;
					}
					list( $est ) = pd_seo_paquete_estado( $b, $it );
					if ( 'pendiente' !== $est ) {
						continue;
					}
					if ( $hechos >= $max ) {
						$quedan++;
						continue;
					}
					$hechos++;
					$r = pd_seo_paquete_aplicar_item( $b, $it, $sim, $base );
					if ( is_wp_error( $r ) ) {
						$out[] = array( 'indice' => $i, 'estado' => 'pd_seo_revertido' === $r->get_error_code() ? 'revertido' : 'error', 'mensaje' => $r->get_error_message(), 'datos' => $r->get_error_data() );
						if ( pd_seo_en_pausa() ) {
							break;
						}
					} else {
						$out[] = array( 'indice' => $i, 'estado' => $sim ? 'simulado' : 'aplicado', 'resultado' => $r );
					}
				}
				return array( 'bloque' => $b, 'simulado' => $sim, 'procesados' => $hechos, 'quedan' => $quedan, 'resultados' => $out );
			},
			false
		);

		pd_seo_registrar(
			'deshacer',
			'Deshacer un cambio',
			'Devuelve lo tocado a como estaba antes del cambio indicado (número del historial). Deshace antes los cambios posteriores sobre lo mismo. No pisa ediciones hechas a mano después salvo forzar=true.',
			array( 'cambio' => array( 'type' => 'integer' ), 'forzar' => array( 'type' => 'boolean', 'default' => false ) ),
			array( 'cambio' ),
			function ( $in ) {
				$r = pd_seo_revertir( $in['cambio'], 'deshecho', 'Deshecho a petición', ! empty( $in['forzar'] ) );
				return is_wp_error( $r ) ? $r : array( 'ok' => true, 'deshechos' => $r );
			},
			false
		);

		pd_seo_registrar(
			'revisar-ahora',
			'Revisar ahora los cambios recientes',
			'Comprueba ya todas las páginas tocadas en las últimas 24 horas y deshace los cambios que las hayan estropeado.',
			array(),
			array(),
			function () {
				return pd_seo_vigilar_todo();
			},
			false
		);

		pd_seo_registrar(
			'plugins-ver',
			'Ver plugins y actualización de PD SEO',
			'Lista los plugins instalados (versión y si están activos), las últimas instalaciones hechas desde aquí y si hay versión nueva de PD SEO Herramientas en GitHub.',
			array( 'releer' => array( 'type' => 'boolean', 'default' => false, 'description' => 'true: vuelve a consultar GitHub ahora en vez de usar la última lectura.' ) ),
			array(),
			function ( $in ) {
				return array(
					'pd_seo'        => pd_seo_act_estado( ! empty( $in['releer'] ) ),
					'plugins'       => pd_seo_plugins_instalados(),
					'instalaciones' => array_reverse( (array) get_option( PD_SEO_PLUGINS_LOG, array() ) ),
				);
			},
			true
		);

		pd_seo_registrar(
			'instalar-plugin',
			'Instalar o actualizar un plugin',
			'Instala un plugin (o lo actualiza si ya está) y lo activa. Solo desde dos orígenes: «descargas» (un zip de la carpeta de descargas de la agencia) o «wordpress» (directorio oficial de WordPress.org, por su slug). Comprueba la portada antes y después: si empeora, desactiva el plugin. No desinstala ni borra plugins.',
			array(
				'origen'  => array( 'type' => 'string', 'enum' => array( 'descargas', 'wordpress' ) ),
				'archivo' => array( 'type' => 'string', 'description' => 'Con origen «descargas»: nombre del zip, p. ej. mi-plugin-1.0.zip' ),
				'slug'    => array( 'type' => 'string', 'description' => 'Con origen «wordpress»: slug del plugin, p. ej. mainwp-child' ),
				'activar' => array( 'type' => 'boolean', 'default' => true ),
				'simular' => $simular,
			),
			array( 'origen' ),
			'pd_seo_instalar_plugin',
			false,
			false
		);

		pd_seo_registrar(
			'medicion-estado',
			'Estado de Search Console y Analytics',
			'Dice si Site Kit está instalado y activo, qué propiedades de Search Console y Analytics tiene conectadas y qué pasos quedan por hacer a mano.',
			array(),
			array(),
			'pd_seo_sitekit_estado',
			true
		);

		pd_seo_registrar(
			'preparar-medicion',
			'Instalar Site Kit si falta',
			'Si Site Kit no está, lo instala desde WordPress.org y lo activa (con la misma comprobación de la portada que «instalar-plugin»). La conexión con la cuenta de Google no se puede hacer desde aquí: devuelve los pasos que quedan a mano.',
			array( 'simular' => $simular ),
			array(),
			'pd_seo_preparar_medicion',
			false,
			false
		);

		pd_seo_registrar(
			'medicion-leer',
			'Leer Search Console o Analytics',
			'Lee datos de esta web a través de Site Kit: «busquedas», «paginas» o «evolucion» (Search Console: clics, impresiones, CTR, posición) y «visitas» o «canales» (Analytics: sesiones, usuarios, páginas vistas). Solo lectura.',
			array(
				'informe' => array( 'type' => 'string', 'enum' => array( 'busquedas', 'paginas', 'evolucion', 'visitas', 'canales' ), 'default' => 'busquedas' ),
				'dias'    => array( 'type' => 'integer', 'default' => 28, 'minimum' => 7, 'maximum' => 480 ),
				'limite'  => array( 'type' => 'integer', 'default' => 25, 'minimum' => 1, 'maximum' => 100 ),
			),
			array(),
			'pd_seo_medicion_leer',
			true
		);

		pd_seo_registrar(
			'actualizaciones-ver',
			'Ver actualizaciones pendientes',
			'Dice qué versión de WordPress y PHP tiene la web y qué plugins, temas y versión de WordPress están pendientes de actualizar. Solo lectura.',
			array( 'releer' => array( 'type' => 'boolean', 'default' => false, 'description' => 'true: vuelve a consultar a WordPress.org ahora (más lento).' ) ),
			array(),
			'pd_seo_actualizaciones_ver',
			true
		);

		pd_seo_registrar(
			'actualizar',
			'Actualizar plugins, temas o WordPress',
			'Aplica actualizaciones pendientes de una en una, comprobando la portada antes y después de cada una. Si la portada empeora se detiene y avisa; no puede volver a la versión anterior, pero si el culpable es un plugin lo desactiva para que la web vuelva a cargar. En «nucleo» solo aplica versiones menores salvo que se pida permitir_mayor.',
			array(
				'tipo'           => array( 'type' => 'string', 'enum' => array( 'plugins', 'temas', 'nucleo' ), 'default' => 'plugins' ),
				'plugins'        => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Archivos de plugin (carpeta/archivo.php). Vacío: todos los pendientes.' ),
				'temas'          => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Carpetas de tema. Vacío: todos los pendientes.' ),
				'excluir'        => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'permitir_mayor' => array( 'type' => 'boolean', 'default' => false ),
				'simular'        => $simular,
			),
			array(),
			'pd_seo_actualizar',
			false,
			false
		);

		pd_seo_registrar(
			'pausa',
			'Poner la pausa de seguridad',
			'Activa la pausa: con ella no se aplica ningún cambio. Se activa sola tras tres reversiones automáticas en una hora. Quitarla solo se puede desde el panel de WordPress (Herramientas > PD SEO).',
			array( 'activa' => array( 'type' => 'boolean', 'default' => true ), 'motivo' => array( 'type' => 'string' ) ),
			array(),
			function ( $in ) {
				if ( isset( $in['activa'] ) && ! $in['activa'] ) {
					return new WP_Error( 'pd_seo_pausa_panel', 'La pausa solo se quita desde el panel de WordPress (Herramientas > PD SEO), para que la decida una persona.' );
				}
				pd_seo_poner_pausa( true, isset( $in['motivo'] ) ? sanitize_text_field( $in['motivo'] ) : 'Puesta desde el MCP' );
				return array( 'pausa' => pd_seo_en_pausa() );
			},
			false
		);
	}
);
