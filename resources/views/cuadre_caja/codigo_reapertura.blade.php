@extends('layouts.app')

@section('title', 'Código de reapertura')

@section('content')
<div class="nomina-wrap" style="max-width:520px;margin:40px auto;">
    <p style="margin:0 0 8px;"><a href="{{ route('cuadre_caja.index') }}">← Arqueo de caja</a></p>
    <div class="nomina-card" style="padding:28px 24px;text-align:center;">
        <h1 style="margin:0 0 6px;font-size:1.35rem;">Código del día</h1>
        <p style="margin:0 0 22px;color:#64748b;font-size:0.92rem;">
            {{ $fecha->locale('es')->isoFormat('dddd D [de] MMMM YYYY') }}
        </p>
        <div style="font-size:2.75rem;font-weight:800;letter-spacing:0.35em;font-variant-numeric:tabular-nums;color:#0f172a;padding:18px 8px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;">
            {{ $codigo }}
        </div>
        <p style="margin:18px 0 0;color:#475569;font-size:0.9rem;line-height:1.45;">
            Si Tesorería necesita reabrir una caja <strong>cerrada</strong>, llámalos y dicta este código.
            Cambia solo al día siguiente.
        </p>
    </div>
</div>
@endsection
