<?php

namespace App\Http\Controllers;

use App\Models\InsumoPedido;
use App\Models\InsumoPedidoItem;
use App\Models\InsumoProducto;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InsumoPedidoController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $despacha = $user->canAccess('insumos.despachar');

        $query = InsumoPedido::query()->with(['user', 'items'])->latest();
        if (! $despacha) {
            $query->where('user_id', $user->id);
        } elseif ($request->filled('mios')) {
            $query->where('user_id', $user->id);
        }

        if ($request->filled('estado')) {
            $query->where('estado', $request->string('estado'));
        }

        return view('insumos.index', [
            'pedidos' => $query->paginate(30)->withQueryString(),
            'despacha' => $despacha,
            'filtroEstado' => $request->query('estado'),
        ]);
    }

    public function create(Request $request): View
    {
        return view('insumos.create', [
            'productos' => InsumoProducto::query()->where('activo', true)->orderBy('nombre')->get(),
            'sede' => session('sede_local') ?: $request->user()->sede,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validarPedido($request);
        $enviar = $request->boolean('enviar');

        $pedido = DB::transaction(function () use ($request, $data, $enviar) {
            $pedido = InsumoPedido::query()->create([
                'user_id' => $request->user()->id,
                'sede' => $data['sede'] ?: null,
                'notas' => $data['notas'] ?? null,
                'estado' => $enviar ? InsumoPedido::ENVIADO : InsumoPedido::BORRADOR,
                'enviado_at' => $enviar ? now() : null,
            ]);
            $this->guardarItems($pedido, $data['items']);

            return $pedido;
        });

        return redirect()
            ->route('insumos.show', $pedido)
            ->with('success', $enviar
                ? 'Pedido enviado a Ventas JRZ.'
                : 'Borrador guardado. Envíalo cuando esté listo.');
    }

    public function show(Request $request, InsumoPedido $pedido): View
    {
        $this->autorizarVer($request, $pedido);
        $pedido->load(['user', 'items.marcadoPor', 'completadoPor']);

        return view('insumos.show', [
            'pedido' => $pedido,
            'despacha' => $request->user()->canAccess('insumos.despachar'),
        ]);
    }

    public function edit(Request $request, InsumoPedido $pedido): View|RedirectResponse
    {
        $this->autorizarEditar($request, $pedido);
        if (! $pedido->esEditable()) {
            return redirect()->route('insumos.show', $pedido)->with('error', 'Solo se editan pedidos en borrador.');
        }

        return view('insumos.edit', [
            'pedido' => $pedido->load('items'),
            'productos' => InsumoProducto::query()->where('activo', true)->orderBy('nombre')->get(),
        ]);
    }

    public function update(Request $request, InsumoPedido $pedido): RedirectResponse
    {
        $this->autorizarEditar($request, $pedido);
        if (! $pedido->esEditable()) {
            return back()->with('error', 'Solo se editan pedidos en borrador.');
        }

        $data = $this->validarPedido($request);
        $enviar = $request->boolean('enviar');

        DB::transaction(function () use ($pedido, $data, $enviar) {
            $pedido->update([
                'sede' => $data['sede'] ?: null,
                'notas' => $data['notas'] ?? null,
                'estado' => $enviar ? InsumoPedido::ENVIADO : InsumoPedido::BORRADOR,
                'enviado_at' => $enviar ? now() : null,
            ]);
            $pedido->items()->delete();
            $this->guardarItems($pedido, $data['items']);
        });

        return redirect()
            ->route('insumos.show', $pedido)
            ->with('success', $enviar ? 'Pedido enviado a Ventas JRZ.' : 'Pedido actualizado.');
    }

    public function enviar(Request $request, InsumoPedido $pedido): RedirectResponse
    {
        $this->autorizarEditar($request, $pedido);
        if (! $pedido->esEditable()) {
            return back()->with('error', 'Este pedido ya fue enviado.');
        }
        if ($pedido->items()->count() === 0) {
            return back()->with('error', 'Agrega al menos un producto.');
        }

        $pedido->update([
            'estado' => InsumoPedido::ENVIADO,
            'enviado_at' => now(),
        ]);

        return redirect()->route('insumos.show', $pedido)->with('success', 'Pedido enviado a Ventas JRZ.');
    }

    public function anular(Request $request, InsumoPedido $pedido): RedirectResponse
    {
        $this->autorizarEditar($request, $pedido);
        if (! in_array($pedido->estado, [InsumoPedido::BORRADOR, InsumoPedido::ENVIADO], true)) {
            return back()->with('error', 'Solo se anulan borradores o recién enviados.');
        }

        $pedido->update(['estado' => InsumoPedido::ANULADO]);

        return redirect()->route('insumos.index')->with('success', 'Pedido anulado.');
    }

    public function despacho(Request $request): View
    {
        abort_unless($request->user()->canAccess('insumos.despachar'), 403);

        $pedidos = InsumoPedido::query()
            ->with(['user', 'items'])
            ->whereIn('estado', [InsumoPedido::ENVIADO, InsumoPedido::EN_PROCESO])
            ->latest('enviado_at')
            ->paginate(40);

        return view('insumos.despacho', ['pedidos' => $pedidos]);
    }

    public function marcarItem(Request $request, InsumoPedido $pedido, InsumoPedidoItem $item): RedirectResponse
    {
        abort_unless($request->user()->canAccess('insumos.despachar'), 403);
        abort_unless((int) $item->pedido_id === (int) $pedido->id, 404);
        abort_unless($pedido->esDespachable(), 422, 'El pedido no está en despacho.');

        $data = $request->validate([
            'estado_envio' => ['required', 'in:enviado,no_enviado,pendiente'],
            'nota' => ['nullable', 'string', 'max:500'],
        ]);

        $motivosNo = array_keys(InsumoPedidoItem::MOTIVOS_NO_ENVIADO);
        if ($data['estado_envio'] === InsumoPedidoItem::NO_ENVIADO) {
            $data = $request->validate([
                'estado_envio' => ['required', 'in:no_enviado'],
                'nota' => ['required', 'string', 'in:'.implode(',', $motivosNo)],
            ]);
        } elseif ($data['estado_envio'] === InsumoPedidoItem::ENVIADO) {
            $data['nota'] = null;
        } elseif ($data['estado_envio'] === InsumoPedidoItem::PENDIENTE) {
            $data['nota'] = null;
        }

        $item->marcar($data['estado_envio'], $request->user()->id, $data['nota'] ?? null);
        $pedido->refrescarEstado();

        $msg = $item->nombre.': '.InsumoPedidoItem::etiquetaEstado($data['estado_envio']);
        if ($data['estado_envio'] === InsumoPedidoItem::NO_ENVIADO && ! empty($data['nota'])) {
            $msg .= ' ('.InsumoPedidoItem::etiquetaMotivoNo($data['nota']).')';
        }

        return back()->with('success', $msg.'.');
    }

    public function completar(Request $request, InsumoPedido $pedido): RedirectResponse
    {
        abort_unless($request->user()->canAccess('insumos.despachar'), 403);
        abort_unless($pedido->esDespachable(), 422, 'El pedido no está en despacho.');

        $pedido->load('items');
        if ($pedido->itemsPendientes() > 0) {
            return back()->with('error', 'Marca todos los productos en verde (enviado) o rojo (no enviado) antes de completar.');
        }

        $pedido->completar($request->user()->id);

        return redirect()
            ->route('insumos.nota', $pedido)
            ->with('success', 'Pedido completado. Aquí tienes la nota de traslado.');
    }

    public function nota(Request $request, InsumoPedido $pedido): Response|RedirectResponse
    {
        $this->autorizarVer($request, $pedido);
        if (! $pedido->puedeImprimirNota() && ! $request->user()->canAccess('insumos.despachar')) {
            return redirect()->route('insumos.show', $pedido)->with('error', 'La nota de traslado se imprime al completar el pedido.');
        }
        if (! $pedido->puedeImprimirNota()) {
            return redirect()->route('insumos.show', $pedido)->with('error', 'Completa el pedido para generar la nota de traslado.');
        }

        $pedido->load(['user', 'items', 'completadoPor']);
        $logoFile = public_path('logo.png');
        $logoPath = is_file($logoFile)
            ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoFile))
            : null;

        $pdf = Pdf::loadView('insumos.nota_traslado', [
            'pedido' => $pedido,
            'enviados' => $pedido->items->where('estado_envio', InsumoPedidoItem::ENVIADO)->values(),
            'noEnviados' => $pedido->items->where('estado_envio', InsumoPedidoItem::NO_ENVIADO)->values(),
            'logoPath' => $logoPath,
        ])->setPaper('letter', 'portrait');
        $pdf->setOption('isRemoteEnabled', false);
        $pdf->setOption('dpi', 96);

        return $pdf->stream('nota_traslado_insumos_'.$pedido->id.'.pdf');
    }

    public function catalogo(Request $request): View
    {
        abort_unless($request->user()->canAccess('insumos.despachar'), 403);

        return view('insumos.catalogo', [
            'productos' => InsumoProducto::query()->orderByDesc('activo')->orderBy('nombre')->get(),
        ]);
    }

    public function catalogoStore(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canAccess('insumos.despachar'), 403);

        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:200'],
            'unidad' => ['nullable', 'string', 'max:40'],
        ]);

        InsumoProducto::query()->create([
            'nombre' => trim($data['nombre']),
            'unidad' => isset($data['unidad']) ? trim($data['unidad']) : null,
            'activo' => true,
            'creado_por' => $request->user()->id,
        ]);

        return back()->with('success', 'Producto de insumo agregado.');
    }

    public function catalogoToggle(Request $request, InsumoProducto $producto): RedirectResponse
    {
        abort_unless($request->user()->canAccess('insumos.despachar'), 403);
        $producto->update(['activo' => ! $producto->activo]);

        return back()->with('success', $producto->activo ? 'Producto activado.' : 'Producto desactivado.');
    }

    private function validarPedido(Request $request): array
    {
        return $request->validate([
            'sede' => ['nullable', 'string', 'max:80'],
            'notas' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.producto_id' => ['nullable', 'integer'],
            'items.*.nombre' => ['required', 'string', 'max:200'],
            'items.*.cantidad' => ['required', 'numeric', 'min:0.01'],
            'items.*.unidad' => ['nullable', 'string', 'max:40'],
        ], [
            'items.required' => 'Agrega al menos un producto a la lista.',
            'items.*.nombre.required' => 'Cada fila necesita el nombre del producto.',
        ]);
    }

    /** @param  list<array{producto_id?: mixed, nombre: string, cantidad: mixed, unidad?: mixed}>  $items */
    private function guardarItems(InsumoPedido $pedido, array $items): void
    {
        foreach ($items as $row) {
            $nombre = trim((string) $row['nombre']);
            if ($nombre === '') {
                continue;
            }
            $productoId = ! empty($row['producto_id']) ? (int) $row['producto_id'] : null;
            $unidad = isset($row['unidad']) ? trim((string) $row['unidad']) : null;

            if (! $productoId) {
                $existente = InsumoProducto::query()
                    ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])
                    ->first();
                if ($existente) {
                    $productoId = $existente->id;
                    $unidad = $unidad ?: $existente->unidad;
                }
            }

            $pedido->items()->create([
                'producto_id' => $productoId,
                'nombre' => $nombre,
                'cantidad' => $row['cantidad'],
                'unidad' => $unidad ?: null,
                'estado_envio' => InsumoPedidoItem::PENDIENTE,
            ]);
        }
    }

    private function autorizarVer(Request $request, InsumoPedido $pedido): void
    {
        $user = $request->user();
        if ($user->canAccess('insumos.despachar') || (int) $pedido->user_id === (int) $user->id) {
            return;
        }
        abort(403);
    }

    private function autorizarEditar(Request $request, InsumoPedido $pedido): void
    {
        if ((int) $pedido->user_id !== (int) $request->user()->id && ! $request->user()->isAdmin()) {
            abort(403);
        }
    }
}
