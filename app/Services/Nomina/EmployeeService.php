<?php

namespace App\Services\Nomina;

use App\Models\Cliente;
use App\Models\Nomina\NominaAuditLog;
use App\Models\Nomina\NominaCargo;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpleadoVendedor;
use App\Models\Nomina\NominaSede;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class EmployeeService
{
    public function __construct(private OrganizationService $organization)
    {
    }

    public function syncFromClientes(): int
    {
        if (Cliente::query()->count() <= NominaEmpleado::query()->count()) {
            return 0;
        }

        $yaCargados = NominaEmpleado::query()->pluck('cliente_id');
        $faltantes = Cliente::query()
            ->whereNotIn('id', $yaCargados)
            ->orderBy('id')
            ->pluck('id');

        if ($faltantes->isEmpty()) {
            return 0;
        }

        $now = now();
        foreach ($faltantes->chunk(100) as $lote) {
            NominaEmpleado::query()->insert(
                $lote->map(fn ($clienteId) => [
                    'cliente_id' => $clienteId,
                    'salario_base' => 0,
                    'tipo_salario' => 'QUINCENAL',
                    'estado' => 'ACTIVO',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all()
            );
        }

        return $faltantes->count();
    }

    public function create(array $data): NominaEmpleado
    {
        return DB::transaction(function () use ($data) {
            $codigos = $this->normalizarCodigosVendedor($data, null);
            $empleado = NominaEmpleado::create($this->payload($data, null, $codigos[0] ?? null));
            $this->syncCodigosVendedor($empleado, $codigos);
            $this->syncDenormalized($empleado);
            $this->aplicarOrganigrama($empleado, $data);

            NominaAuditLog::registrar('CREAR', 'empleado', $empleado->id, null, $empleado->toArray());

            return $empleado->fresh([
                'cliente', 'sedeCatalogo', 'cargoCatalogo', 'supervisor.cliente', 'jefes.cliente', 'vendedores',
            ]);
        });
    }

    public function update(NominaEmpleado $empleado, array $data): NominaEmpleado
    {
        return DB::transaction(function () use ($empleado, $data) {
            $anterior = $empleado->toArray();
            $codigos = $this->normalizarCodigosVendedor($data, $empleado);
            $empleado->fill($this->payload($data, $empleado, $codigos[0] ?? null));
            $empleado->save();
            $this->syncCodigosVendedor($empleado, $codigos);
            $this->syncDenormalized($empleado);
            $this->aplicarOrganigrama($empleado, $data);

            NominaAuditLog::registrar('ACTUALIZAR', 'empleado', $empleado->id, $anterior, $empleado->fresh()->toArray());

            return $empleado->fresh([
                'cliente', 'sedeCatalogo', 'cargoCatalogo', 'supervisor.cliente', 'jefes.cliente', 'vendedores',
            ]);
        });
    }

    /**
     * Baja del empleado: queda INACTIVO, libera códigos de vendedor y sale del organigrama.
     * El historial de nómina/préstamos se conserva.
     */
    public function eliminar(NominaEmpleado $empleado): NominaEmpleado
    {
        return DB::transaction(function () use ($empleado) {
            $anterior = $empleado->toArray();

            $this->syncCodigosVendedor($empleado, []);
            $this->organization->syncJefes($empleado, []);

            if (Schema::hasTable('nomina_empleado_supervisores')) {
                DB::table('nomina_empleado_supervisores')
                    ->where('supervisor_id', $empleado->id)
                    ->delete();
            }

            NominaEmpleado::query()
                ->where('supervisor_id', $empleado->id)
                ->update(['supervisor_id' => null]);

            $empleado->forceFill([
                'estado' => 'INACTIVO',
                'codigo_vendedor' => null,
                'supervisor_id' => null,
                'es_supervisor' => false,
                'user_id' => null,
            ])->save();

            NominaAuditLog::registrar('ELIMINAR', 'empleado', $empleado->id, $anterior, $empleado->fresh()->toArray());

            return $empleado->fresh(['cliente', 'sedeCatalogo', 'cargoCatalogo']);
        });
    }

    /**
     * Cargo supervisor → personal a cargo automático.
     * Supervisores → reportan a la gerente.
     * Piso → supervisores de su sede/área (Administración → gerente).
     *
     * @param  array<string, mixed>  $data
     */
    private function aplicarOrganigrama(NominaEmpleado $empleado, array $data): void
    {
        $fresh = $empleado->fresh(['sedeCatalogo', 'cargoCatalogo', 'jefes']);
        if (! $fresh) {
            return;
        }

        if ($this->organization->esGerente($fresh)) {
            $this->organization->syncJefes($fresh, []);

            return;
        }

        if ($fresh->es_supervisor) {
            $this->organization->sincronizarJefeGerente($fresh);
            $this->organization->asignarEquipoPorUnidad(
                $fresh->fresh(['sedeCatalogo', 'cargoCatalogo'])
            );

            return;
        }

        $this->organization->sincronizarJefesPorUnidad($fresh);
    }

    /**
     * Hasta 3 códigos como aparecen en Profit. El primero es el principal.
     *
     * @return list<string>
     */
    private function normalizarCodigosVendedor(array $data, ?NominaEmpleado $empleado): array
    {
        $entrada = $data['codigos_vendedor'] ?? null;
        if (! is_array($entrada)) {
            $entrada = [$data['codigo_vendedor'] ?? null];
        }

        $codigos = [];
        foreach ($entrada as $valor) {
            $normalizado = NominaEmpleado::normalizarVendedor(is_scalar($valor) ? (string) $valor : null);
            if ($normalizado === null || in_array($normalizado, $codigos, true)) {
                continue;
            }
            $codigos[] = $normalizado;
            if (count($codigos) >= 3) {
                break;
            }
        }

        foreach ($codigos as $idx => $codigo) {
            if ($this->codigoVendedorTomado($codigo, $empleado?->id)) {
                throw ValidationException::withMessages([
                    'codigos_vendedor.'.$idx => 'El código "'.$codigo.'" ya está asignado a otro empleado.',
                ]);
            }
        }

        return $codigos;
    }

    private function codigoVendedorTomado(string $codigo, ?int $exceptoEmpleadoId = null): bool
    {
        $enPrincipal = NominaEmpleado::query()
            ->whereRaw('UPPER(TRIM(codigo_vendedor)) = ?', [$codigo])
            ->when($exceptoEmpleadoId, fn ($q) => $q->where('id', '!=', $exceptoEmpleadoId))
            ->exists();
        if ($enPrincipal) {
            return true;
        }

        if (! Schema::hasTable('nomina_empleado_vendedores')) {
            return false;
        }

        return NominaEmpleadoVendedor::query()
            ->where('nombre_normalizado', $codigo)
            ->when($exceptoEmpleadoId, fn ($q) => $q->where('empleado_id', '!=', $exceptoEmpleadoId))
            ->exists();
    }

    /**
     * @param  list<string>  $codigos
     */
    private function syncCodigosVendedor(NominaEmpleado $empleado, array $codigos): void
    {
        if (! Schema::hasTable('nomina_empleado_vendedores')) {
            return;
        }

        $secundarios = array_slice($codigos, 1);
        NominaEmpleadoVendedor::query()
            ->where('empleado_id', $empleado->id)
            ->delete();

        foreach ($secundarios as $codigo) {
            NominaEmpleadoVendedor::query()->updateOrCreate(
                ['nombre_normalizado' => $codigo],
                [
                    'empleado_id' => $empleado->id,
                    'nombre_vendedor' => $codigo,
                    'codigo_profit' => $codigo,
                ]
            );
        }
    }

    private function payload(array $data, ?NominaEmpleado $empleado = null, ?string $codigoVendedor = null): array
    {
        $cliente = $this->resolveCliente($data, $empleado);
        $cargoId = ($data['cargo_id'] ?? null) ?: null;
        $cargo = $cargoId ? NominaCargo::query()->find($cargoId) : null;
        // Personal a cargo sale del cargo (Supervisor…); no se marca a mano.
        $esSupervisor = $this->organization->esCargoConPersonalACargo($cargo?->nombre);

        return [
            'cliente_id' => $cliente->id,
            'user_id' => ($data['user_id'] ?? null) ?: null,
            'email' => ($data['email'] ?? null) ?: null,
            'telefono' => ($data['telefono'] ?? null) ?: null,
            'fecha_ingreso' => ($data['fecha_ingreso'] ?? null) ?: null,
            'salario_base' => $data['salario_base'] ?? 0,
            'tipo_salario' => $data['tipo_salario'] ?? 'QUINCENAL',
            'estado' => $data['estado'] ?? 'ACTIVO',
            'sede_id' => ($data['sede_id'] ?? null) ?: null,
            'cargo_id' => $cargoId,
            'supervisor_id' => null,
            'es_supervisor' => $esSupervisor,
            'es_servicio_tecnico' => (bool) ($data['es_servicio_tecnico'] ?? false),
            'exento_retencion_comision' => (bool) ($data['exento_retencion_comision'] ?? false),
            'modo_comision' => $data['modo_comision'] ?? $empleado?->modo_comision ?? NominaEmpleado::COMISION_NINGUNA,
            'codigo_vendedor' => $codigoVendedor,
            'empresa_id' => ($data['empresa_id'] ?? null) ?: null,
        ];
    }

    private function resolveCliente(array $data, ?NominaEmpleado $empleado = null): Cliente
    {
        if ($empleado?->cliente_id) {
            $cliente = $empleado->cliente ?? Cliente::query()->find($empleado->cliente_id);
            if ($cliente) {
                $cedula = trim((string) ($data['cedula'] ?? $cliente->cedula));
                $nombre = trim((string) ($data['nombre'] ?? $cliente->nombre));
                if ($cedula === '' || $nombre === '') {
                    throw ValidationException::withMessages([
                        'cedula' => 'Indica cédula y nombre.',
                    ]);
                }
                $duplicado = Cliente::query()
                    ->where('cedula', $cedula)
                    ->where('id', '!=', $cliente->id)
                    ->exists();
                if ($duplicado) {
                    throw ValidationException::withMessages([
                        'cedula' => 'Esa cédula ya pertenece a otra persona.',
                    ]);
                }
                $cliente->update([
                    'cedula' => $cedula,
                    'nombre' => $nombre,
                ]);

                return $cliente;
            }
        }

        if (! empty($data['cliente_id'])) {
            $cliente = Cliente::query()->find($data['cliente_id']);
            if (! $cliente) {
                throw ValidationException::withMessages([
                    'cliente_id' => 'La persona no existe en clientes.',
                ]);
            }

            $this->assertClienteLibre($cliente, $empleado);

            return $cliente;
        }

        $cedula = trim((string) ($data['cedula'] ?? ''));
        $nombre = trim((string) ($data['nombre'] ?? ''));

        if ($cedula === '' || $nombre === '') {
            throw ValidationException::withMessages([
                'cedula' => 'Seleccione una persona de clientes, o indique cédula y nombre.',
            ]);
        }

        $cliente = Cliente::query()->where('cedula', $cedula)->first();

        if ($cliente) {
            $this->assertClienteLibre($cliente, $empleado);
            $cliente->update(['nombre' => $nombre]);

            return $cliente;
        }

        return Cliente::create([
            'cedula' => $cedula,
            'nombre' => $nombre,
        ]);
    }

    private function assertClienteLibre(Cliente $cliente, ?NominaEmpleado $empleado = null): void
    {
        $tomado = NominaEmpleado::query()
            ->where('cliente_id', $cliente->id)
            ->when($empleado, fn ($q) => $q->where('id', '!=', $empleado->id))
            ->exists();

        if ($tomado) {
            throw ValidationException::withMessages([
                'cliente_id' => 'Esa persona ya tiene ficha de empleado.',
                'cedula' => 'Ya existe un empleado con esa cédula.',
            ]);
        }
    }

    private function syncDenormalized(NominaEmpleado $empleado): void
    {
        $sede = $empleado->sede_id ? NominaSede::find($empleado->sede_id) : null;
        $cargo = $empleado->cargo_id ? NominaCargo::find($empleado->cargo_id) : null;

        $empleado->sede = $sede?->codigo;
        $empleado->cargo = $cargo?->nombre;
        $empleado->save();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function idsJefes(array $data, NominaEmpleado $empleado): array
    {
        $ids = $data['supervisor_ids'] ?? [];
        if ($ids === [] && ! empty($data['supervisor_id'])) {
            $ids = [$data['supervisor_id']];
        }

        return $this->organization->normalizarJefes(
            is_array($ids) ? $ids : [$ids],
            $empleado->id
        );
    }
}
