<?php

namespace App\Services\Nomina;

use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpleadoVendedor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VendedorParecidoService
{
    private const PARTICULAS = ['DE', 'DEL', 'LA', 'LAS', 'LOS', 'Y', 'E', 'DA', 'DO', 'DOS'];

    /**
     * Nombres de la columna VENDEDOR que se parecen al de la persona.
     *
     * @return list<array{codigo:string,ventas:int,tomado_por:?string}>
     */
    public function buscar(string $nombre, ?int $exceptoEmpleadoId = null): array
    {
        $persona = $this->plano($nombre);
        if ($persona === '' || ! Schema::hasTable('ventas_documentos') || ! Schema::hasColumn('ventas_documentos', 'vendedor')) {
            return [];
        }

        $filas = DB::table('ventas_documentos')
            ->selectRaw('UPPER(TRIM(vendedor)) as codigo, COUNT(*) as ventas')
            ->whereRaw("COALESCE(TRIM(vendedor), '') <> ''")
            ->groupByRaw('UPPER(TRIM(vendedor))')
            ->get();

        $tomados = $this->codigosTomados($exceptoEmpleadoId);
        $coincidencias = [];
        foreach ($filas as $fila) {
            $codigo = (string) $fila->codigo;
            $puntaje = $this->puntaje($persona, $this->plano($codigo));
            if ($puntaje === null) {
                continue;
            }
            $coincidencias[] = [
                'codigo' => $codigo,
                'ventas' => (int) $fila->ventas,
                'tomado_por' => $tomados[$codigo] ?? null,
                'puntaje' => $puntaje,
            ];
        }

        usort($coincidencias, function (array $a, array $b) {
            return [$b['puntaje'], $b['ventas'], $a['codigo']] <=> [$a['puntaje'], $a['ventas'], $b['codigo']];
        });

        return array_map(fn (array $fila) => [
            'codigo' => $fila['codigo'],
            'ventas' => $fila['ventas'],
            'tomado_por' => $fila['tomado_por'],
        ], array_slice($coincidencias, 0, 8));
    }

    private function puntaje(string $persona, string $vendedor): ?int
    {
        if ($persona === '' || $vendedor === '') {
            return null;
        }
        if ($persona === $vendedor) {
            return 100;
        }

        $tokensPersona = $this->tokens($persona);
        $tokensVendedor = $this->tokens($vendedor);
        if ($tokensPersona === [] || $tokensVendedor === []) {
            return null;
        }

        if (count($tokensPersona) === 1) {
            return $this->tokenParecido($tokensPersona[0], $vendedor) || levenshtein($persona, $vendedor) <= 1
                ? 70
                : null;
        }

        $primero = $tokensPersona[0];
        $apellido = count($tokensPersona) >= 4 ? $tokensPersona[2] : $tokensPersona[count($tokensPersona) - 1];
        $primeroOk = $this->algunTokenParecido($primero, $tokensVendedor);
        $apellidoOk = $this->algunTokenParecido($apellido, $tokensVendedor);
        if ($primeroOk && $apellidoOk && count($tokensVendedor) >= 2) {
            return 90;
        }

        if ($this->nombreDeVendedor($tokensPersona, $tokensVendedor)) {
            return 80;
        }

        if ($this->todosParecidos($tokensPersona, $tokensVendedor)) {
            return 70;
        }

        similar_text($persona, $vendedor, $porcentaje);
        if ($porcentaje >= 88) {
            return 60;
        }

        $largo = max(strlen($persona), strlen($vendedor));
        if ($largo >= 10 && levenshtein($persona, $vendedor) <= 2) {
            return 55;
        }

        return null;
    }

    /**
     * El vendedor suele ser un nombre de pila más un apellido de la persona.
     *
     * @param  list<string>  $persona
     * @param  list<string>  $vendedor
     */
    private function nombreDeVendedor(array $persona, array $vendedor): bool
    {
        if (count($vendedor) < 2) {
            return false;
        }

        $dados = count($persona) >= 3 ? array_slice($persona, 0, 2) : [$persona[0]];
        $apellidos = count($persona) >= 4
            ? array_slice($persona, 2)
            : array_slice($persona, 1);
        $apellidoClave = count($persona) >= 4 ? $persona[2] : null;

        if (! $this->algunTokenParecido($vendedor[0], $dados)) {
            return false;
        }

        $resto = array_slice($vendedor, 1);
        foreach ($resto as $parte) {
            if (! $this->algunTokenParecido($parte, $apellidos) && ! $this->algunTokenParecido($parte, $dados)) {
                return false;
            }
        }

        $tieneApellido = false;
        foreach ($resto as $parte) {
            if ($this->algunTokenParecido($parte, $apellidos)) {
                $tieneApellido = true;
                break;
            }
        }
        if (! $tieneApellido) {
            return false;
        }

        if ($apellidoClave !== null) {
            foreach ($resto as $parte) {
                if ($this->tokenParecido($apellidoClave, $parte)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /** @param  list<string>  $agujas */
    private function todosParecidos(array $agujas, array $pajar): bool
    {
        foreach ($agujas as $aguja) {
            if (! $this->algunTokenParecido($aguja, $pajar)) {
                return false;
            }
        }

        return true;
    }

    /** @param  list<string>  $tokens */
    private function algunTokenParecido(string $aguja, array $tokens): bool
    {
        foreach ($tokens as $token) {
            if ($this->tokenParecido($aguja, $token)) {
                return true;
            }
        }

        return false;
    }

    private function tokenParecido(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $min = min(strlen($a), strlen($b));
        if ($min <= 3) {
            return false;
        }
        $tope = $min <= 6 ? 1 : 2;

        return levenshtein($a, $b) <= $tope;
    }

    /** @return list<string> */
    private function tokens(string $plano): array
    {
        $partes = preg_split('/\s+/', $plano) ?: [];

        return array_values(array_filter(
            $partes,
            fn (string $parte) => $parte !== '' && ! in_array($parte, self::PARTICULAS, true)
        ));
    }

    private function plano(string $valor): string
    {
        $valor = NominaEmpleado::normalizarVendedor($valor) ?? '';
        $valor = strtr($valor, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        ]);

        return $valor;
    }

    /** @return array<string, string> */
    private function codigosTomados(?int $exceptoEmpleadoId): array
    {
        $tomados = [];
        $empleados = NominaEmpleado::query()
            ->with('cliente')
            ->when($exceptoEmpleadoId, fn ($q) => $q->where('id', '!=', $exceptoEmpleadoId))
            ->whereNotNull('codigo_vendedor')
            ->get(['id', 'cliente_id', 'codigo_vendedor']);
        foreach ($empleados as $empleado) {
            $codigo = NominaEmpleado::normalizarVendedor($empleado->codigo_vendedor);
            if ($codigo) {
                $tomados[$codigo] = $empleado->nombre();
            }
        }

        if (Schema::hasTable('nomina_empleado_vendedores')) {
            $alias = NominaEmpleadoVendedor::query()
                ->with('empleado.cliente')
                ->when($exceptoEmpleadoId, fn ($q) => $q->where('empleado_id', '!=', $exceptoEmpleadoId))
                ->get();
            foreach ($alias as $fila) {
                $codigo = NominaEmpleado::normalizarVendedor($fila->nombre_normalizado ?: $fila->nombre_vendedor);
                if ($codigo && ! isset($tomados[$codigo])) {
                    $tomados[$codigo] = $fila->empleado?->nombre() ?: 'otro empleado';
                }
            }
        }

        return $tomados;
    }
}
