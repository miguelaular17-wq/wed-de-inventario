<?php

namespace App\Http\Controllers;

use App\Models\Contrato;
use App\Models\ContratoGarantia;
use App\Models\Patrimonial\Propiedad;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class ContratoGarantiaController extends Controller
{
    public function index(Request $request)
    {
        $query = ContratoGarantia::with(['propiedad', 'contrato'])
            ->orderByDesc('id');

        if ($request->filled('estado')) {
            $query->where('estado', $request->estado);
        }
        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }
        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('nombre', 'ilike', "%{$q}%")
                    ->orWhere('placa', 'ilike', "%{$q}%")
                    ->orWhere('marca', 'ilike', "%{$q}%")
                    ->orWhere('modelo', 'ilike', "%{$q}%")
                    ->orWhere('descripcion', 'ilike', "%{$q}%");
            });
        }

        $garantias = $query->paginate(25)->withQueryString();

        $pendientesQuery = Contrato::query()
            ->whereNull('garantia_id')
            ->where(function ($q) {
                $q->where(function ($s) {
                    $s->whereNotNull('garantia')->where('garantia', '!=', '');
                })->orWhere(function ($s) {
                    $s->whereNotNull('garantia_aumento')->where('garantia_aumento', '!=', '');
                });
            })
            ->orderByDesc('id');

        if ($request->filled('q')) {
            $q = $request->q;
            $pendientesQuery->where(function ($sub) use ($q) {
                $sub->where('garantia', 'ilike', "%{$q}%")
                    ->orWhere('garantia_aumento', 'ilike', "%{$q}%")
                    ->orWhere('cliente', 'ilike', "%{$q}%")
                    ->orWhere('numero_contrato', 'ilike', "%{$q}%");
            });
        }

        $pendientes = $pendientesQuery->get([
            'id', 'numero_contrato', 'cliente', 'garantia', 'garantia_aumento',
            'garantia_documento', 'estado', 'activo',
        ])->map(function (Contrato $c) {
            $c->_tipo_sugerido = $this->sugerirTipo((string) ($c->garantia ?: $c->garantia_aumento));
            return $c;
        });

        return view('contratos.garantias.index', [
            'garantias' => $garantias,
            'pendientes' => $pendientes,
            'tipos' => ContratoGarantia::TIPOS,
            'estados' => ContratoGarantia::ESTADOS,
            'filtros' => $request->only(['q', 'tipo', 'estado']),
        ]);
    }

    public function clasificar($contratoId)
    {
        $contrato = Contrato::findOrFail($contratoId);
        if ($contrato->garantia_id) {
            return redirect()->route('contratos.garantias.edit', $contrato->garantia_id)
                ->with('success', 'Este contrato ya tiene garantía clasificada.');
        }

        $texto = trim((string) ($contrato->garantia ?: $contrato->garantia_aumento ?: ''));
        if ($texto === '') {
            return redirect()->route('contratos.garantias.index')
                ->with('error', 'El contrato no tiene texto de garantía para clasificar.');
        }

        return view('contratos.garantias.clasificar', [
            'contrato' => $contrato,
            'tipos' => ContratoGarantia::TIPOS,
            'tipoSugerido' => $this->sugerirTipo($texto),
            'propiedades' => Propiedad::orderBy('nombre')->get(['id', 'codigo', 'nombre', 'tipo', 'direccion']),
            'textoGarantia' => $texto,
        ]);
    }

    public function clasificarStore(Request $request, $contratoId)
    {
        $contrato = Contrato::findOrFail($contratoId);
        if ($contrato->garantia_id) {
            return redirect()->route('contratos.garantias.index')
                ->with('error', 'Este contrato ya tiene garantía clasificada.');
        }

        $data = $this->validated($request);
        $data['created_by'] = Auth::id();
        $data['documento_url'] = $this->subirDocumento($request, $data['nombre'] ?? ($contrato->garantia ?: 'garantia'))
            ?: $contrato->garantia_documento;

        unset($data['documento']);

        if (empty($data['nombre'])) {
            $data['nombre'] = trim((string) ($contrato->garantia ?: $contrato->garantia_aumento ?: 'Garantía'));
        }

        if ($data['tipo'] === 'inmueble' && ! empty($data['propiedad_id'])) {
            $prop = Propiedad::find($data['propiedad_id']);
            if ($prop) {
                $data['nombre'] = $prop->nombre;
            }
        }

        $enUso = $contrato->activo && $contrato->estado !== 'liquidado' && $contrato->estado !== 'concluido';
        $data['estado'] = $enUso ? 'en_uso' : 'disponible';
        $data['contrato_id'] = $enUso ? $contrato->id : null;

        DB::transaction(function () use ($data, $contrato) {
            $garantia = ContratoGarantia::create($data);
            $contrato->update([
                'garantia_id' => $garantia->id,
                'garantia' => $garantia->resumen(),
            ]);
        });

        return redirect()->route('contratos.garantias.index')
            ->with('success', 'Garantía clasificada y vinculada al contrato '.$contrato->numero_contrato.'.');
    }

    private function sugerirTipo(string $texto): string
    {
        $t = mb_strtoupper($texto);
        $vehiculo = ['CAMION', 'CAMIONETA', 'AUTO', 'CARRO', 'MOTO', 'VEHICULO', 'VOLKSWAGEN', 'FORD', 'AVEO', 'CHUTO', 'CHEROKEE', 'HILUX', 'OPTRA', 'LAND CRUISER', '4 RUNNER', 'JAC', 'DIMAX', 'FUSION'];
        $inmueble = ['CASA', 'APARTAMENTO', 'TOWNHOUSE', 'TERRENO', 'PARCELA', 'LOCAL', 'GALPON', 'QUINTA', 'INMUEBLE', 'BALCONES', 'TERRAZAS'];

        foreach ($vehiculo as $k) {
            if (str_contains($t, $k)) {
                return 'vehiculo';
            }
        }
        foreach ($inmueble as $k) {
            if (str_contains($t, $k)) {
                return 'inmueble';
            }
        }

        return 'otro';
    }

    public function create()
    {
        return view('contratos.garantias.create', [
            'tipos' => ContratoGarantia::TIPOS,
            'propiedades' => Propiedad::orderBy('nombre')->get(['id', 'codigo', 'nombre', 'tipo', 'direccion']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['created_by'] = Auth::id();
        $data['estado'] = 'disponible';
        $data['documento_url'] = $this->subirDocumento($request, $data['nombre'] ?? 'garantia');

        unset($data['documento']);

        if ($data['tipo'] === 'inmueble' && ! empty($data['propiedad_id'])) {
            $prop = Propiedad::find($data['propiedad_id']);
            if ($prop && empty($data['nombre'])) {
                $data['nombre'] = $prop->nombre;
            }
        }

        ContratoGarantia::create($data);

        return redirect()->route('contratos.garantias.index')
            ->with('success', 'Garantía registrada. Queda disponible para asignar a un préstamo.');
    }

    public function edit($id)
    {
        $garantia = ContratoGarantia::with('propiedad')->findOrFail($id);

        return view('contratos.garantias.edit', [
            'garantia' => $garantia,
            'tipos' => ContratoGarantia::TIPOS,
            'estados' => ContratoGarantia::ESTADOS,
            'propiedades' => Propiedad::orderBy('nombre')->get(['id', 'codigo', 'nombre', 'tipo', 'direccion']),
        ]);
    }

    public function update(Request $request, $id)
    {
        $garantia = ContratoGarantia::findOrFail($id);
        $data = $this->validated($request, $garantia->id);

        if ($request->hasFile('documento')) {
            $url = $this->subirDocumento($request, $data['nombre'] ?? $garantia->nombre);
            if ($url) {
                $data['documento_url'] = $url;
            }
        }
        unset($data['documento']);

        if ($data['tipo'] === 'inmueble' && ! empty($data['propiedad_id'])) {
            $prop = Propiedad::find($data['propiedad_id']);
            if ($prop && empty($data['nombre'])) {
                $data['nombre'] = $prop->nombre;
            }
        }

        // No permitir forzar disponible si sigue atada a un contrato activo
        if (($data['estado'] ?? $garantia->estado) === 'disponible' && $garantia->contrato_id) {
            $data['contrato_id'] = null;
        }

        $garantia->update($data);

        return redirect()->route('contratos.garantias.index')
            ->with('success', 'Garantía actualizada.');
    }

    private function validated(Request $request, ?int $id = null): array
    {
        $data = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(ContratoGarantia::TIPOS))],
            'nombre' => 'nullable|string|max:255',
            'descripcion' => 'nullable|string',
            'propiedad_id' => 'nullable|exists:pat_propiedades,id',
            'placa' => 'nullable|string|max:40',
            'marca' => 'nullable|string|max:80',
            'modelo' => 'nullable|string|max:80',
            'anio' => 'nullable|integer|min:1950|max:2100',
            'color' => 'nullable|string|max:60',
            'serial' => 'nullable|string|max:120',
            'genera_gastos' => 'nullable|boolean',
            'estado' => ['nullable', Rule::in(array_keys(ContratoGarantia::ESTADOS))],
            'notas' => 'nullable|string',
            'documento' => 'nullable|file|mimes:jpeg,png,jpg,webp,pdf|max:5120',
        ]);

        $data['genera_gastos'] = $request->boolean('genera_gastos');

        if ($data['tipo'] === 'vehiculo') {
            $request->validate([
                'placa' => 'required|string|max:40',
                'marca' => 'required|string|max:80',
                'modelo' => 'required|string|max:80',
            ]);
            if (empty($data['nombre'])) {
                $data['nombre'] = trim(($data['marca'] ?? '').' '.($data['modelo'] ?? '').' '.($data['placa'] ?? ''));
            }
        } elseif ($data['tipo'] === 'inmueble') {
            $request->validate([
                'propiedad_id' => 'required|exists:pat_propiedades,id',
            ]);
            $data['placa'] = $data['marca'] = $data['modelo'] = $data['color'] = $data['serial'] = null;
            $data['anio'] = null;
        } else {
            $request->validate([
                'nombre' => 'required|string|max:255',
            ]);
            $data['propiedad_id'] = null;
            $data['placa'] = $data['marca'] = $data['modelo'] = $data['color'] = $data['serial'] = null;
            $data['anio'] = null;
        }

        return $data;
    }

    private function subirDocumento(Request $request, string $baseName): ?string
    {
        if (! $request->hasFile('documento')) {
            return null;
        }

        $file = $request->file('documento');
        $extension = $file->getClientOriginalExtension();
        $fileName = 'garantia_'.preg_replace('/[^A-Za-z0-9\-]/', '', $baseName).'_'.time().'.'.$extension;

        $supabaseUrl = env('SUPABASE_URL');
        $supabaseKey = env('SUPABASE_KEY');

        if (! $supabaseUrl || ! $supabaseKey) {
            $path = $file->storeAs('garantias', $fileName, 'public');

            return asset('storage/'.$path);
        }

        $supabaseUrl = rtrim($supabaseUrl, '/');
        $uploadUrl = "{$supabaseUrl}/storage/v1/object/Contratos/{$fileName}";

        $response = Http::withoutVerifying()->withHeaders([
            'Authorization' => "Bearer {$supabaseKey}",
            'Content-Type' => $file->getMimeType(),
        ])->withBody(file_get_contents($file->getRealPath()), $file->getMimeType())->post($uploadUrl);

        if ($response->successful()) {
            return "{$supabaseUrl}/storage/v1/object/public/Contratos/{$fileName}";
        }

        Log::error('Error uploading garantia to Supabase: '.$response->body());

        return null;
    }
}
