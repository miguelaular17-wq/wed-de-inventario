<?php
/**
 * Lleva precios, existencias y productos nuevos (solo con foto) del inventario a WooCommerce.
 */

defined( 'ABSPATH' ) || exit;

final class PD_Sincronizador {

	/** Tiendas del Palacio cuya existencia se suma para la web. */
	const SEDES = array( 'CENTRO', 'ZAMORA', 'DORAL', 'VIRTUDES', 'SAMBIL' );

	/** Descuento por pagar en divisas: el precio de oferta es el 75% del precio normal. */
	const DESCUENTO_DIVISA = 0.25;

	/** @var callable */
	private $fuente;

	/** @var callable|null Devuelve códigos con oculto=true en el inventario. */
	private $fuente_ocultos;

	/** @var bool */
	private $simulacro;

	/** @var int */
	private $max_nuevos;

	/** @var int */
	private $max_actualizaciones;

	/** @var callable|null */
	private $log;

	/** @var array */
	private $resumen;

	/** @var array */
	private $cache_categorias = array();

	/** @var int[]|null */
	private $activas = null;

	/**
	 * @param callable $fuente   Devuelve la lista de productos del inventario (ver PD_Inventario_Fuente::productos).
	 * @param array    $opciones simulacro, max_nuevos, max_actualizaciones, log, fuente_ocultos.
	 */
	public function __construct( callable $fuente, array $opciones = array() ) {
		$this->fuente              = $fuente;
		$this->fuente_ocultos      = isset( $opciones['fuente_ocultos'] ) && is_callable( $opciones['fuente_ocultos'] ) ? $opciones['fuente_ocultos'] : null;
		$this->simulacro           = ! empty( $opciones['simulacro'] );
		$this->max_nuevos          = isset( $opciones['max_nuevos'] ) ? max( 0, (int) $opciones['max_nuevos'] ) : 40;
		$this->max_actualizaciones = isset( $opciones['max_actualizaciones'] ) ? max( 0, (int) $opciones['max_actualizaciones'] ) : 800;
		$this->log                 = isset( $opciones['log'] ) && is_callable( $opciones['log'] ) ? $opciones['log'] : null;
	}

	public function ejecutar() {
		$inicio        = microtime( true );
		$this->resumen = array(
			'simulacro'               => $this->simulacro,
			'inventario'              => 0,
			'actualizados'            => 0,
			'sin_cambios'             => 0,
			'pendientes_actualizar'   => 0,
			'creados'                 => 0,
			'pendientes_crear'        => 0,
			'omitidos_sin_imagen'     => 0,
			'omitidos_sin_existencia' => 0,
			'omitidos_sin_precio'     => 0,
			'omitidos_no_simples'     => 0,
			'omitidos_categoria_inactiva' => 0,
			'ocultos_inventario'      => 0,
			'ocultados_web'           => 0,
			'codigos_duplicados'      => 0,
			'errores'                 => array(),
			'ejemplos'                => array(),
		);

		$productos                     = call_user_func( $this->fuente, self::SEDES );
		$this->resumen['inventario']   = count( $productos );
		$wc                            = $this->productos_wc();
		$vistos                        = array();

		wp_defer_term_counting( true );

		foreach ( $productos as $item ) {
			$sku = $item['codigos'][0];
			$id  = 0;
			foreach ( $item['codigos'] as $codigo ) {
				$clave = self::clave( $codigo );
				if ( isset( $wc[ $clave ] ) ) {
					$id  = $wc[ $clave ]['id'];
					$sku = $codigo;
					break;
				}
			}

			$clave_principal = self::clave( $sku );
			if ( isset( $vistos[ $clave_principal ] ) ) {
				++$this->resumen['codigos_duplicados'];
				continue;
			}
			$vistos[ $clave_principal ] = true;

			try {
				if ( $id ) {
					$this->actualizar( $wc[ $clave_principal ], $item );
				} else {
					$this->crear( $sku, $item );
				}
			} catch ( Throwable $e ) {
				$this->error( $sku . ': ' . $e->getMessage() );
			}
		}

		$this->ocultar_marcados( $wc );

		wp_defer_term_counting( false );

		if ( ! $this->simulacro && $this->resumen['creados'] ) {
			// "WooCommerce Categorías Activas" da 404 a los productos que no están en su caché de visibles.
			do_action( 'wca_rebuild_cache' );
		}

		if ( ! $this->simulacro && ( $this->resumen['actualizados'] || $this->resumen['creados'] ) ) {
			do_action( 'breeze_clear_all_cache' );
		}

		$this->resumen['duracion_s'] = round( microtime( true ) - $inicio, 1 );
		return $this->resumen;
	}

