<?php
/**
 * Plugin Name: Sincronizador de inventario (Palacio de los Detalles)
 * Description: Actualiza precios, existencias y la tasa BCV desde el inventario (Suite → inventario_v2) y publica los productos nuevos que tienen foto.
 * Version:     1.0.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Text Domain: pd-sincronizador-inventario
 *
 * Configuración en wp-config.php (nunca en este archivo):
 *   define( 'PD_INV_DB_HOST', 'aws-1-us-east-2.pooler.supabase.com' );
 *   define( 'PD_INV_DB_PORT', 6543 );
 *   define( 'PD_INV_DB_NAME', 'postgres' );
 *   define( 'PD_INV_DB_USER', 'usuario_solo_lectura.proyecto' );
 *   define( 'PD_INV_DB_PASS', '...' );
 *   define( 'PD_INV_DB_SCHEMA', 'inventario_v2' );   // opcional
 *   define( 'PD_INV_FUENTE_JSON', '/ruta/privada/inventario.json' );   // opcional, solo para pruebas
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/class-pd-inventario-fuente.php';
require_once __DIR__ . '/includes/class-pd-sincronizador.php';
require_once __DIR__ . '/includes/class-pd-tasa-bcv.php';

final class PD_Sincronizador_Plugin {

	const BLOQUEO   = 'pd_inv_bloqueo';
	const HISTORIAL = 'pd_inv_historial';

	public static function iniciar() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_pd_inv_ejecutar', array( __CLASS__, 'accion_ejecutar' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'pd-inventario', 'PD_Sincronizador_CLI' );
		}
	}

	public static function configurado() {
		if ( defined( 'PD_INV_FUENTE_JSON' ) ) {
			return true;
		}
		foreach ( array( 'PD_INV_DB_HOST', 'PD_INV_DB_USER', 'PD_INV_DB_PASS' ) as $constante ) {
			if ( ! defined( $constante ) || '' === constant( $constante ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @return array{0: callable, 1: callable|null} Productos visibles + códigos ocultos.
	 */
	private static function fuentes() {
		if ( defined( 'PD_INV_FUENTE_JSON' ) ) {
			$cargar = static function () {
				$datos = json_decode( (string) file_get_contents( PD_INV_FUENTE_JSON ), true );
				if ( ! is_array( $datos ) ) {
					throw new RuntimeException( 'El archivo de prueba no es un JSON válido.' );
				}
				return $datos;
			};

			return array(
				static function () use ( $cargar ) {
					$visibles = array();
					foreach ( $cargar() as $item ) {
						if ( ! empty( $item['oculto'] ) ) {
							continue;
						}
						$visibles[] = $item;
					}
					return $visibles;
				},
				static function () use ( $cargar ) {
					$codigos = array();
					foreach ( $cargar() as $item ) {
						if ( empty( $item['oculto'] ) ) {
							continue;
						}
						foreach ( (array) ( $item['codigos'] ?? array() ) as $codigo ) {
							$codigos[] = $codigo;
						}
					}
					return $codigos;
				},
			);
		}

		$cfg = array(
			'host'     => PD_INV_DB_HOST,
			'port'     => defined( 'PD_INV_DB_PORT' ) ? PD_INV_DB_PORT : 6543,
			'dbname'   => defined( 'PD_INV_DB_NAME' ) ? PD_INV_DB_NAME : 'postgres',
			'user'     => PD_INV_DB_USER,
			'password' => PD_INV_DB_PASS,
			'schema'   => defined( 'PD_INV_DB_SCHEMA' ) ? PD_INV_DB_SCHEMA : 'inventario_v2',
		);

		return array(
			static function ( array $sedes ) use ( $cfg ) {
				return ( new PD_Inventario_Fuente( $cfg ) )->productos( $sedes );
			},
			static function () use ( $cfg ) {
				return ( new PD_Inventario_Fuente( $cfg ) )->codigosOcultos();
			},
		);
	}

	/**
	 * Corre la tasa BCV y la sincronización de productos.
	 *
	 * @param array $opciones simulacro, max_nuevos, max_actualizaciones, log, origen.
	 */
	public static function ejecutar( array $opciones = array() ) {
		$simulacro = ! empty( $opciones['simulacro'] );
		$registro  = array(
			'fecha'     => current_time( 'mysql' ),
			'origen'    => isset( $opciones['origen'] ) ? $opciones['origen'] : 'manual',
			'simulacro' => $simulacro,
		);

		if ( ! self::configurado() ) {
			$registro['error'] = 'Faltan los datos de conexión al inventario en wp-config.php.';
			return self::guardar( $registro );
		}

		if ( get_transient( self::BLOQUEO ) ) {
			$registro['error'] = 'Ya hay una sincronización en curso.';
			return $registro;
		}
		$tiempo_max = isset( $opciones['tiempo_max'] ) ? (int) $opciones['tiempo_max'] : 900;
		set_transient( self::BLOQUEO, time(), $tiempo_max + 5 * MINUTE_IN_SECONDS );

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( $tiempo_max );
		}
		ignore_user_abort( true );

		try {
			$registro['tasa'] = PD_Tasa_BCV::actualizar( $simulacro );
			list( $fuente, $fuente_ocultos ) = self::fuentes();
			$opciones['fuente_ocultos']     = $fuente_ocultos;
			$sincronizador                  = new PD_Sincronizador( $fuente, $opciones );
			$registro['productos']          = $sincronizador->ejecutar();
		} catch ( Throwable $e ) {
			$registro['error'] = $e->getMessage();
		} finally {
			delete_transient( self::BLOQUEO );
		}

		return self::guardar( $registro );
	}

	private static function guardar( array $registro ) {
		$historial = get_option( self::HISTORIAL, array() );
		array_unshift( $historial, $registro );
		update_option( self::HISTORIAL, array_slice( $historial, 0, 20 ), false );
		return $registro;
	}

	public static function menu() {
		add_submenu_page(
			'woocommerce',
			'Sincronizar inventario',
			'Sincronizar inventario',
			'manage_woocommerce',
			'pd-sincronizar-inventario',
			array( __CLASS__, 'pantalla' )
		);
	}

	public static function accion_ejecutar() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Sin permiso.', 403 );
		}
		check_admin_referer( 'pd_inv_ejecutar' );

		self::ejecutar(
			array(
				'simulacro' => ! empty( $_POST['simulacro'] ),
				'origen'    => 'admin',
			)
		);

		wp_safe_redirect( admin_url( 'admin.php?page=pd-sincronizar-inventario&hecho=1' ) );
		exit;
	}

	public static function pantalla() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$historial = get_option( self::HISTORIAL, array() );
		?>
		<div class="wrap">
			<h1>Sincronizar inventario</h1>
			<p>
				Toma precios y existencias del inventario (sedes: <?php echo esc_html( implode( ', ', PD_Sincronizador::SEDES ) ); ?>),
				aplica el <?php echo esc_html( PD_Sincronizador::DESCUENTO_DIVISA * 100 ); ?>% de descuento en divisas como precio de oferta,
				actualiza la tasa BCV y publica los productos nuevos que tienen foto.
				Los marcados con <code>oculto = true</code> en el inventario no se suben; si ya estaban en la tienda, quedan sin stock y ocultos del catálogo.
			</p>
			<?php if ( ! self::configurado() ) : ?>
				<div class="notice notice-error"><p>Faltan los datos de conexión al inventario en <code>wp-config.php</code>.</p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;margin:16px 0;">
				<?php wp_nonce_field( 'pd_inv_ejecutar' ); ?>
				<input type="hidden" name="action" value="pd_inv_ejecutar">
				<button class="button" name="simulacro" value="1">Simulacro (no cambia nada)</button>
				<button class="button button-primary" onclick="return confirm('¿Aplicar los cambios en la tienda?');">Sincronizar ahora</button>
			</form>
			<h2>Últimas ejecuciones</h2>
			<?php if ( ! $historial ) : ?>
				<p>Todavía no se ha ejecutado.</p>
			<?php endif; ?>
			<?php foreach ( $historial as $registro ) : ?>
				<details style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:10px 14px;margin-bottom:8px;">
					<summary>
						<strong><?php echo esc_html( $registro['fecha'] ); ?></strong>
						· <?php echo esc_html( $registro['origen'] ); ?>
						<?php echo ! empty( $registro['simulacro'] ) ? ' · simulacro' : ''; ?>
						<?php if ( ! empty( $registro['error'] ) ) : ?>
							· <span style="color:#b32d2e;"><?php echo esc_html( $registro['error'] ); ?></span>
						<?php elseif ( isset( $registro['productos'] ) ) : ?>
							· <?php echo esc_html( sprintf( '%d actualizados, %d creados, %d sin cambios', $registro['productos']['actualizados'], $registro['productos']['creados'], $registro['productos']['sin_cambios'] ) ); ?>
						<?php endif; ?>
					</summary>
					<pre style="white-space:pre-wrap;max-height:420px;overflow:auto;"><?php echo esc_html( wp_json_encode( $registro, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); ?></pre>
				</details>
			<?php endforeach; ?>
		</div>
		<?php
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	/**
	 * Sincroniza la tienda con el inventario.
	 */
	class PD_Sincronizador_CLI {

		/**
		 * Ejecuta la sincronización.
		 *
		 * ## OPTIONS
		 *
		 * [--simulacro]
		 * : Solo informa lo que cambiaría.
		 *
		 * [--max-nuevos=<n>]
		 * : Productos nuevos por ejecución. Por defecto 40.
		 *
		 * [--max-actualizaciones=<n>]
		 * : Productos actualizados por ejecución. Por defecto 800.
		 */
		public function sincronizar( $args, $assoc ) {
			$registro = PD_Sincronizador_Plugin::ejecutar(
				array(
					'simulacro'           => ! empty( $assoc['simulacro'] ),
					'max_nuevos'          => isset( $assoc['max-nuevos'] ) ? (int) $assoc['max-nuevos'] : 40,
					'max_actualizaciones' => isset( $assoc['max-actualizaciones'] ) ? (int) $assoc['max-actualizaciones'] : 800,
					'origen'              => 'wp-cli',
				)
			);
			WP_CLI::line( wp_json_encode( $registro, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			if ( ! empty( $registro['error'] ) ) {
				WP_CLI::error( $registro['error'] );
			}
		}
	}
}

PD_Sincronizador_Plugin::iniciar();
