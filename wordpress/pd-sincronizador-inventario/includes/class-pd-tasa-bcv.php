<?php
/**
 * Tasa oficial BCV (ve.dolarapi.com) aplicada a la moneda VES del plugin FOX Currency Switcher.
 */

defined( 'ABSPATH' ) || exit;

final class PD_Tasa_BCV {

	const FUENTE = 'https://ve.dolarapi.com/v1/dolares/oficial';

	/** Variación máxima aceptada respecto a la tasa actual; un salto mayor se toma como dato erróneo. */
	const VARIACION_MAXIMA = 0.25;

	/**
	 * @return array anterior, nueva, fecha, aplicada, mensaje.
	 */
	public static function actualizar( $simulacro = false ) {
		$monedas  = get_option( 'woocs' );
		$anterior = is_array( $monedas ) && isset( $monedas['VES']['rate'] ) ? (float) $monedas['VES']['rate'] : 0.0;

		$resultado = array(
			'anterior' => $anterior,
			'nueva'    => null,
			'fecha'    => null,
			'aplicada' => false,
			'mensaje'  => '',
		);

		if ( ! $anterior ) {
			$resultado['mensaje'] = 'La moneda VES no está configurada en FOX Currency Switcher.';
			return $resultado;
		}

		$respuesta = wp_remote_get( self::FUENTE, array( 'timeout' => 15 ) );
		if ( is_wp_error( $respuesta ) || 200 !== (int) wp_remote_retrieve_response_code( $respuesta ) ) {
			$resultado['mensaje'] = 'No se pudo consultar la tasa BCV; se mantiene la actual.';
			return $resultado;
		}

		$datos = json_decode( wp_remote_retrieve_body( $respuesta ), true );
		$tasa  = isset( $datos['promedio'] ) ? round( (float) $datos['promedio'], 2 ) : 0.0;

		$resultado['nueva'] = $tasa;
		$resultado['fecha'] = isset( $datos['fechaActualizacion'] ) ? (string) $datos['fechaActualizacion'] : null;

		if ( $tasa <= 0 ) {
			$resultado['mensaje'] = 'La fuente devolvió una tasa vacía; se mantiene la actual.';
			return $resultado;
		}

		if ( abs( $tasa - $anterior ) / $anterior > self::VARIACION_MAXIMA ) {
			$resultado['mensaje'] = sprintf( 'La tasa nueva (%s) se aleja más del %d%% de la actual (%s); no se aplicó.', $tasa, self::VARIACION_MAXIMA * 100, $anterior );
			return $resultado;
		}

		if ( abs( $tasa - $anterior ) < 0.005 ) {
			$resultado['mensaje'] = 'La tasa no cambió.';
			return $resultado;
		}

		if ( ! $simulacro ) {
			$monedas['VES']['rate'] = $tasa;
			update_option( 'woocs', $monedas );
			$resultado['aplicada'] = true;
		}
		$resultado['mensaje'] = sprintf( 'Tasa VES %s de %s a %s.', $simulacro ? 'cambiaría' : 'actualizada', $anterior, $tasa );
		return $resultado;
	}
}