	/**
	 * Productos con oculto=true en el inventario: no se suben; si ya estaban en la web, stock 0 y ocultos del catálogo.
	 */
	private function ocultar_marcados( array $wc ) {
		if ( ! $this->fuente_ocultos ) {
			return;
		}

		$codigos = call_user_func( $this->fuente_ocultos );
		if ( ! is_array( $codigos ) || ! $codigos ) {
			return;
		}

		$this->resumen['ocultos_inventario'] = count( $codigos );
		$hechos                              = array();

		foreach ( $codigos as $codigo ) {
			$clave = self::clave( $codigo );
			if ( '' === $clave || isset( $hechos[ $clave ] ) || ! isset( $wc[ $clave ] ) ) {
				continue;
			}
			$hechos[ $clave ] = true;
			$actual           = $wc[ $clave ];

			$ya_oculto = ( '0' === (string) $actual['stock'] || 0 === (int) $actual['stock'] )
				&& 'hidden' === (string) ( $actual['visibilidad'] ?? '' );
			if ( $ya_oculto ) {
				continue;
			}

			$this->ejemplo( 'ocultar', $actual['sku'], array( 'id' => $actual['id'], 'stock' => 0 ) );

			if ( $this->simulacro ) {
				++$this->resumen['ocultados_web'];
				continue;
			}

			$producto = wc_get_product( $actual['id'] );
			if ( $producto ) {
				$producto->set_catalog_visibility( 'hidden' );
				$producto->set_manage_stock( true );
				$producto->set_stock_quantity( 0 );
				$producto->set_stock_status( 'outofstock' );
				if ( $producto->is_type( 'variable' ) ) {
					foreach ( $producto->get_children() as $hijo_id ) {
						$hijo = wc_get_product( $hijo_id );
						if ( ! $hijo ) {
							continue;
						}
						$hijo->set_manage_stock( true );
						$hijo->set_stock_quantity( 0 );
						$hijo->set_stock_status( 'outofstock' );
						$hijo->save();
					}
				}
				$producto->save();
			} else {
				// Fichas rotas en WC: igual se sacan del catálogo por meta/taxonomía.
				update_post_meta( $actual['id'], '_stock', '0' );
				update_post_meta( $actual['id'], '_stock_status', 'outofstock' );
				update_post_meta( $actual['id'], '_manage_stock', 'yes' );
				wp_set_object_terms( $actual['id'], array( 'outofstock', 'exclude-from-catalog', 'exclude-from-search' ), 'product_visibility', false );
				clean_post_cache( $actual['id'] );
				if ( function_exists( 'wc_delete_product_transients' ) ) {
					wc_delete_product_transients( $actual['id'] );
				}
			}
			++$this->resumen['ocultados_web'];
		}
	}

	/**
	 * Precio, oferta y existencia de los productos que ya están en la tienda. Nombre, foto y categorías no se tocan.
	 */
	private function actualizar( array $actual, array $item ) {
		$cambios = array();

		if ( $item['precio'] > 0 ) {
			$regular = self::precio( $item['precio'] );
			$oferta  = self::precio( $item['precio'] * ( 1 - self::DESCUENTO_DIVISA ) );
			if ( self::precio( $actual['regular'] ) !== $regular ) {
				$cambios['regular'] = $regular;
			}
			if ( self::precio( $actual['oferta'] ) !== $oferta ) {
				$cambios['oferta'] = $oferta;
			}
		}

		if ( 'yes' !== $actual['gestiona_stock'] || null === $actual['stock'] || (int) $actual['stock'] !== $item['existencia'] ) {
			$cambios['existencia'] = $item['existencia'];
		}

		if ( ! $cambios ) {
			++$this->resumen['sin_cambios'];
			return;
		}

		if ( $this->resumen['actualizados'] >= $this->max_actualizaciones ) {
			++$this->resumen['pendientes_actualizar'];
			return;
		}

		$this->ejemplo( 'actualizar', $actual['sku'], $cambios );

		if ( $this->simulacro ) {
			++$this->resumen['actualizados'];
			return;
		}

		$producto = wc_get_product( $actual['id'] );
		if ( ! $producto || ! $producto->is_type( 'simple' ) ) {
			++$this->resumen['omitidos_no_simples'];
			return;
		}

		if ( isset( $cambios['regular'] ) || isset( $cambios['oferta'] ) ) {
			$producto->set_regular_price( self::precio( $item['precio'] ) );
			$producto->set_sale_price( self::precio( $item['precio'] * ( 1 - self::DESCUENTO_DIVISA ) ) );
			$producto->set_date_on_sale_from( null );
			$producto->set_date_on_sale_to( null );
		}
		$producto->set_manage_stock( true );
		$producto->set_stock_quantity( $item['existencia'] );
		$producto->save();

		++$this->resumen['actualizados'];
	}

