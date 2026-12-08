<?php
/**
 * Lectura del inventario (PostgreSQL, esquema inventario_v2). No depende de WordPress.
 */

defined( 'PD_INV_STANDALONE' ) || defined( 'ABSPATH' ) || exit;

final class PD_Inventario_Fuente {

	/** @var PDO */
	private $pdo;

	/** @var string */
	private $esquema;

	/**
	 * @param array $cfg host, port, dbname, user, password, sslmode, schema.
	 */
	public function __construct( array $cfg ) {
		$esquema = isset( $cfg['schema'] ) ? (string) $cfg['schema'] : 'inventario_v2';
		if ( ! preg_match( '/^[a-z_][a-z0-9_]*$/', $esquema ) ) {
			throw new InvalidArgumentException( 'Nombre de esquema inválido.' );
		}
		$this->esquema = $esquema;

		$dsn = sprintf(
			'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=15',
			$cfg['host'],
			isset( $cfg['port'] ) ? (int) $cfg['port'] : 5432,
			isset( $cfg['dbname'] ) ? $cfg['dbname'] : 'postgres',
			isset( $cfg['sslmode'] ) ? $cfg['sslmode'] : 'require'
		);

		// El pooler de Supabase (puerto 6543) no admite sentencias preparadas del servidor.
		$this->pdo = new PDO(
			$dsn,
			$cfg['user'],
			$cfg['password'],
			array(
				PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				PDO::ATTR_EMULATE_PREPARES   => true,
			)
		);
		$this->pdo->exec( "SET statement_timeout = '120s'" );
		$this->pdo->exec( 'SET default_transaction_read_only = on' );
	}

	/**
	 * Productos activos y no ocultos con su existencia sumada en las sedes indicadas.
	 * La columna productos.oculto = true no se sube a la web.
	 *
	 * @param string[] $sedes Códigos de sede de stock_actual.
	 * @return array[] codigos, nombre, categoria, subcategoria, precio, imagen, existencia.
	 */
	public function productos( array $sedes ) {
		$sedes = array_values( array_filter( array_map( 'strval', $sedes ) ) );
		if ( ! $sedes ) {
			throw new InvalidArgumentException( 'No hay sedes configuradas.' );
		}
		$marcas = implode( ', ', array_fill( 0, count( $sedes ), '?' ) );
		$e      = $this->esquema;

		$sql = "SELECT p.id, p.codigo, p.nombre, p.categoria, p.subcategoria, p.precio_unidad, p.url_imagen,
		               COALESCE(SUM(GREATEST(s.existencia, 0)), 0) AS existencia
		          FROM {$e}.productos p
		          LEFT JOIN {$e}.stock_actual s ON s.producto_id = p.id AND s.sede IN ({$marcas})
		         WHERE p.activo = true
		           AND p.oculto IS NOT TRUE
		         GROUP BY p.id";

		$stmt = $this->pdo->prepare( $sql );
		$stmt->execute( $sedes );

		$productos = array();
		while ( $fila = $stmt->fetch() ) {
			$codigos = self::codigos( (string) $fila['codigo'] );
			if ( ! $codigos ) {
				continue;
			}
			$productos[] = array(
				'codigos'      => $codigos,
				'nombre'       => trim( (string) $fila['nombre'] ),
				'categoria'    => trim( (string) $fila['categoria'] ),
				'subcategoria' => trim( (string) $fila['subcategoria'] ),
				'precio'       => null === $fila['precio_unidad'] ? 0.0 : round( (float) $fila['precio_unidad'], 2 ),
				'imagen'       => self::imagen_valida( $fila['url_imagen'] ),
				'existencia'   => max( 0, (int) floor( (float) $fila['existencia'] ) ),
			);
		}
		return $productos;
	}

	/**
	 * Códigos de productos marcados oculto=true (para bajarlos de la tienda si ya estaban publicados).
	 *
	 * @return string[] Lista plana de códigos/SKU.
	 */
	public function codigosOcultos() {
		$e    = $this->esquema;
		$stmt = $this->pdo->query(
			"SELECT p.codigo
			   FROM {$e}.productos p
			  WHERE p.oculto IS TRUE"
		);

		$codigos = array();
		while ( $fila = $stmt->fetch() ) {
			foreach ( self::codigos( (string) $fila['codigo'] ) as $codigo ) {
				$codigos[] = $codigo;
			}
		}
		return $codigos;
	}

	/**
	 * "COD1 / COD2 / COD3" → ['COD1', 'COD2', 'COD3']; el primero es el principal.
	 *
	 * @return string[]
	 */
	public static function codigos( $campo ) {
		$codigos = array();
		foreach ( explode( ' / ', $campo ) as $codigo ) {
			$codigo = trim( $codigo );
			if ( '' !== $codigo && ! in_array( $codigo, $codigos, true ) ) {
				$codigos[] = $codigo;
			}
		}
		return $codigos;
	}

	/**
	 * Devuelve la URL si es una imagen pública utilizable, o cadena vacía.
	 */
	public static function imagen_valida( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url || 0 !== stripos( $url, 'https://' ) || false !== stripos( $url, 'no-image' ) ) {
			return '';
		}
		$ext = strtolower( pathinfo( (string) parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		return in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ? $url : '';
	}
}
