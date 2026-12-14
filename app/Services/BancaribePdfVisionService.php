<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Lee estados de cuenta Bancaribe en PDF sin capa de texto (impresiones donde el texto
 * quedó como trazos vectoriales). Usa Gemini y valida cada fila con la columna Saldo:
 * si la cadena de saldos no cuadra con el saldo del mes anterior y el saldo final del
 * resumen, no se importa nada.
 */
class BancaribePdfVisionService
{
    private const MODELOS = ['gemini-2.5-flash', 'gemini-3.5-flash-lite'];

    private const TOLERANCIA = 0.005;

    private const MESES = [
        'ENE' => 1, 'FEB' => 2, 'MAR' => 3, 'ABR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AGO' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DIC' => 12,
    ];

    private const PROMPT = <<<'TXT'
Eres un extractor de datos bancarios. Este PDF es un estado de cuenta de Bancaribe (Venezuela).
Tiene un "Resumen del Estado de Cuenta" y la tabla "Detalles de Movimientos de la Cuenta" con las columnas Fecha, Oficina, Referencia, Descripción, Cargo, Abono y Saldo.

Responde SOLO con JSON válido, sin markdown, con esta forma exacta:
{"saldo_mes_anterior": "5.444.279,10", "saldo_final": "1.525.381,54", "movimientos": [{"fecha": "2026-11-03", "referencia": "31014823014", "descripcion": "NC TRANSFERENCIA INMEDIATA RECIBIDA", "cargo": "0,00", "abono": "1.099.580,67", "saldo": "6.543.859,77"}]}

Reglas:
- saldo_mes_anterior: valor de "Saldo Mes Anterior" del resumen.
- saldo_final: valor de "Saldo Final del Mes" del resumen.
- movimientos: TODAS las filas de movimiento de todas las páginas, en el mismo orden del documento. No incluyas las filas "SALDO FIN DIA".
- fecha: formato YYYY-MM-DD.
- descripcion: texto de la columna Descripción en una sola línea, sin la oficina ni la referencia.
- cargo, abono y saldo: copia el monto exacto como aparece (formato venezolano, ejemplo 1.099.580,67). Si la celda está vacía, usa "0,00".
- ND / "ENVIADA" / débitos van en cargo (abono "0,00"). NC / "RECIBIDA" / créditos van en abono (cargo "0,00"). Nunca inviertas esas columnas.
- No corrijas, no redondees ni inventes valores.
TXT;

    /**
     * @return list<array{fecha: string, referencia: string, descripcion: string, monto: float, tipo: string}>
     */
    public function extraer(string $path): array
    {
        $apiKey = trim((string) env('GEMINI_API_KEY'));
        if ($apiKey === '') {
            throw new RuntimeException('Este PDF de Bancaribe no tiene texto seleccionable y la lectura automática no está configurada. Sube el Excel o CSV del banco.');
        }

        @set_time_limit(240);

        $contenido = file_get_contents($path);
        if ($contenido === false || $contenido === '') {
            throw new RuntimeException('No se pudo leer el archivo PDF subido.');
        }

        $json = $this->consultarGemini(base64_encode($contenido), $apiKey);

        return $this->movimientosValidados($json);
    }

    /**
     * Valida la cadena de saldos y devuelve los movimientos en el formato del parser.
     *
     * @param  array<string, mixed>  $json
     * @return list<array{fecha: string, referencia: string, descripcion: string, monto: float, tipo: string}>
     */
    public function movimientosValidados(array $json): array
    {
        if (! array_key_exists('saldo_mes_anterior', $json) || ! array_key_exists('saldo_final', $json)) {
            throw new RuntimeException('La lectura del PDF de Bancaribe no incluyó los saldos del resumen. Sube el Excel o CSV del banco.');
        }

        $filas = $json['movimientos'] ?? null;
        if (! is_array($filas) || $filas === []) {
            throw new RuntimeException('No se detectaron movimientos en el PDF de Bancaribe. Revisa que sea el estado de cuenta o la impresión de Movimientos.');
        }

        $saldo = $this->numero($json['saldo_mes_anterior']);
        $movimientos = [];

        foreach (array_values($filas) as $indice => $fila) {
            $n = $indice + 1;
            if (! is_array($fila)) {
                throw $this->errorFila($n, 'formato inválido');
            }

            $fecha = $this->fecha((string) ($fila['fecha'] ?? ''));
            $cargo = $this->numero($fila['cargo'] ?? null);
            $abono = $this->numero($fila['abono'] ?? null);
            $saldoFila = $this->numero($fila['saldo'] ?? null);

            if ($fecha === null) {
                throw $this->errorFila($n, 'fecha inválida');
            }
            if ($cargo > 0 && $abono > 0) {
                throw $this->errorFila($n, 'tiene cargo y abono a la vez');
            }

            $esperado = $saldo - $cargo + $abono;
            if (abs($esperado - $saldoFila) > self::TOLERANCIA) {
                throw $this->errorFila($n, 'el saldo no cuadra (esperado '.number_format($esperado, 2, ',', '.').', leído '.number_format($saldoFila, 2, ',', '.').')');
            }
            $saldo = $saldoFila;

            if ($cargo <= 0 && $abono <= 0) {
                continue;
            }

            $descripcion = $this->descripcion((string) ($fila['descripcion'] ?? ''));
            $tipo = $cargo > 0 ? 'cargo' : 'abono';
            $monto = $cargo > 0 ? $cargo : $abono;
            // Si el modelo mezcló columnas pero el texto dice ENVIADA/RECIBIDA, corrige el tipo.
            $tipo = $this->tipoPorDescripcion($descripcion, $tipo);

            $movimientos[] = [
                'fecha' => $fecha,
                'referencia' => mb_substr(trim((string) ($fila['referencia'] ?? '')), 0, 255),
                'descripcion' => $descripcion,
                'monto' => $monto,
                'tipo' => $tipo,
            ];
        }

        $final = $this->numero($json['saldo_final']);
        if (abs($final - $saldo) > self::TOLERANCIA) {
            throw new RuntimeException('El último saldo leído del PDF de Bancaribe ('.number_format($saldo, 2, ',', '.').') no coincide con el saldo final del resumen ('.number_format($final, 2, ',', '.').'). Sube el Excel o CSV del banco para no importar datos incompletos.');
        }

        return $movimientos;
    }

