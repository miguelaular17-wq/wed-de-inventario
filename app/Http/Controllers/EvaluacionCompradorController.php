<?php

namespace App\Http\Controllers;

use App\Services\EvaluacionCompradorService as Svc;
use App\Support\SimpleXlsxWriter;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class EvaluacionCompradorController extends Controller
{
    public function __construct(private Svc $svc) {}

    public function index(Request $request): View
    {
        [$f, $l] = $this->filtros($request);
        $data = $this->svc->evaluar($f);
        $productos = $data['productos'];
        unset($data['productos']);

        $lista = $this->svc->listar($productos, $l['vista'], $l['orden'], $l['buscar'], $l['rotacion'], $l['compra_desde'], $l['compra_hasta']);
        $porPagina = 50;
        $pagina = max(1, min((int) $this->str($request, 'page'), (int) ceil(count($lista) / $porPagina)));
        $detalle = new LengthAwarePaginator(
            array_slice($lista, ($pagina - 1) * $porPagina, $porPagina),
            count($lista),
            $porPagina,
            $pagina,
            ['path' => $request->url(), 'fragment' => 'detalle']
        );
        $detalle->appends($request->except('page'));

        return view('gerencial.compradores', $data + [
            'f' => $f,
            'l' => $l,
            'sedes' => $this->svc->sedes(),
            'destacados' => $this->svc->destacados($productos),
            'detalle' => $detalle,
            'svc' => $this->svc,
        ]);
    }

    public function export(Request $request): Response
    {
        [$f, $l] = $this->filtros($request);
        $data = $this->svc->evaluar($f);
        $lista = $this->svc->listar($data['productos'], $l['vista'], $l['orden'], $l['buscar'], $l['rotacion'], $l['compra_desde'], $l['compra_hasta']);
        $nombreC = fn (string $c) => $data['compradores'][$c]['nombre'] ?? 'Sin comprador asignado';
        $fecha = fn (?string $d) => $d ? CarbonImmutable::parse($d)->format('d/m/Y') : '';
        $r2 = fn ($v) => $v === null ? '' : round((float) $v, 2);

        $filas = [
            ['Evaluación de compradores', $f['comprador'] !== '' ? $nombreC($f['comprador']) : 'Todos'],
            ['Período de ventas', $fecha($data['periodo']['desde']).' al '.$fecha($data['periodo']['corte'])],
            ['Sede', $f['sede'] ?: 'Todas'],
            ['Listado', Svc::VISTAS[$l['vista']][0]],
            [],
            ['Código', 'Producto', 'Comprador', 'Proveedor', 'Categoría', 'Subcategoría', 'Estado', 'Stock', 'Costo unitario',
                'Valor stock', 'Unidades vendidas', 'Ventas $', 'Utilidad $', 'Cobertura (meses)', 'Exceso $',
                'Última venta', 'Días sin venta', 'Última compra', 'Días desde compra', 'Cantidad última compra', 'Monto última compra $'],
        ];
        foreach ($lista as $p) {
            $filas[] = [
                $p['codigo'], $p['nombre'], $nombreC($p['comprador']), $p['proveedor'], $p['categoria'], $p['subcategoria'],
                $this->svc->estado($p), $r2($p['stock']), $r2($p['costo']), $r2($p['valor']), $r2($p['unidades']),
                $r2($p['ventas']), $r2($p['ventas'] - $p['costo_venta']), $r2($p['cobertura']), $r2($p['exceso']),
                $fecha($p['ultima_venta']), $p['dias_venta'] ?? '', $fecha($p['ultima_compra']), $p['dias_compra'] ?? '',
                $r2($p['compra_cant']), $r2($p['compra_monto']),
            ];
        }

        $resumen = function (string $titulo, array $grupos) use ($r2) {
            $rows = [[$titulo, 'Productos', 'En stock', 'Se venden', 'No se venden', 'Rotan', 'No rotan', 'Quiebre', 'Sobre stock',
                'Mucho tiempo en stock', 'Comprados en el período', 'Ventas $', 'Utilidad $', 'Margen %', 'Valor stock $',
                'Valor sin rotación $', 'Exceso $', 'Cobertura (meses)']];
            foreach ($grupos as $g) {
                $rows[] = [$g['nombre'], $g['productos'], $g['stock'], $g['vende'], $g['no_vende'], $g['rotan'], $g['no_rotan'],
                    $g['quiebre'], $g['sobrestock'], $g['antiguos'], $g['compras'], $r2($g['ventas']), $r2($g['utilidad']),
                    $g['margen'], $r2($g['valor']), $r2($g['valor_no_rotan']), $r2($g['exceso']), $r2($g['cobertura'])];
            }

            return $rows;
        };

        $xlsx = SimpleXlsxWriter::toString([
            'Productos' => $filas,
            'Por comprador' => $resumen('Comprador', $data['comparativo']),
            'Por categoría' => $resumen('Categoría', $data['porCategoria']),
            'Por proveedor' => $resumen('Proveedor', $data['porProveedor']),
        ]);
        $quien = trim(preg_replace('/[^A-Za-z0-9_-]+/', '_', $f['comprador']), '_') ?: 'todos';
        $nombre = "evaluacion_comprador_{$quien}_{$l['vista']}_{$data['periodo']['corte']}.xlsx";

        return response($xlsx, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
        ]);
    }

    private function filtros(Request $request): array
    {
        $comprador = mb_strtoupper($this->str($request, 'comprador'), 'UTF-8');
        if ($comprador !== Svc::SIN_ASIGNAR && ! isset($this->svc->compradores()[$comprador])) {
            $comprador = '';
        }
        $dias = (int) $this->str($request, 'dias');
        $antiguedad = (int) $this->str($request, 'antiguedad');
        $sede = strtoupper($this->str($request, 'sede'));

        $vista = $this->str($request, 'vista');
        $vista = isset(Svc::VISTAS[$vista]) ? $vista : 'vende';
        $orden = $this->str($request, 'orden');
        $rotacion = $this->str($request, 'rotacion');

        return [[
            'comprador' => $comprador,
            'dias' => in_array($dias, Svc::VENTANAS, true) ? $dias : Svc::VENTANA_DEFAULT,
            'sede' => in_array($sede, $this->svc->sedes(), true) ? $sede : '',
            'categoria' => $this->str($request, 'categoria'),
            'proveedor' => $this->str($request, 'proveedor'),
            'antiguedad' => in_array($antiguedad, Svc::ANTIGUEDADES, true) ? $antiguedad : Svc::ANTIGUEDAD_DEFAULT,
        ], [
            'vista' => $vista,
            'orden' => isset(Svc::ORDENES[$orden]) ? $orden : Svc::VISTAS[$vista][1],
            'buscar' => $this->str($request, 'buscar'),
            'rotacion' => isset(Svc::ROTACIONES[$rotacion]) ? $rotacion : '',
            'compra_desde' => $this->fecha($this->str($request, 'compra_desde')),
            'compra_hasta' => $this->fecha($this->str($request, 'compra_hasta')),
        ]];
    }

    private function str(Request $request, string $k): string
    {
        $v = $request->query($k);

        return is_string($v) ? mb_substr(trim($v), 0, 256) : '';
    }

    private function fecha(string $v): ?string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : null;
    }
}
