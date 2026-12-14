@extends('layouts.app')

@section('title', 'Control de Sincronizadores')

@push('head')
<style>
/* ─── Tokens ──────────────────────────────────────────────────────────── */
:root {
  --sync-bg:       #0f172a;
  --sync-panel:    #1e293b;
  --sync-border:   #334155;
  --sync-accent:   #3b82f6;
  --sync-accent2:  #6366f1;
  --sync-success:  #22c55e;
  --sync-danger:   #ef4444;
  --sync-warning:  #f59e0b;
  --sync-text:     #f1f5f9;
  --sync-dim:      #94a3b8;
}

/* ─── Layout ──────────────────────────────────────────────────────────── */
.sync-wrap          { background: var(--sync-bg); border-radius: 14px; padding: 28px; }
.sync-header        { display: flex; align-items: center; gap: 14px; margin-bottom: 28px; }
.sync-header h1     { margin: 0; font-size: 1.5rem; font-weight: 700; color: var(--sync-text); }
.sync-header p      { margin: 4px 0 0; font-size: .85rem; color: var(--sync-dim); }

/* ─── Heartbeat cards ─────────────────────────────────────────────────── */
.hb-summary {
    display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 14px;
}
.hb-sum-pill {
    font-size: .75rem; font-weight: 700; padding: 5px 11px; border-radius: 999px;
    border: 1px solid var(--sync-border); color: var(--sync-dim); background: #0f172a;
}
.hb-sum-pill strong { color: var(--sync-text); }
.hb-sum-pill.ok { border-color: rgba(34,197,94,.35); color: #86efac; }
.hb-sum-pill.bad { border-color: rgba(239,68,68,.35); color: #fca5a5; }
.hb-sum-pill.ver { border-color: rgba(59,130,246,.35); color: #93c5fd; }

.hb-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
    gap: 12px;
    margin-bottom: 28px;
}
.hb-card {
    background: var(--sync-panel);
    border-radius: 12px;
    border: 1px solid var(--sync-border);
    padding: 14px 14px 12px;
    transition: border-color .2s, transform .15s;
    position: relative;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    gap: 10px;
    min-height: 168px;
}
.hb-card:hover { border-color: #475569; }
.hb-card.online { border-color: rgba(34,197,94,.45); box-shadow: inset 0 0 0 1px rgba(34,197,94,.08); }
.hb-card.offline { opacity: .92; }
.hb-card.online::before,
.hb-card.offline::before {
    content: ''; position: absolute; top: 0; left: 0; bottom: 0; width: 3px;
}
.hb-card.online::before  { background: var(--sync-success); }
.hb-card.offline::before { background: #64748b; }

.hb-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; }
.hb-sede { font-weight: 800; font-size: 1rem; color: var(--sync-text); letter-spacing: .02em; }
.hb-badge {
    flex: 0 0 auto;
    font-size: .65rem; font-weight: 800; padding: 3px 8px; border-radius: 999px;
    text-transform: uppercase; letter-spacing: .4px; white-space: nowrap;
}
.hb-badge.online  { background: rgba(34,197,94,.15); color: var(--sync-success); border: 1px solid rgba(34,197,94,.3); }
.hb-badge.offline { background: rgba(100,116,139,.15); color: #94a3b8; border: 1px solid rgba(100,116,139,.35); }

.hb-rows { display: grid; gap: 5px; font-size: .78rem; color: var(--sync-dim); }
.hb-row  { display: flex; justify-content: space-between; gap: 10px; align-items: baseline; }
.hb-row .k { color: var(--sync-dim); }
.hb-row .v { color: var(--sync-text); font-weight: 600; text-align: right; font-variant-numeric: tabular-nums; }

.hb-ver {
    display: inline-flex; align-items: center; gap: 6px;
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: .78rem; font-weight: 700;
    padding: 2px 8px; border-radius: 6px;
    background: rgba(59,130,246,.15); color: #93c5fd;
}
.hb-ver.ok   { background: rgba(34,197,94,.12); color: #86efac; }
.hb-ver.old  { background: rgba(245,158,11,.12); color: #fcd34d; }
.hb-ver.unk  { background: rgba(148,163,184,.12); color: #94a3b8; }

.hb-modules {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 5px;
    margin-top: auto;
}
.hb-mod {
    font-size: .68rem; font-weight: 700;
    padding: 5px 8px; border-radius: 7px;
    text-align: center; white-space: nowrap;
}
.hb-mod.on  { background: rgba(59,130,246,.18); color: #93c5fd; }
.hb-mod.off { background: rgba(148,163,184,.08); color: #64748b; }

/* ─── Command form ────────────────────────────────────────────────────── */
.cmd-form-box       { background: var(--sync-panel); border: 1px solid var(--sync-border); border-radius: 12px; padding: 22px; margin-bottom: 28px; }
.cmd-form-box h2    { margin: 0 0 16px; font-size: 1rem; font-weight: 700; color: var(--sync-text); display: flex; align-items: center; gap: 8px; }
.cmd-row            { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end; }
.cmd-field          { display: flex; flex-direction: column; gap: 5px; }
.cmd-field label    { font-size: .75rem; font-weight: 600; color: var(--sync-dim); text-transform: uppercase; letter-spacing: .4px; }
.cmd-select         { background: #0f172a; color: var(--sync-text); border: 1px solid var(--sync-border);
                       border-radius: 8px; padding: 8px 14px; font-size: .9rem; outline: none;
                       transition: border-color .2s; min-width: 160px; }
.cmd-select:focus   { border-color: var(--sync-accent); }
.cmd-btn            { background: var(--sync-accent); color: #fff; border: none; border-radius: 8px;
                       padding: 9px 20px; font-weight: 700; font-size: .9rem; cursor: pointer;
                       transition: background .15s; }
.cmd-btn:hover      { background: #2563eb; }
.cmd-btn:disabled   { opacity: .5; cursor: not-allowed; }

/* ─── History table ───────────────────────────────────────────────────── */
.hist-box           { background: var(--sync-panel); border: 1px solid var(--sync-border); border-radius: 12px; overflow: hidden; }
.hist-box h2        { margin: 0; font-size: 1rem; font-weight: 700; color: var(--sync-text);
                       padding: 18px 22px; border-bottom: 1px solid var(--sync-border);
                       display: flex; align-items: center; justify-content: space-between; }
.hist-table         { width: 100%; border-collapse: collapse; font-size: .82rem; }
.hist-table th      { background: #0f172a; color: var(--sync-dim); font-weight: 600; text-transform: uppercase;
                       letter-spacing: .5px; padding: 10px 16px; text-align: left; font-size: .7rem; }
.hist-table td      { padding: 10px 16px; border-bottom: 1px solid rgba(51,65,85,.5); color: var(--sync-text); vertical-align: middle; }
.hist-table tr:last-child td { border-bottom: none; }
.hist-table tr:hover td { background: rgba(255,255,255,.02); }
.estado-pill        { display: inline-flex; align-items: center; gap: 4px; font-size: .72rem; font-weight: 700;
                       padding: 3px 10px; border-radius: 99px; }

/* ─── Alert flash ─────────────────────────────────────────────────────── */
.sync-alert         { background: rgba(34,197,94,.1); border: 1px solid rgba(34,197,94,.3); color: #86efac;
                       border-radius: 10px; padding: 12px 18px; margin-bottom: 20px; font-size: .88rem; }

/* ─── Refresh indicator ───────────────────────────────────────────────── */
.refresh-dot        { width: 8px; height: 8px; border-radius: 50%; background: var(--sync-success);
                       animation: pulse 1.5s infinite; display: inline-block; margin-right: 6px; }
@keyframes pulse    { 0%,100% { opacity: 1; } 50% { opacity: .3; } }

/* ─── Section title ───────────────────────────────────────────────────── */
.sync-section-title { font-size: .7rem; font-weight: 700; color: var(--sync-dim); text-transform: uppercase;
                       letter-spacing: 1px; margin: 0 0 10px; }

/* ─── Versión publicada ───────────────────────────────────────────────── */
.pub-actual {
    display: flex; flex-wrap: wrap; gap: 12px 20px; align-items: center;
    padding: 12px 14px; margin: 0 0 14px;
    background: #0f172a; border: 1px solid var(--sync-border); border-radius: 10px;
}
.pub-badge {
    display: inline-flex; align-items: center; gap: 8px;
    padding: 6px 12px; border-radius: 999px;
    background: rgba(34,197,94,.12); border: 1px solid rgba(34,197,94,.35);
    color: #86efac; font-weight: 800; font-size: .95rem;
}
.pub-badge.empty {
    background: rgba(148,163,184,.1); border-color: rgba(148,163,184,.3); color: #94a3b8;
}
.pub-meta { color: var(--sync-dim); font-size: .82rem; line-height: 1.45; }
.pub-meta strong { color: var(--sync-text); font-weight: 600; }
.pub-notes { color: #cbd5e1; font-size: .82rem; max-width: 420px; }
</style>
@endpush

@section('content')
<div class="sync-wrap">

    {{-- Header --}}
    <div class="sync-header">
        <span style="font-size:2rem;">⚡</span>
        <div>
            <h1>Control Remoto de Sincronizadores</h1>
            <p>
                <span class="refresh-dot"></span>
                Actualizando cada 30 s &nbsp;|&nbsp;
                {{ now()->format('d/m/Y H:i:s') }}
            </p>
        </div>
    </div>

    {{-- Flash success --}}
    @if(session('success'))
        <div class="sync-alert">✅ {{ session('success') }}</div>
    @endif

    {{-- ── Tarjetas de sincronizadores ─────────────────────────────── --}}
    @php
        $esAdmin = (bool) auth()->user()?->isAdmin();
        $pub = $publicacion ?? ['publicado' => false, 'version' => null, 'siguiente' => '1.0.0'];
        $verPublicada = ! empty($pub['publicado']) ? (string) $pub['version'] : null;
        $heartbeatsOrden = $heartbeats->sortByDesc(fn ($h) => $h->es_activo ? 1 : 0)->values();
        $nOnline = $heartbeats->filter(fn ($h) => $h->es_activo)->count();
        $nOffline = $heartbeats->count() - $nOnline;
        $nAlDia = $verPublicada
            ? $heartbeats->filter(fn ($h) => (string) ($h->version ?? '') === $verPublicada)->count()
            : 0;
        $modulosHb = [
            'sync_stock' => 'Stock',
            'sync_precios' => 'Precios',
            'sync_cobranzas' => 'Cobranzas',
            'sync_compras' => 'Compras',
        ];
    @endphp
    <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
        <p class="sync-section-title" style="margin:0;">Sincronizadores</p>
        <div class="hb-summary" id="hb-summary">
            <span class="hb-sum-pill ok"><strong id="hb-n-online">{{ $nOnline }}</strong> activos</span>
            <span class="hb-sum-pill bad"><strong id="hb-n-offline">{{ $nOffline }}</strong> offline</span>
            @if($verPublicada)
                <span class="hb-sum-pill ver">Publicada <strong>v{{ $verPublicada }}</strong> · <span id="hb-n-aldia">{{ $nAlDia }}</span> al día</span>
            @endif
        </div>
    </div>
    <div class="hb-grid" id="hb-grid" data-ver-publicada="{{ $verPublicada }}">
        @forelse($heartbeatsOrden as $hb)
            @php
                $online = $hb->es_activo;
                $statusCls = $online ? 'online' : 'offline';
                $meta = $hb->metadata ?? [];
                $ver = trim((string) ($hb->version ?? ''));
                if ($ver === '') {
                    $verCls = 'unk';
                } elseif ($verPublicada && $ver === $verPublicada) {
                    $verCls = 'ok';
                } elseif ($verPublicada) {
                    $verCls = 'old';
                } else {
                    $verCls = '';
                }
            @endphp
            <div class="hb-card {{ $statusCls }}" data-sede="{{ $hb->sede }}">
                <div class="hb-top">
                    <span class="hb-sede">{{ $hb->sede }}</span>
                    <span class="hb-badge {{ $statusCls }}">{{ $online ? 'Activo' : 'Offline' }}</span>
                </div>
                <div class="hb-rows">
                    <div class="hb-row">
                        <span class="k">Último pulso</span>
                        <span class="v hb-tiempo">{{ $hb->tiempo }}</span>
                    </div>
                    <div class="hb-row">
                        <span class="k">IP</span>
                        <span class="v hb-ip">{{ $hb->ip_address ?? '—' }}</span>
                    </div>
                    <div class="hb-row">
                        <span class="k">Versión</span>
                        <span class="v">
                            <span class="hb-ver {{ $verCls }}" data-version="{{ $ver }}">
                                {{ $ver !== '' ? 'v'.$ver : '—' }}
                                @if($verCls === 'old') · desactualizada @endif
                                @if($verCls === 'ok') · al día @endif
                            </span>
                        </span>
                    </div>
                </div>
                <div class="hb-modules">
                    @foreach($modulosHb as $key => $lbl)
                        <span class="hb-mod {{ ($meta[$key] ?? true) ? 'on' : 'off' }}" data-mod="{{ $key }}">{{ $lbl }}</span>
                    @endforeach
                </div>
            </div>
        @empty
            <div style="color:var(--sync-dim); font-size:.9rem; padding:16px 0; grid-column:1/-1;">
                Sin sincronizadores registrados aún. En cuanto uno inicie, aparecerá aquí automáticamente.
            </div>
        @endforelse
    </div>

    {{-- ── Publicar versión del escritorio ─────────────────────────── --}}
    @if($esAdmin)
    <div class="cmd-form-box" style="margin-bottom:20px;">
        <h2>Versión del sincronizador</h2>
        <p style="margin:0 0 12px;color:var(--sync-dim);font-size:.85rem;">
            La versión publicada se mantiene hasta que subas otra. Las sedes la reciben con «Actualizar» en la app.
        </p>

        <div class="pub-actual">
            @if(!empty($pub['publicado']))
                <span class="pub-badge">v{{ $pub['version'] }} publicada</span>
                <div class="pub-meta">
                    @if(!empty($pub['published_at']))
                        <strong>Desde:</strong> {{ \Carbon\Carbon::parse($pub['published_at'])->format('d/m/Y H:i') }}
                    @endif
                    @if(!empty($pub['published_by']))
                        · <strong>Por:</strong> {{ $pub['published_by'] }}
                    @endif
                    @if(!empty($pub['size']))
                        · <strong>Tamaño:</strong> {{ number_format(((int) $pub['size']) / 1048576, 1) }} MB
                    @endif
                    @if(!empty($pub['notes']))
                        <div class="pub-notes" style="margin-top:4px;">{{ $pub['notes'] }}</div>
                    @endif
                </div>
            @else
                <span class="pub-badge empty">Sin paquete publicado</span>
                <div class="pub-meta">Aún no hay <code>WinSyncService.exe</code> en el servidor. Sube el primero abajo.</div>
            @endif
        </div>

        <p style="margin:0 0 10px;color:var(--sync-dim);font-size:.8rem;font-weight:700;text-transform:uppercase;letter-spacing:.4px;">
            Subir nueva versión
        </p>
        <form method="POST" action="{{ route('admin.sync.publish') }}" enctype="multipart/form-data">
            @csrf
            <div class="cmd-row">
                <div class="cmd-field">
                    <label>Nueva versión</label>
                    <input type="text" name="version" class="cmd-select" placeholder="{{ $pub['siguiente'] ?? '1.0.0' }}" required
                           pattern="\d+\.\d+\.\d+" value="{{ old('version', $pub['siguiente'] ?? '1.0.0') }}"
                           style="min-width:120px;" title="Se sugiere la siguiente; la actual sigue vigente hasta publicar.">
                </div>
                <div class="cmd-field" style="flex:1;min-width:220px;">
                    <label>Notas</label>
                    <input type="text" name="notes" class="cmd-select" style="width:100%;"
                           placeholder="Qué cambia en esta versión" value="{{ old('notes') }}">
                </div>
                <div class="cmd-field">
                    <label>Paquete (.exe o .zip)</label>
                    <input type="file" name="paquete" accept=".exe,.zip" required
                           style="color:var(--sync-text);font-size:.82rem;max-width:240px;">
                </div>
                <button type="submit" class="cmd-btn">Publicar</button>
            </div>
            @error('paquete')
                <p style="color:var(--sync-danger);font-size:.82rem;margin-top:8px;">{{ $message }}</p>
            @enderror
            @error('version')
                <p style="color:var(--sync-danger);font-size:.82rem;margin-top:8px;">{{ $message }}</p>
            @enderror
        </form>
    </div>
    @endif

    {{-- ── Formulario de comando ───────────────────────────────────── --}}
    <div class="cmd-form-box">
        <h2>🎮 Enviar Comando Remoto</h2>
        <form method="POST" action="{{ route('admin.sync.command') }}" id="cmd-form">
            @csrf
            <div class="cmd-row">
                <div class="cmd-field">
                    <label>Sede destino</label>
                    <select name="sede" class="cmd-select" required id="cmd-sede">
                        <option value="">— Seleccionar —</option>
                        @if($heartbeats->isNotEmpty())
                            @foreach($heartbeats as $hb)
                                <option value="{{ $hb->sede }}">
                                    {{ $hb->sede }} {{ $hb->es_activo ? '🟢' : '🔴' }}
                                </option>
                            @endforeach
                        @else
                            {{-- Fallback: sedes del historial de cobranzas --}}
                            @foreach($sedesFallback as $sede)
                                <option value="{{ $sede }}">{{ $sede }}</option>
                            @endforeach
                        @endif
                    </select>
                </div>
                <div class="cmd-field">
                    <label>Módulo a ejecutar</label>
                    <select name="comando" class="cmd-select" required>
                        <option value="">— Seleccionar —</option>
                        @foreach($opciones as $val => $lbl)
                            <option value="{{ $val }}">{{ $lbl }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="cmd-btn" id="cmd-submit">
                    Enviar ▶
                </button>
            </div>
            @if($errors->any())
                <p style="color:var(--sync-danger); font-size:.82rem; margin-top:8px;">
                    {{ $errors->first() }}
                </p>
            @endif
        </form>
    </div>

    {{-- ── Historial de comandos ────────────────────────────────────── --}}
    <div class="hist-box">
        <h2>
            <span>📋 Historial de Comandos</span>
            <span style="font-size:.75rem; color:var(--sync-dim); font-weight:400;">Últimos 30</span>
        </h2>
        <div id="hist-table-wrap">
            @include('admin.sync._tabla_comandos', ['comandos' => $comandos])
        </div>
    </div>

</div>
@endsection

@push('scripts')
<script>
// ── Auto-refresh via Ajax cada 30 s ────────────────────────────────────
const STATUS_URL = "{{ route('admin.sync.status') }}";
const CSRF       = document.querySelector('meta[name="csrf-token"]').content;

function refreshStatus() {
    fetch(STATUS_URL, { headers: { 'X-CSRF-TOKEN': CSRF } })
        .then(r => r.json())
        .then(data => {
            updateHeartbeats(data.heartbeats);
            updateHistorial(data.comandos);
        })
        .catch(() => {});
}

function updateHeartbeats(heartbeats) {
    const verPub = document.getElementById('hb-grid')?.dataset.verPublicada || '';
    let nOnline = 0, nOffline = 0, nAlDia = 0;

    heartbeats.forEach(h => {
        const card = document.querySelector(`.hb-card[data-sede="${h.sede}"]`);
        if (!card) return;
        const online = !!h.es_activo;
        if (online) nOnline++; else nOffline++;

        card.className = `hb-card ${online ? 'online' : 'offline'}`;
        const badge = card.querySelector('.hb-badge');
        if (badge) {
            badge.className = `hb-badge ${online ? 'online' : 'offline'}`;
            badge.textContent = online ? 'Activo' : 'Offline';
        }
        const t = card.querySelector('.hb-tiempo');
        if (t && h.tiempo) t.textContent = h.tiempo;
        const ip = card.querySelector('.hb-ip');
        if (ip) ip.textContent = h.ip || '—';

        const verEl = card.querySelector('.hb-ver');
        const ver = (h.version || '').trim();
        if (verEl) {
            verEl.dataset.version = ver;
            let cls = 'unk', extra = '';
            if (!ver) {
                cls = 'unk';
            } else if (verPub && ver === verPub) {
                cls = 'ok'; extra = ' · al día'; nAlDia++;
            } else if (verPub) {
                cls = 'old'; extra = ' · desactualizada';
            } else {
                cls = '';
            }
            verEl.className = 'hb-ver ' + cls;
            verEl.textContent = (ver ? ('v' + ver) : '—') + extra;
        }

        if (h.metadata && typeof h.metadata === 'object') {
            card.querySelectorAll('.hb-mod[data-mod]').forEach(mod => {
                const key = mod.getAttribute('data-mod');
                const on = h.metadata[key] !== false;
                mod.className = 'hb-mod ' + (on ? 'on' : 'off');
            });
        }
    });

    const setN = (id, n) => { const el = document.getElementById(id); if (el) el.textContent = String(n); };
    setN('hb-n-online', nOnline);
    setN('hb-n-offline', nOffline);
    setN('hb-n-aldia', nAlDia);
}

function updateHistorial(comandos) {
    const wrap = document.getElementById('hist-table-wrap');
    if (!wrap || !comandos.length) return;

    const rows = comandos.map(c => `
        <tr>
            <td><strong style="color:var(--sync-accent)">${c.sede}</strong></td>
            <td>${c.label}</td>
            <td>
                <span class="estado-pill"
                      style="background:${c.color}22; color:${c.color}; border:1px solid ${c.color}44">
                    ${c.icon} ${c.estado}
                </span>
            </td>
            <td style="color:var(--sync-dim)">${c.solicitado_por || '—'}</td>
            <td style="color:var(--sync-dim)">${c.created_at}</td>
            <td style="color:var(--sync-dim)">${c.ejecutado_at || '—'}</td>
            <td style="color:${c.estado === 'error' ? 'var(--sync-danger)' : 'var(--sync-dim)'}; font-size:.75rem; max-width:200px; word-break:break-word">
                ${c.mensaje || ''}
            </td>
        </tr>`).join('');

    wrap.innerHTML = `
        <table class="hist-table">
            <thead>
                <tr>
                    <th>Sede</th><th>Módulo</th><th>Estado</th>
                    <th>Solicitado por</th><th>Enviado</th><th>Ejecutado</th><th>Resultado</th>
                </tr>
            </thead>
            <tbody>${rows}</tbody>
        </table>`;
}

// Confirmar antes de enviar
document.getElementById('cmd-form').addEventListener('submit', function(e) {
    const sede    = document.getElementById('cmd-sede').value;
    const btn     = document.getElementById('cmd-submit');
    if (!sede) return;
    btn.disabled    = true;
    btn.textContent = 'Enviando...';
});

// Arrancar polling
setInterval(refreshStatus, 30000);
</script>
@endpush
