@extends('layouts.app')

@section('title', 'Metas de tienda')

@push('head')
<style>
.mt-page { max-width: 1180px; }
.mt-head { display:flex; justify-content:space-between; gap:16px; flex-wrap:wrap; align-items:flex-end; margin-bottom:16px; }
.mt-head h1 { margin:0; font-size:1.45rem; }
.mt-kicker { margin:0 0 4px; color:#64748b; font-size:.78rem; font-weight:700; letter-spacing:.04em; text-transform:uppercase; }
.mt-chips { display:flex; gap:8px; flex-wrap:wrap; }
.mt-chip { background:#f8fafc; border:1px solid #e2e8f0; border-radius:999px; padding:6px 10px; font-size:.78rem; color:#334155; font-weight:600; }
.mt-kpis { display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); gap:10px; margin-bottom:16px; }
.mt-kpi { background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:12px 14px; }
.mt-kpi span { display:block; color:#64748b; font-size:.72rem; font-weight:700; letter-spacing:.04em; text-transform:uppercase; }
.mt-kpi strong { display:block; margin-top:4px; font-size:1.2rem; color:#0f172a; }
.mt-kpi small { display:block; margin-top:4px; color:#64748b; font-size:.78rem; }
.mt-kpi small.up { color:#047857; }
.mt-kpi small.down { color:#b91c1c; }
.mt-card { background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:14px 16px; margin-bottom:14px; overflow:auto; }
.mt-card h2 { margin:0 0 4px; font-size:1rem; color:#14532d; }
.mt-card p { margin:0 0 12px; color:#64748b; font-size:.82rem; }
.mt-table { width:100%; border-collapse:collapse; font-size:.86rem; }
.mt-table th { background:#166534; color:#fff; padding:8px 10px; text-align:right; font-size:.72rem; text-transform:uppercase; letter-spacing:.03em; white-space:nowrap; }
.mt-table th:first-child, .mt-table td:first-child { text-align:left; }
.mt-table td { padding:8px 10px; border-bottom:1px solid #e2e8f0; text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.mt-table .sede { background:#eff6ff; font-weight:700; color:#1e3a8a; }
.mt-table input { width:100%; min-width:108px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-weight:600; text-align:right; }
.mt-table .total-row td { background:#f1f5f9; font-weight:700; }
.mt-var.up { color:#047857; font-weight:700; }
.mt-var.down { color:#b91c1c; font-weight:700; }
.mt-period label { display:block; margin-bottom:4px; color:#64748b; font-size:.72rem; font-weight:700; text-transform:uppercase; }
.mt-period input { min-width:280px; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-weight:600; }
.mt-dias { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.mt-dia { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px; }
.mt-dia span { display:block; color:#64748b; font-size:.75rem; font-weight:700; text-transform:uppercase; }
.mt-dia strong { display:block; margin-top:4px; font-size:1.15rem; }
@media (max-width: 900px) {
    .mt-kpis, .mt-dias { grid-template-columns:1fr 1fr; }
}
@media (max-width: 560px) {
    .mt-kpis, .mt-dias { grid-template-columns:1fr; }
}
</style>
@endpush

@section('content')
@php
    $dinero = fn ($n) => '$'.number_format((float) $n, 2);
    $cantidad = function ($n) {
        $n = (float) $n;
        return number_format($n, abs($n - round($n)) < 0.001 ? 0 : 1);
    };
    $variacion = function ($meta, $base) {
        $base = (float) $base;
        if ($base <= 0) {
            return null;
        }

        return (((float) $meta - $base) / $base) * 100;
    };
    $fmtVar = function ($pct) {
        if ($pct === null) {
            return 'Sin base';
        }

        return ($pct > 0 ? '+' : '').number_format($pct, 1).'%';
    };
    $claseVar = fn ($pct) => $pct === null ? '' : ($pct >= 0 ? 'up' : 'down');
    $tituloPeriodo = trim(preg_replace('/^META MES\s+/i', '', (string) $periodo)) ?: 'Mes en curso';
    $totHist = $metas->sum(fn ($m) => (float) $m->venta_historica);
    $totVenta = $metas->sum(fn ($m) => (float) $m->venta_meta_mes);
    $totProd = $metas->sum(fn ($m) => (float) $m->productos_meta_mes);
    $totCli = $metas->sum(fn ($m) => (float) $m->clientes_meta_mes);
    $varTotal = $variacion($totVenta, $totHist);
    $unaSede = $metas->count() === 1 ? $metas->first() : null;
@endphp
<div class="mt-page">
    <div class="mt-head">
        <div>
            <p class="mt-kicker">{{ $editable ? 'Gerencia' : 'Meta de '.config('inventario.display.'.$sedeFiltro, $sedeFiltro) }}</p>
            <h1>Metas de tienda</h1>
            <p class="muted" style="margin:4px 0 0;">{{ $tituloPeriodo }}</p>
        </div>
        <div class="mt-chips">
            <span class="mt-chip" id="mt-dias">{{ $diasMes }} días</span>
            <span class="mt-chip" id="mt-domingos">{{ $domingosMes }} domingos</span>
            <span class="mt-chip">Domingo = mitad de la diaria</span>
        </div>
    </div>

    @if(session('success'))
        <div class="alert success" style="margin-bottom:12px;">{{ session('success') }}</div>
    @endif

    @if($metas->isEmpty())
        <div class="mt-card"><p class="muted" style="margin:0;">No hay metas cargadas para esta sede.</p></div>
    @else
        <div class="mt-kpis">
            <div class="mt-kpi">
                <span>Meta de venta</span>
                <strong id="mt-kpi-venta">{{ $dinero($totVenta) }}</strong>
                <small id="mt-kpi-var" class="{{ $claseVar($varTotal) }}">{{ $fmtVar($varTotal) }} vs año anterior</small>
            </div>
            <div class="mt-kpi">
                <span>Venta año anterior</span>
                <strong id="mt-kpi-hist">{{ $dinero($totHist) }}</strong>
                <small>Base de comparación</small>
            </div>
            <div class="mt-kpi">
                <span>Productos</span>
                <strong id="mt-kpi-prod">{{ $cantidad($totProd) }}</strong>
                <small>Meta del mes</small>
            </div>
            <div class="mt-kpi">
                <span>Clientes</span>
                <strong id="mt-kpi-cli">{{ $cantidad($totCli) }}</strong>
                <small>Meta del mes</small>
            </div>
        </div>

        @if(! $editable && $unaSede)
            @php
                $calcVenta = app(\App\Services\VentasDiariasService::class)->metaVentaDiaria((float) $unaSede->venta_meta_mes, (int) $diasMes, (int) $domingosMes);
                $calcProd = app(\App\Services\VentasDiariasService::class)->metaVentaDiaria((float) $unaSede->productos_meta_mes, (int) $diasMes, (int) $domingosMes);
            @endphp
            <div class="mt-card">
                <h2>Ventas por día</h2>
                <p>Lunes a sábado se pide la meta diaria. El domingo se pide la mitad.</p>
                <div class="mt-dias">
                    <div class="mt-dia"><span>Lunes a sábado</span><strong>{{ $dinero($calcVenta['diaria']) }}</strong></div>
                    <div class="mt-dia"><span>Domingo</span><strong>{{ $dinero($calcVenta['domingo']) }}</strong></div>
                </div>
            </div>
            <div class="mt-card">
                <h2>Productos por día</h2>
                <p>Misma regla: el domingo es la mitad de un día normal.</p>
                <div class="mt-dias">
                    <div class="mt-dia"><span>Lunes a sábado</span><strong>{{ $cantidad($calcProd['diaria']) }}</strong></div>
                    <div class="mt-dia"><span>Domingo</span><strong>{{ $cantidad($calcProd['domingo']) }}</strong></div>
                </div>
            </div>
        @else
            <form method="POST" action="{{ route('metas_tienda.update') }}">
                @csrf
                @method('PUT')

                <div class="mt-card">
                    <div class="mt-period" style="margin-bottom:12px;">
                        <label for="mt-periodo">Periodo</label>
                        <input type="text" name="periodo_label" id="mt-periodo" value="{{ old('periodo_label', $periodo) }}" placeholder="META MES SEPTIEMBRE">
                    </div>
                    <h2>Meta del mes</h2>
                    <p>Edita la meta. La diaria se recalcula sola: el domingo cuenta como medio día.</p>
                    <table class="mt-table">
                        <thead>
                            <tr>
                                <th>Sede</th>
                                <th>Año anterior</th>
                                <th>Meta venta</th>
                                <th>Vs año</th>
                                <th>Productos</th>
                                <th>Clientes</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($metas as $i => $m)
                                @php $var = $variacion(old('metas.'.$i.'.venta_meta_mes', $m->venta_meta_mes), old('metas.'.$i.'.venta_historica', $m->venta_historica)); @endphp
                                <tr>
                                    <td class="sede">
                                        {{ config('inventario.display.'.$m->sede, $m->sede) }}
                                        <input type="hidden" name="metas[{{ $i }}][id]" value="{{ $m->id }}">
                                    </td>
                                    <td><input type="number" step="0.01" class="mt-hist" data-i="{{ $i }}" name="metas[{{ $i }}][venta_historica]" value="{{ old('metas.'.$i.'.venta_historica', $m->venta_historica) }}"></td>
                                    <td><input type="number" step="0.01" class="mt-venta-mes" data-i="{{ $i }}" name="metas[{{ $i }}][venta_meta_mes]" value="{{ old('metas.'.$i.'.venta_meta_mes', $m->venta_meta_mes) }}"></td>
                                    <td class="mt-var {{ $claseVar($var) }}" data-var="{{ $i }}">{{ $fmtVar($var) }}</td>
                                    <td><input type="number" step="0.01" class="mt-prod-mes" data-i="{{ $i }}" name="metas[{{ $i }}][productos_meta_mes]" value="{{ old('metas.'.$i.'.productos_meta_mes', $m->productos_meta_mes) }}"></td>
                                    <td><input type="number" step="0.01" class="mt-cli-mes" data-i="{{ $i }}" name="metas[{{ $i }}][clientes_meta_mes]" value="{{ old('metas.'.$i.'.clientes_meta_mes', $m->clientes_meta_mes) }}"></td>
                                </tr>
                            @endforeach
                            <tr class="total-row">
                                <td>Total</td>
                                <td id="mt-tot-hist">{{ $dinero($totHist) }}</td>
                                <td id="mt-tot-venta">{{ $dinero($totVenta) }}</td>
                                <td id="mt-tot-var" class="mt-var {{ $claseVar($varTotal) }}">{{ $fmtVar($varTotal) }}</td>
                                <td id="mt-tot-prod">{{ $cantidad($totProd) }}</td>
                                <td id="mt-tot-cli">{{ $cantidad($totCli) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="mt-card">
                    <h2>Meta diaria</h2>
                    <p>Lunes a sábado usan la diaria. El domingo usa la mitad.</p>
                    <table class="mt-table">
                        <thead>
                            <tr>
                                <th>Sede</th>
                                <th>Venta diaria</th>
                                <th>Venta domingo</th>
                                <th>Productos diarios</th>
                                <th>Productos domingo</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($metas as $i => $m)
                                @php
                                    $calcVenta = app(\App\Services\VentasDiariasService::class)->metaVentaDiaria((float) old('metas.'.$i.'.venta_meta_mes', $m->venta_meta_mes), (int) $diasMes, (int) $domingosMes);
                                    $calcProd = app(\App\Services\VentasDiariasService::class)->metaVentaDiaria((float) old('metas.'.$i.'.productos_meta_mes', $m->productos_meta_mes), (int) $diasMes, (int) $domingosMes);
                                @endphp
                                <tr>
                                    <td class="sede">{{ config('inventario.display.'.$m->sede, $m->sede) }}</td>
                                    <td class="mt-diaria" data-i="{{ $i }}">{{ $dinero($calcVenta['diaria']) }}</td>
                                    <td class="mt-domingo" data-i="{{ $i }}">{{ $dinero($calcVenta['domingo']) }}</td>
                                    <td class="mt-prod-diaria" data-i="{{ $i }}">{{ $cantidad($calcProd['diaria']) }}</td>
                                    <td class="mt-prod-domingo" data-i="{{ $i }}">{{ $cantidad($calcProd['domingo']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <button class="btn primary" type="submit">Guardar metas</button>
            </form>
        @endif
    @endif
</div>
@if($editable && $metas->isNotEmpty())
<script>
(function () {
    const meses = {ENERO:1,FEBRERO:2,MARZO:3,ABRIL:4,MAYO:5,JUNIO:6,JULIO:7,AGOSTO:8,SEPTIEMBRE:9,OCTUBRE:10,NOVIEMBRE:11,DICIEMBRE:12};
    let dias = {{ (int) $diasMes }};
    let domingos = {{ (int) $domingosMes }};
    const dinero = (n) => '$' + (Number(n) || 0).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const cantidad = (n) => {
        const v = Number(n) || 0;
        const dec = Math.abs(v - Math.round(v)) < 0.001 ? 0 : 1;
        return v.toLocaleString('en-US', {minimumFractionDigits: dec, maximumFractionDigits: dec});
    };
    const variacion = (meta, base) => base > 0 ? ((meta - base) / base) * 100 : null;
    const textoVar = (pct) => pct === null ? 'Sin base' : ((pct > 0 ? '+' : '') + pct.toLocaleString('en-US', {minimumFractionDigits: 1, maximumFractionDigits: 1}) + '%');
    function pintarVar(el, pct) {
        if (!el) return;
        el.textContent = textoVar(pct);
        el.classList.toggle('up', pct !== null && pct >= 0);
        el.classList.toggle('down', pct !== null && pct < 0);
    }
    function calendarioDe(label) {
        const up = (label || '').toUpperCase();
        const anio = (up.match(/20\d{2}/) || [])[0];
        for (const [nombre, num] of Object.entries(meses)) {
            if (!up.includes(nombre)) continue;
            const y = anio ? Number(anio) : new Date().getFullYear();
            const total = new Date(y, num, 0).getDate();
            let sundays = 0;
            for (let d = 1; d <= total; d++) {
                if (new Date(y, num - 1, d).getDay() === 0) sundays++;
            }
            return {dias: total, domingos: sundays};
        }
        return {dias, domingos};
    }
    function reparto(meta) {
        const habiles = Math.max(1, dias - domingos);
        const diaria = Math.round(((Number(meta) || 0) / (habiles + domingos / 2)) * 10000) / 10000;
        return {diaria, domingo: Math.round((diaria / 2) * 10000) / 10000};
    }
    function valor(sel, i) {
        const input = document.querySelector(sel + '[data-i="' + i + '"]');
        return parseFloat(input?.value || '0') || 0;
    }
    function suma(sel) {
        return [...document.querySelectorAll(sel)].reduce((acc, input) => acc + (parseFloat(input.value || '0') || 0), 0);
    }
    function pintar() {
        document.querySelectorAll('.mt-venta-mes').forEach((input) => {
            const i = input.dataset.i;
            const calc = reparto(valor('.mt-venta-mes', i));
            const diaria = document.querySelector('.mt-diaria[data-i="' + i + '"]');
            const domingo = document.querySelector('.mt-domingo[data-i="' + i + '"]');
            if (diaria) diaria.textContent = dinero(calc.diaria);
            if (domingo) domingo.textContent = dinero(calc.domingo);
            pintarVar(document.querySelector('[data-var="' + i + '"]'), variacion(valor('.mt-venta-mes', i), valor('.mt-hist', i)));
        });
        document.querySelectorAll('.mt-prod-mes').forEach((input) => {
            const i = input.dataset.i;
            const calc = reparto(valor('.mt-prod-mes', i));
            const diaria = document.querySelector('.mt-prod-diaria[data-i="' + i + '"]');
            const domingo = document.querySelector('.mt-prod-domingo[data-i="' + i + '"]');
            if (diaria) diaria.textContent = cantidad(calc.diaria);
            if (domingo) domingo.textContent = cantidad(calc.domingo);
        });
        const hist = suma('.mt-hist');
        const venta = suma('.mt-venta-mes');
        const prod = suma('.mt-prod-mes');
        const cli = suma('.mt-cli-mes');
        const set = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
        set('mt-kpi-venta', dinero(venta));
        set('mt-kpi-hist', dinero(hist));
        set('mt-kpi-prod', cantidad(prod));
        set('mt-kpi-cli', cantidad(cli));
        set('mt-tot-hist', dinero(hist));
        set('mt-tot-venta', dinero(venta));
        set('mt-tot-prod', cantidad(prod));
        set('mt-tot-cli', cantidad(cli));
        const pct = variacion(venta, hist);
        pintarVar(document.getElementById('mt-kpi-var'), pct);
        const kpiVar = document.getElementById('mt-kpi-var');
        if (kpiVar) kpiVar.textContent = textoVar(pct) + ' vs año anterior';
        pintarVar(document.getElementById('mt-tot-var'), pct);
        set('mt-dias', dias + ' días');
        set('mt-domingos', domingos + ' domingos');
    }
    document.getElementById('mt-periodo')?.addEventListener('input', (e) => {
        const cal = calendarioDe(e.target.value);
        dias = cal.dias;
        domingos = cal.domingos;
        pintar();
    });
    document.querySelectorAll('.mt-hist, .mt-venta-mes, .mt-prod-mes, .mt-cli-mes').forEach((input) => input.addEventListener('input', pintar));
})();
</script>
@endif
@endsection