	/**
	 * Crea el producto solo si tiene foto, precio y existencia en las tiendas.
	 */
	private function crear( $sku, array $item ) {
		if ( '' === $item['imagen'] ) {
			++$this->resumen['omitidos_sin_imagen'];
			return;
		}
		if ( $item['precio'] <= 0 ) {
			++$this->resumen['omitidos_sin_precio'];
			return;
		}
		if ( $item['existencia'] <= 0 ) {
			++$this->resumen['omitidos_sin_existencia'];
			return;
		}
		$activas = $this->categorias_activas();
		if ( $activas ) {
			$categorias = $this->categorias( $item['categoria'], $item['subcategoria'], false );
			if ( ! array_intersect( $categorias, $activas ) ) {
				++$this->resumen['omitidos_categoria_inactiva'];
				return;
			}
		}

		if ( $this->resumen['creados'] >= $this->max_nuevos ) {
			++$this->resumen['pendientes_crear'];
			return;
		}

		$this->ejemplo(
			'crear',
			$sku,
			array(
				'nombre'     => $item['nombre'],
				'precio'     => self::precio( $item['precio'] ),
				'existencia' => $item['existencia'],
				'categoria'  => trim( $item['categoria'] . ' > ' . $item['subcategoria'], ' >' ),
			)
		);

		if ( $this->simulacro ) {
			++$this->resumen['creados'];
			return;
		}

		$imagen_id = $this->importar_imagen( $item['imagen'], $sku, $item['nombre'] );
		if ( ! $imagen_id ) {
			return;
		}

		$producto = new WC_Product_Simple();
		$producto->set_name( '' !== $item['nombre'] ? $item['nombre'] : $sku );
		$producto->set_sku( $sku );
		$producto->set_status( 'publish' );
		$producto->set_catalog_visibility( 'visible' );
		$producto->set_regular_price( self::precio( $item['precio'] ) );
		$producto->set_sale_price( self::precio( $item['precio'] * ( 1 - self::DESCUENTO_DIVISA ) ) );
		$producto->set_manage_stock( true );
		$producto->set_stock_quantity( $item['existencia'] );
		$producto->set_image_id( $imagen_id );

		$categorias = $this->categorias( $item['categoria'], $item['subcategoria'], ! $activas );
		if ( $categorias ) {
			$producto->set_category_ids( $categorias );
		}

		$id = $producto->save();
		wp_update_post(
			array(
				'ID'          => $imagen_id,
				'post_parent' => $id,
			)
		);

		++$this->resumen['creados'];
	}

	/**
	 * Descarga la foto pública de Supabase a la biblioteca de medios. Sin foto no hay producto.
	 *
	 * @return int ID del adjunto o 0.
	 */
	private function importar_imagen( $url, $sku, $nombre ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			$this->error( $sku . ': no se pudo descargar la foto (' . $tmp->get_error_message() . ')' );
			return 0;
		}

		$ext     = strtolower( pathinfo( (string) parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		$archivo = array(
			'name'     => 'img-' . sanitize_file_name( $sku ) . '.' . $ext,
			'tmp_name' => $tmp,
		);

		$id = media_handle_sideload( $archivo, 0, $nombre );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			$this->error( $sku . ': la foto no es válida (' . $id->get_error_message() . ')' );
			return 0;
		}
		return (int) $id;
	}

	/**
	 * Categorías que deja ver el plugin "WooCommerce Categorías Activas" (vacío si no filtra).
	 *
	 * @return int[]
	 */
	private function categorias_activas() {
		if ( null === $this->activas ) {
			$ids           = get_option( 'wca_categorias_activas_ids', array() );
			$this->activas = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
		}
		return $this->activas;
	}

