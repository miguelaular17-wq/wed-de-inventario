@extends('layouts.app')

@section('title', 'Cashea · Actualizar stock')

@section('content')
<div class="panel" style="max-width:720px; margin:0 auto;">
    <h1 style="margin:0 0 6px;">Cashea · Actualizar stock</h1>
    <p class="muted" style="margin:0 0 18px;">
        Sube el Excel de <strong>Edición masiva</strong> de Cashea. Se revisa cada hoja y cada producto
        por <strong>SKU</strong> o <strong>nombre</strong> contra el inventario local. Al descargar se
        conserva <strong>exactamente la misma estructura</strong> del archivo; solo se cambian las celdas de
        <strong>Stock</strong>.
    </p>

    @if(session('error'))
        <div style="margin-bottom:14px; padding:12px 14px; background:#fef2f2; border:1px solid #fecaca; border-radius:10px; color:#991b1b;">
            {{ session('error') }}
        </div>
    @endif

    <form method="POST" action="{{ route('cashea.stock.preview') }}" enctype="multipart/form-data" style="display:grid; gap:14px;">
        @csrf
        <div>
            <label class="form-label" style="display:block; font-weight:700; margin-bottom:6px;">Excel Edición masiva (.xlsx)</label>
            <input type="file" name="archivo" accept=".xlsx,.xls" required
                   style="width:100%; padding:10px; border:1px solid #cbd5e1; border-radius:8px; background:#fff;">
            @error('archivo')<div class="muted" style="color:#b91c1c; margin-top:4px;">{{ $message }}</div>@enderror
        </div>
        <div>
            <label class="form-label" style="display:block; font-weight:700; margin-bottom:6px;">Stock desde sede</label>
            <select name="sede" style="width:100%; padding:10px; border:1px solid #cbd5e1; border-radius:8px; background:#fff;">
                <option value="">Todas (suma de sedes)</option>
                @foreach($sedes as $s)
                    <option value="{{ $s }}" @selected(old('sede') === $s)>{{ $s }}</option>
                @endforeach
            </select>
            <div class="muted" style="font-size:.8rem; margin-top:4px;">Si eliges una sede, el stock de Cashea saldrá solo de esa tienda.</div>
        </div>
        <button type="submit" class="btn" style="justify-self:start; padding:10px 18px; font-weight:700;">
            Revisar archivo
        </button>
    </form>
</div>
@endsection
