@extends('admin-ui.layouts.master')

{{--
    Editor de notas de la Bóveda (crear y editar). Lo maneja public/admin-ui/js/boveda/editor.js
    con window.AU_BOVEDA_EDITOR ($config, armado en BovedaNotaController::configEditor()).
    Las notas texto-manual se muestran solo para leer, con el visor de páginas.
--}}

@php
    $esManual = $nota && $nota->tipo === \App\Services\Boveda\NotaParser::TIPO_TEXTO_MANUAL;
    $archivada = $nota && $nota->estado === \App\Models\BovedaNota::ESTADO_ARCHIVADA;
    $puedeEditar = (bool) $config['puedeEditar'];
    $editable = $nota ? ($puedeEditar && !$esManual && !$archivada) : (bool) $config['puedeCrear'];
    $titulo = $nota ? $nota->titulo : 'Nueva nota';
    $esClientes = $boveda === \App\Models\BovedaNota::BOVEDA_CLIENTES;
@endphp

@section('title', $titulo . ' — Bóveda')

@section('content')
    <div class="au-page-header bv-editor-header">
        <div>
            <div class="au-breadcrumb">
                <a href="{{ route('admin.dashboard') }}">Escritorio</a>
                <span class="au-breadcrumb-sep">/</span>
                <a href="{{ route('admin.boveda.index') }}">Bóveda</a>
                <span class="au-breadcrumb-sep">/</span>
                <span class="au-breadcrumb-current">{{ $esClientes ? 'Clientes' : 'Técnica' }}</span>
            </div>
            <h1 class="au-page-title" data-bv-titulo>{{ $titulo }}</h1>
            <div class="bv-editor-meta">
                @if ($nota)
                    <span class="au-badge {{ $archivada ? 'au-badge-warning' : 'au-badge-success' }}" id="bv-estado"><span class="au-badge-dot"></span>{{ $archivada ? 'Archivada' : 'Activa' }}</span>
                    <span class="au-mono" id="bv-version" title="Versión actual">v{{ $nota->version }}</span>
                    @if ($nota->sensible)
                        <span class="au-badge au-badge-critical"><span class="au-badge-dot"></span>Sensible (la API no la devuelve)</span>
                    @elseif (!$nota->indexar)
                        <span class="au-badge au-badge-warning"><span class="au-badge-dot"></span>No indexable</span>
                    @endif
                    @if ($nota->tipo)
                        <span class="au-badge au-badge-info"><span class="au-badge-dot"></span>{{ $nota->tipo }}</span>
                    @endif
                    @if ($nota->orden !== null)
                        <span class="bv-muted">orden {{ $nota->orden }}</span>
                    @endif
                @else
                    <span class="bv-muted">Se guardará como versión 1.</span>
                @endif
                <span class="bv-sucio" id="bv-sucio" hidden>● Cambios sin guardar</span>
            </div>
        </div>
        <div class="au-page-header-actions">
            <a href="{{ route('admin.boveda.index') }}" class="au-btn">Volver</a>
            @if ($nota && $puedeEditar)
                @if ($archivada)
                    <button type="button" class="au-btn" id="bv-restaurar"><i class="fas fa-undo"></i> Restaurar</button>
                @else
                    <button type="button" class="au-btn" id="bv-archivar"><i class="fas fa-archive"></i> Archivar</button>
                @endif
            @endif
            @if ($editable)
                <button type="button" class="au-btn au-btn-primary" id="bv-guardar" title="Ctrl + S"><i class="fas fa-save"></i> Guardar</button>
            @endif
        </div>
    </div>

    @if ($esManual)
        <div class="bv-aviso bv-aviso-info">Este es el texto extraído de un manual: en el panel solo se lee. Para corregirlo, cambia el archivo en Obsidian y vuelve a importar.</div>
    @elseif ($archivada)
        <div class="bv-aviso bv-aviso-warning">La nota está archivada: la API no la devuelve. Restáurala para editarla.</div>
    @elseif ($nota && !$puedeEditar)
        <div class="bv-aviso bv-aviso-info">Tu rol solo puede ver las notas de la Bóveda.</div>
    @endif

    <div class="au-card bv-ruta-card">
        <div class="au-card-body bv-ruta-fila">
            @if (!$nota)
                <label class="au-field bv-ruta-boveda">
                    <span class="au-label">Bóveda</span>
                    <select id="bv-boveda" class="au-select">
                        <option value="clientes" @selected($esClientes)>Clientes</option>
                        <option value="tecnica" @selected(!$esClientes)>Técnica</option>
                    </select>
                </label>
            @endif
            <label class="au-field bv-ruta-campo">
                <span class="au-label">Ruta <small class="bv-muted">(carpeta/Nombre, sin .md; el nombre es lo que resuelve los [[enlaces]])</small></span>
                <input type="text" id="bv-ruta" class="au-input au-mono" maxlength="600" autocomplete="off" spellcheck="false"
                       placeholder="{{ $esClientes ? '20 Situaciones/Nueva situación' : '10 Equipos/Marca Modelo' }}">
            </label>
        </div>
    </div>

    <div class="bv-editor">
        <div class="bv-editor-col">
            <section class="au-card">
                <div class="au-card-header"><h2 class="au-card-title">Propiedades</h2></div>
                <div class="au-card-body">
                    <div class="bv-fm-grid">
                        <label class="au-field">
                            <span class="au-label">Tipo</span>
                            <input type="text" id="bv-fm-tipo" class="au-input" list="bv-tipos" autocomplete="off">
                            <datalist id="bv-tipos">
                                @foreach ($config['tipos'] as $tipo)
                                    <option value="{{ $tipo }}"></option>
                                @endforeach
                            </datalist>
                        </label>
                        @if ($esClientes)
                            <div class="au-field bv-fm-ancho">
                                <span class="au-label">Aplica a</span>
                                <div class="bv-chips" id="bv-fm-aplica">
                                    <input type="text" id="bv-fm-aplica-input" class="bv-chips-input" list="bv-aplica-lista" placeholder="Escribe y presiona Enter" autocomplete="off">
                                </div>
                                <datalist id="bv-aplica-lista">
                                    @foreach ($config['aplica'] as $valor)
                                        <option value="{{ $valor }}"></option>
                                    @endforeach
                                </datalist>
                            </div>
                            <label class="bv-check">
                                <input type="checkbox" id="bv-fm-pasar" class="au-checkbox">
                                <span>Pasar a humano</span>
                            </label>
                        @else
                            <label class="au-field"><span class="au-label">Marca</span><input type="text" id="bv-fm-marca" class="au-input" autocomplete="off"></label>
                            <label class="au-field"><span class="au-label">Modelo</span><input type="text" id="bv-fm-modelo" class="au-input" autocomplete="off"></label>
                            <label class="au-field"><span class="au-label">Código</span><input type="text" id="bv-fm-codigo" class="au-input" autocomplete="off"></label>
                            <label class="au-field"><span class="au-label">Estado comercial</span><input type="text" id="bv-fm-estado_comercial" class="au-input" autocomplete="off"></label>
                        @endif
                    </div>
                    <details class="bv-yaml" @if (!$nota) open @endif>
                        <summary>Frontmatter completo (YAML)</summary>
                        <textarea id="bv-yaml" class="au-textarea bv-mono" rows="6" spellcheck="false" aria-label="Frontmatter YAML"></textarea>
                        <div class="au-help-text">Los campos de arriba y este YAML se sincronizan. Sin las líneas <code>---</code>.</div>
                    </details>
                </div>
            </section>

            <section class="au-card bv-cuerpo-card">
                <div class="au-card-header">
                    <h2 class="au-card-title">Contenido</h2>
                    <span class="bv-muted">Markdown de Obsidian · escribe <code>[[</code> para enlazar otra nota</span>
                </div>
                <div class="au-card-body bv-cuerpo">
                    <textarea id="bv-contenido" class="au-textarea bv-mono bv-textarea-cuerpo" spellcheck="false" aria-label="Contenido de la nota"></textarea>
                    <ul class="bv-sugerencias" id="bv-sugerencias" role="listbox" hidden></ul>
                </div>
            </section>
        </div>

        <div class="bv-editor-col">
            <section class="au-card bv-preview-card">
                <div class="au-card-header"><h2 class="au-card-title">Vista previa</h2></div>
                <div class="au-card-body">
                    <div class="bv-preview" id="bv-preview" aria-live="polite"></div>
                </div>
            </section>
        </div>
    </div>

    @if ($esManual)
        <section class="au-card bv-paginas-card">
            <div class="au-card-header">
                <h2 class="au-card-title">Páginas del manual</h2>
                <span class="bv-muted" id="bv-pag-info"></span>
            </div>
            <div class="au-card-body">
                <div class="bv-pag-nav">
                    <button type="button" class="au-btn au-btn-sm" id="bv-pag-prev"><i class="fas fa-chevron-left"></i> Anteriores</button>
                    <label class="bv-pag-ir">Desde la página
                        <input type="number" min="1" id="bv-pag-desde" class="au-input" value="1">
                    </label>
                    <button type="button" class="au-btn au-btn-sm" id="bv-pag-ir">Ir</button>
                    <button type="button" class="au-btn au-btn-sm" id="bv-pag-next">Siguientes <i class="fas fa-chevron-right"></i></button>
                </div>
                <div id="bv-paginas" class="bv-paginas"></div>
            </div>
        </section>
    @endif

    @if ($nota)
        <div class="bv-paneles">
            <section class="au-card">
                <div class="au-card-header"><h2 class="au-card-title">Historial de versiones</h2></div>
                <div class="au-card-body">
                    <ul class="bv-versiones" id="bv-versiones"><li class="bv-muted">Cargando…</li></ul>
                </div>
            </section>
            <section class="au-card">
                <div class="au-card-header"><h2 class="au-card-title">Enlaces</h2></div>
                <div class="au-card-body bv-enlaces">
                    <div>
                        <h3 class="bv-subtitulo">Salientes</h3>
                        <ul id="bv-enlaces-salientes"></ul>
                    </div>
                    <div>
                        <h3 class="bv-subtitulo">Entrantes</h3>
                        <ul id="bv-enlaces-entrantes"></ul>
                    </div>
                </div>
            </section>
        </div>
        <section class="au-card bv-version-vista" id="bv-version-vista" hidden></section>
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
        window.AU_BOVEDA_EDITOR = @json($config);
    </script>
    <script src="{{ asset('admin-ui/js/boveda/editor.js') }}?v={{ filemtime(public_path('admin-ui/js/boveda/editor.js')) }}"></script>
@endpush