	/**
	 * IDs de categoría y subcategoría; con $crear se crean las que no existan.
	 *
	 * @return int[]
	 */
	private function categorias( $categoria, $subcategoria, $crear = true ) {
		$ids   = array();
		$padre = $this->categoria_id( $categoria, 0, $crear );
		if ( $padre ) {
			$ids[] = $padre;
			$hija  = $this->categoria_id( $subcategoria, $padre, $crear );
			if ( $hija ) {
				$ids[] = $hija;
			}
		}
		return $ids;
	}

	private function categoria_id( $nombre, $padre, $crear ) {
		$nombre = trim( (string) $nombre );
		if ( '' === $nombre ) {
			return 0;
		}
		$clave = $padre . '|' . self::clave( $nombre );
		if ( isset( $this->cache_categorias[ $clave ] ) ) {
			return $this->cache_categorias[ $clave ];
		}
		$existentes = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'parent'     => $padre,
				'name'       => array( $nombre, esc_html( $nombre ) ),
				'fields'     => 'ids',
			)
		);
		$id = ! is_wp_error( $existentes ) && $existentes ? (int) $existentes[0] : 0;

		if ( ! $id && $crear && ! $this->simulacro ) {
			$nuevo = wp_insert_term( $nombre, 'product_cat', array( 'parent' => $padre ) );
			$id    = is_wp_error( $nuevo ) ? (int) $nuevo->get_error_data( 'term_exists' ) : (int) $nuevo['term_id'];
		}

		if ( $id || ! $crear ) {
			$this->cache_categorias[ $clave ] = $id;
		}
		return $id;
	}

	/**
	 * Productos simples de la tienda indexados por SKU, con sus precios y existencia actuales.
	 */
	private function productos_wc() {
		global $wpdb;

		$filas = $wpdb->get_results(
			"SELECT p.ID AS id, sku.meta_value AS sku,
			        rp.meta_value AS regular, sp.meta_value AS oferta,
			        st.meta_value AS stock, ms.meta_value AS gestiona_stock,
			        vis.meta_value AS visibilidad
			   FROM {$wpdb->posts} p
			   JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = '_sku' AND sku.meta_value <> ''
			   LEFT JOIN {$wpdb->postmeta} rp ON rp.post_id = p.ID AND rp.meta_key = '_regular_price'
			   LEFT JOIN {$wpdb->postmeta} sp ON sp.post_id = p.ID AND sp.meta_key = '_sale_price'
			   LEFT JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = '_stock'
			   LEFT JOIN {$wpdb->postmeta} ms ON ms.post_id = p.ID AND ms.meta_key = '_manage_stock'
			   LEFT JOIN {$wpdb->postmeta} vis ON vis.post_id = p.ID AND vis.meta_key = '_visibility'
			  WHERE p.post_type = 'product' AND p.post_status IN ('publish', 'private', 'draft', 'pending')",
			ARRAY_A
		);

		$mapa = array();
		foreach ( $filas as $fila ) {
			$clave = self::clave( $fila['sku'] );
			if ( isset( $mapa[ $clave ] ) ) {
				continue;
			}
			$fila['id']     = (int) $fila['id'];
			$fila['stock']  = null === $fila['stock'] || '' === $fila['stock'] ? null : (int) round( (float) $fila['stock'] );
			$mapa[ $clave ] = $fila;
		}
		return $mapa;
	}

	private static function clave( $codigo ) {
		return strtoupper( trim( (string) $codigo ) );
	}

	/**
	 * Precio con dos decimales como texto, o cadena vacía si no hay precio.
	 */
	private static function precio( $valor ) {
		if ( null === $valor || '' === $valor ) {
			return '';
		}
		return number_format( round( (float) $valor, 2 ), 2, '.', '' );
	}

	private function ejemplo( $accion, $sku, array $datos ) {
		if ( count( $this->resumen['ejemplos'] ) < 25 ) {
			$this->resumen['ejemplos'][] = array( 'accion' => $accion, 'sku' => $sku ) + $datos;
		}
		if ( $this->log ) {
			call_user_func( $this->log, $accion . ' ' . $sku . ' ' . wp_json_encode( $datos ) );
		}
	}

	private function error( $mensaje ) {
		if ( count( $this->resumen['errores'] ) < 50 ) {
			$this->resumen['errores'][] = $mensaje;
		}
		if ( $this->log ) {
			call_user_func( $this->log, 'ERROR ' . $mensaje );
		}
	}
}
