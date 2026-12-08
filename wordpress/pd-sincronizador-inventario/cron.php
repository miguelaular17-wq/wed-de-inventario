<?php
/**
 * Punto de entrada para el cron de Cloudways:
 *   php /ruta/public_html/wp-content/plugins/pd-sincronizador-inventario/cron.php [--simulacro]
 */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit;
}

define( 'WP_USE_THEMES', false );
require dirname( __DIR__, 3 ) . '/wp-load.php';

if ( ! class_exists( 'PD_Sincronizador_Plugin' ) ) {
	fwrite( STDERR, "El plugin no está activo.\n" );
	exit( 1 );
}

// El cron corre dos veces al día: cada corrida actualiza todo lo que cambió y publica hasta 400 nuevos.
$registro = PD_Sincronizador_Plugin::ejecutar(
	array(
		'simulacro'           => in_array( '--simulacro', $argv, true ),
		'origen'              => 'cron',
		'max_actualizaciones' => PHP_INT_MAX,
		'max_nuevos'          => 400,
		'tiempo_max'          => 3600,
	)
);

echo wp_json_encode( $registro, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "\n";
exit( empty( $registro['error'] ) ? 0 : 1 );
