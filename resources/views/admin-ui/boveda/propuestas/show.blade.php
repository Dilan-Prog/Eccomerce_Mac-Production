@extends('admin-ui.layouts.master')

{{--
    Revisión de una propuesta de la IA: diferencias por línea (actual vs. propuesta), vista previa,
    contenido editable antes de aprobar y aprobar / rechazar con comentario.
    Lo maneja public/admin-ui/js/boveda/propuestas.js con window.AU_BOVEDA_PROPUESTA ($config).
--}}

@php
    $pendiente = $propuesta->estado === \App\Models\BovedaPropuesta::ESTADO_PENDIENTE;
    $puedeRevisar = (bool) $config['puedeRevisar'];
    $editable = $pendiente && $puedeRevisar && !$soloLectura;
    $tz = 'America/Mexico_City';
    $estadoBadge = match ($propuesta->estado) {
        \App\Models\BovedaPropuesta::ESTADO_APROBADA => ['Aprobada', 'au-badge-success'],
        \App\Models\BovedaPropuesta::ESTADO_RECHAZADA => ['Rechazada', 'au-badge-critical'],
        default => ['Pendiente', 'au-badge-warning'],
    };
    $contexto = $propuesta->contexto ? json_encode($propuesta->contexto, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
@endphp

@section('title', 'Propuesta: ' . $propuesta->titulo)

@section('content')
    @include('admin-ui.layouts.page-header', [
        'title' => $propuesta->titulo,
        'subtitle' => ($nota ? 'Cambio a una nota existente' : 'Nota nueva') . ' · Bóveda ' . ($propuesta->boveda === 'clientes' ? 'Clientes' : 'Técnica'),
        'breadcrumbs' => [
            ['label' => 'Escritorio', 'url' => route('admin.dashboard')],
            ['label' => 'Bóveda', 'url' => route('admin.boveda.index')],
            ['label' => 'Propuestas', 'url' => route('admin.boveda.propuestas.index')],
            ['label' => '#' . $propuesta->id],
        ],
    ])

    @if ($conflicto && $pendiente)
        <div class="bv-aviso bv-aviso-warning">
            La nota cambió desde que la IA hizo esta propuesta (la IA vio la versión {{ $propuesta->version_base }}; ahora va en la versión {{ $nota->version }}).
            Las diferencias de abajo son contra la versión actual. Puedes aprobarla igual, pero revisa que no se pierdan esos cambios.
        </div>
    @endif
    @if ($soloLectura && $pendiente)
        <div class="bv-aviso bv-aviso-critical">La nota destino no se puede editar desde el panel (texto de manual o archivada): esta propuesta solo se puede rechazar.</div>
    @endif

    <div class="bv-prop-info au-card">
        <div class="au-card-body">
            <dl class="bv-dl">
                <div><dt>Estado</dt><dd><span class="au-badge {{ $estadoBadge[1] }}"><span class="au-badge-dot"></span>{{ $estadoBadge[0] }}</span></dd></div>
                <div><dt>Recibida</dt><dd>{{ $propuesta->created_at?->copy()->timezone($tz)->format('d/m/Y H:i') }}</dd></div>
                <div><dt>Origen</dt><dd>{{ $propuesta->token?->name ?? '—' }}</dd></div>
                <div>
                    <dt>Nota</dt>
                    <dd>
                        @if ($nota)
                            <a href="{{ route('admin.boveda.notas.show', $nota->id) }}">{{ $nota->titulo }}</a>
                            <span class="bv-muted">v{{ $nota->version }}{{ $propuesta->version_base ? ' (la IA vio la v' . $propuesta->version_base . ')' : '' }}</span>
                        @else
                            <span class="bv-muted">Nueva</span>
                        @endif
                    </dd>
                </div>
                @if (!$pendiente)
                    <div><dt>Revisada</dt><dd>{{ $propuesta->revisor?->name ?? '—' }} · {{ $propuesta->revisado_at?->copy()->timezone($tz)->format('d/m/Y H:i') }}</dd></div>
                    @if ($propuesta->comentario_revision)
                        <div class="bv-dl-ancho"><dt>Comentario</dt><dd class="bv-pre-wrap">{{ $propuesta->comentario_revision }}</dd></div>
                    @endif
                @endif
                @if ($propuesta->motivo)
                    <div class="bv-dl-ancho"><dt>Motivo de la IA</dt><dd class="bv-pre-wrap">{{ $propuesta->motivo }}</dd></div>
                @endif
            </dl>
            @if ($contexto)
                <details class="bv-contexto">
                    <summary>Contexto (conversación que originó la propuesta)</summary>
                    <pre class="bv-pre">{{ $contexto }}</pre>
                </details>
            @endif
        </div>
    </div>

    @if (!$nota)
        <div class="au-card bv-ruta-card">
            <div class="au-card-body">
                <label class="au-field">
                    <span class="au-label">Ruta de la nota nueva</span>
                    <input type="text" id="bv-prop-ruta" class="au-input au-mono" maxlength="600" autocomplete="off" spellcheck="false">
                </label>
            </div>
        </div>
    @endif

    <section class="au-card">
        <div class="au-card-header">
            <h2 class="au-card-title">Diferencias</h2>
            <div class="bv-diff-modos" role="group" aria-label="Modo de diferencias">
                <span class="bv-muted" id="bv-prop-resumen"></span>
                <button type="button" class="au-btn au-btn-sm is-activo" data-bv-diff-modo="unificado">Unificado</button>
                <button type="button" class="au-btn au-btn-sm" data-bv-diff-modo="lado">Lado a lado</button>
            </div>
        </div>
        <div class="au-card-body">
            <div class="bv-diff-caja" id="bv-prop-diff"></div>
        </div>
    </section>

    <div class="bv-editor">
        <div class="bv-editor-col">
            <section class="au-card">
                <div class="au-card-header">
                    <h2 class="au-card-title">{{ $editable ? 'Contenido propuesto (puedes corregirlo)' : 'Contenido propuesto' }}</h2>
                    <button type="button" class="au-btn au-btn-sm" id="bv-prop-restablecer" hidden>Restablecer</button>
                </div>
                <div class="au-card-body">
                    <details class="bv-yaml">
                        <summary>Frontmatter (YAML)</summary>
                        <textarea id="bv-prop-yaml" class="au-textarea bv-mono" rows="5" spellcheck="false" aria-label="Frontmatter propuesto"></textarea>
                    </details>
                    <textarea id="bv-prop-contenido" class="au-textarea bv-mono bv-textarea-cuerpo" spellcheck="false" aria-label="Contenido propuesto"></textarea>
                </div>
            </section>
        </div>
        <div class="bv-editor-col">
            <section class="au-card bv-preview-card">
                <div class="au-card-header"><h2 class="au-card-title">Vista previa</h2></div>
                <div class="au-card-body"><div class="bv-preview" id="bv-prop-preview"></div></div>
            </section>
        </div>
    </div>

    @if ($pendiente && $puedeRevisar)
        <section class="au-card bv-revision">
            <div class="au-card-body">
                <label class="au-field">
                    <span class="au-label">Comentario de la revisión (opcional)</span>
                    <textarea id="bv-prop-comentario" class="au-textarea" rows="2" maxlength="5000"></textarea>
                </label>
                <div class="bv-revision-acciones">
                    <button type="button" class="au-btn au-btn-critical" id="bv-prop-rechazar"><i class="fas fa-times"></i> Rechazar</button>
                    @if (!$soloLectura)
                        <button type="button" class="au-btn au-btn-primary" id="bv-prop-aprobar"><i class="fas fa-check"></i> Aprobar</button>
                    @endif
                </div>
            </div>
        </section>
    @endif
@endsection

@push('styles')
    <link rel="stylesheet" href="{{ asset('admin-ui/css/components/boveda.css') }}?v={{ filemtime(public_path('admin-ui/css/components/boveda.css')) }}">
@endpush

@push('scripts')
    <script src="https://cdn.jsdelivr.net/npm/marked@12.0.2/marked.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/dompurify@3.1.6/dist/purify.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/diff@5.2.0/dist/diff.min.js"></script>
    <script>
        window.AU_BOVEDA_PROPUESTA = @json($config);
    </script>
    <script src="{{ asset('admin-ui/js/boveda/editor.js') }}?v={{ filemtime(public_path('admin-ui/js/boveda/editor.js')) }}"></script>
    <script src="{{ asset('admin-ui/js/boveda/propuestas.js') }}?v={{ filemtime(public_path('admin-ui/js/boveda/propuestas.js')) }}"></script>
@endpush