    /** @return array<string, mixed> */
    private function consultarGemini(string $pdfBase64, string $apiKey): array
    {
        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => self::PROMPT],
                    ['inline_data' => ['mime_type' => 'application/pdf', 'data' => $pdfBase64]],
                ],
            ]],
            'generationConfig' => ['response_mime_type' => 'application/json', 'temperature' => 0],
        ];

        foreach (self::MODELOS as $modelo) {
            for ($intento = 1; $intento <= 2; $intento++) {
                try {
                    $response = Http::withHeaders(['x-goog-api-key' => $apiKey])
                        ->timeout(100)
                        ->post("https://generativelanguage.googleapis.com/v1beta/models/{$modelo}:generateContent", $payload);
                } catch (ConnectionException $e) {
                    Log::warning('BancaribePdfVision: sin conexión con Gemini', ['modelo' => $modelo, 'error' => $e->getMessage()]);
                    sleep(2);

                    continue;
                }

                if ($response->successful()) {
                    $texto = trim((string) $response->json('candidates.0.content.parts.0.text'));
                    $json = json_decode($texto, true);
                    if (! is_array($json)) {
                        Log::warning('BancaribePdfVision: respuesta no JSON', ['modelo' => $modelo]);
                        throw new RuntimeException('La lectura automática del PDF devolvió una respuesta no válida. Intenta de nuevo o sube el Excel/CSV.');
                    }

                    return $json;
                }

                Log::warning('BancaribePdfVision: Gemini respondió error', ['modelo' => $modelo, 'status' => $response->status(), 'intento' => $intento]);
                if (! in_array($response->status(), [429, 500, 503], true)) {
                    break;
                }
                sleep(3);
            }
        }

        throw new RuntimeException('La lectura automática del PDF no está disponible en este momento (servicio de IA ocupado). Intenta de nuevo en unos minutos o sube el Excel/CSV del banco.');
    }

    private function errorFila(int $n, string $motivo): RuntimeException
    {
        return new RuntimeException("No pude verificar la fila {$n} del PDF de Bancaribe ({$motivo}). Sube el Excel o CSV del banco para no importar datos incorrectos.");
    }

    /** Convierte montos venezolanos (1.234.567,89) o numéricos a float. */
    private function numero(mixed $valor): float
    {
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }

        $texto = trim((string) $valor);
        if ($texto === '' || $texto === '--' || $texto === '-') {
            return 0.0;
        }

        $negativo = str_starts_with($texto, '-');
        $texto = ltrim($texto, '+-');

        if (str_contains($texto, ',')) {
            $texto = str_replace('.', '', $texto);
            $texto = str_replace(',', '.', $texto);
        }

        $numero = (float) preg_replace('/[^0-9.]/', '', $texto);

        return $negativo ? -$numero : $numero;
    }

    private function fecha(string $valor): ?string
    {
        $valor = trim($valor);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $valor : null;
        }

        if (preg_match('/^(\d{2})-([A-Za-z]{3})-(\d{4})$/', $valor, $m) === 1) {
            $mes = self::MESES[strtoupper($m[2])] ?? null;

            return ($mes !== null && checkdate($mes, (int) $m[1], (int) $m[3]))
                ? sprintf('%04d-%02d-%02d', (int) $m[3], $mes, (int) $m[1])
                : null;
        }

        return null;
    }

    private function descripcion(string $texto): string
    {
        $texto = preg_replace('/\s+/u', ' ', trim($texto)) ?? '';
        // Código de transacción pegado al inicio: "NC TRANSFERENCIA", "ND COMISION".
        $texto = preg_replace('/^(?:N[DC]\s+)+/u', '', $texto) ?? $texto;

        return $texto !== '' ? mb_substr($texto, 0, 255) : 'Movimiento Bancaribe';
    }

    private function tipoPorDescripcion(string $descripcion, string $tipoFallback): string
    {
        $desc = mb_strtoupper($descripcion, 'UTF-8');
        if (str_contains($desc, 'ENVIADA') && ! str_contains($desc, 'RECIBIDA')) {
            return 'cargo';
        }
        if (str_contains($desc, 'RECIBIDA') && ! str_contains($desc, 'ENVIADA')) {
            return 'abono';
        }

        return $tipoFallback === 'cargo' ? 'cargo' : 'abono';
    }
}
