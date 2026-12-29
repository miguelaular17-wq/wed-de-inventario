@extends('layouts.app')

@section('title', 'Panel gerencial')

@section('content')
<div class="panel" data-tour="admin-dashboard">
    <h1 style="margin-top:0;">Panel gerencial</h1>
    <p class="muted">Ventas, inventario y productos de cada sede. {{ number_format($productCount) }} productos activos · {{ number_format($movementStats['total'] ?? 0) }} movimientos.</p>

    @include('admin.partials.panel_gerencial')

    <!-- Estado de Requisiciones Diarias -->
    <div style="margin:25px 0;">
        <h3 style="margin-top:0;margin-bottom:15px;color:#1e293b;font-size:1.1rem;font-weight:600;display:flex;align-items:center;gap:8px;">
            <span>📋</span> Estado de Requisiciones de Hoy
        </h3>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:16px;">
            @foreach($estadoRequisiciones as $sede => $roles)
                <div style="background:#fff;border:1px solid var(--border);border-radius:12px;padding:16px;box-shadow:0 2px 4px rgba(0,0,0,0.02);">
                    <h4 style="margin:0 0 10px;font-size:1rem;color:var(--blue);font-weight:700;">{{ $sede }}</h4>
                    <div style="font-size:0.9rem;margin-bottom:6px;">
                        <span style="font-weight:600;color:#475569;">Supervisor:</span> 
                        @if($roles['supervisor'])
                            <span style="color:#16a34a;">✅ {{ $roles['supervisor'] }}</span>
                        @else
                            <span style="color:#dc2626;">❌ Pendiente</span>
                        @endif
                    </div>
                    <div style="font-size:0.9rem;">
                        <span style="font-weight:600;color:#475569;">Telefonía:</span> 
                        @if($roles['telefonia'])
                            <span style="color:#16a34a;">✅ {{ $roles['telefonia'] }}</span>
                        @else
                            <span style="color:#dc2626;">❌ Pendiente</span>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    @if(auth()->user()->role === 'admin')
    <div style="display:flex;gap:12px;flex-wrap:wrap;">
        <a href="{{ route('admin.sync.index') }}" class="btn secondary" style="background:#f0fdf4;color:#15803d;border-color:#bbf7d0;">⚡ Control de Sincronizadores</a>
        <a href="{{ route('admin.catalogo-auto.index') }}" class="btn secondary" style="background:#eff6ff;color:#2563eb;border-color:#bfdbfe;">🤖 Automatizador de Catálogos</a>
        <a href="{{ route('catalogo.ir_clientes') }}" class="btn secondary" style="background:#f5f3ff;color:#6d28d9;border-color:#ddd6fe;">Catálogo clientes</a>
        @if(session('sede_local'))
            <a href="{{ route('ventas.index') }}" class="btn secondary">Ir a Ventas</a>
        @else
            <a href="{{ route('sede.select') }}" class="btn secondary">Elegir sede operativa</a>
        @endif
        <form method="POST" action="{{ route('admin.clear-cache') }}" style="display:inline;margin:0;">
            @csrf
            <button type="submit" class="btn secondary" style="background:#fee2e2;color:#991b1b;border-color:#fca5a5;" onclick="return confirm('¿Seguro que deseas vaciar la caché y limpiar los archivos temporales?')">Limpiar Caché y Liberar RAM</button>
        </form>
        <form method="POST" action="{{ route('admin.clear-data') }}" style="display:inline;margin:0;">
            @csrf
            <button type="submit" class="btn secondary" style="background:#fef2f2;color:#dc2626;border-color:#fca5a5; font-weight: bold;" onclick="return confirm('¡PELIGRO! ¿Estás absolutamente seguro de querer BORRAR TODOS los registros de movimientos, requisiciones y logs de sincronización? Esta acción NO se puede deshacer.')">Borrar Datos BDD</button>
        </form>
    </div>
    @endif

    @if($lastImport)
        <p class="muted" style="margin-top:16px;">Última actualización de stock: {{ $lastImport }}</p>
    @endif
</div>@endsection

@push('head')
<style>
    .stat-card { background:#eef3fb;border-radius:8px;padding:16px;text-align:center; }
    .stat-value { font-size:1.8rem;font-weight:700;color:var(--blue); }
    .stat-label { font-size:.85rem;color:#555;margin-top:4px; }
</style>
@endpush
