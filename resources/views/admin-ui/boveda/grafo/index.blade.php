@extends('admin-ui.layouts.master')

@section('title', 'Bóveda · Grafo')

@push('styles')
    <link rel="stylesheet" href="{{ asset('admin-ui/css/components/boveda-grafo.css') }}?v={{ filemtime(public_path('admin-ui/css/components/boveda-grafo.css')) }}">
@endpush

@section('content')
    @include('admin-ui.layouts.page-header', [
        'title' => 'Grafo de la Bóveda',
        'subtitle' => 'Cómo se enlazan las notas entre sí. Clic en una nota para ver sus datos; doble clic para centrar el grafo en ella.',
        'breadcrumbs' => [
            ['label' => 'Escritorio', 'url' => route('admin.dashboard')],
            ['label' => 'Bóveda', 'url' => route('admin.boveda.index')],
            ['label' => 'Grafo'],
        ],
    ])

    <section class="au-card" aria-label="Filtros del grafo">
        <div class="au-card-body">
            <div class="bg-toolbar">
                <div class="au-field">
                    <label class="au-label" for="bg-boveda">Bóveda</label>
                    <select class="au-select" id="bg-boveda"></select>
                </div>
                <div class="au-field">
                    <label class="au-label" for="bg-carpeta">Carpeta</label>
                    <select class="au-select" id="bg-carpeta"></select>
                </div>
                <div class="au-field">
                    <label class="au-label" for="bg-tipo">Tipo</label>
                    <select class="au-select" id="bg-tipo"></select>
                </div>
                <div class="au-field">
                    <label class="au-label" for="bg-max-nodos">Máx. notas</label>
                    <select class="au-select" id="bg-max-nodos">
                        @foreach ([150, 400, 800, 1500] as $n)
                            <option value="{{ $n }}">{{ number_format($n) }}</option>
                        @endforeach
                    </select>
                </div>
                <label class="bg-check" for="bg-manuales">
                    <input type="checkbox" class="au-checkbox" id="bg-manuales">
                    Incluir texto de manuales
                </label>
                <div class="au-field bg-buscador">
                    <label class="au-label" for="bg-buscar">Buscar nota y centrar</label>
                    <input type="search" class="au-input" id="bg-buscar" placeholder="Título de la nota…" autocomplete="off"
                           role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="bg-sugerencias">
                    <ul class="bg-sugerencias" id="bg-sugerencias" role="listbox" hidden></ul>
                </div>
            </div>

            <div class="bg-subbar">
                <span id="bg-stats" aria-live="polite">Cargando…</span>
                <span class="bg-centro-chip" id="bg-centro-chip" hidden>
                    <i class="fas fa-bullseye" aria-hidden="true"></i>
                    <span class="bg-centro-titulo" id="bg-centro-titulo"></span>
                    <label class="au-label" for="bg-profundidad" style="margin:0">Profundidad</label>
                    <select class="au-select" id="bg-profundidad" style="height:26px;padding:0 6px;width:auto">
                        <option value="1">1</option>
                        <option value="2">2</option>
                    </select>
                    <button type="button" id="bg-centro-quitar" title="Quitar centro" aria-label="Quitar centro"><i class="fas fa-times"></i></button>
                </span>
                <div class="bg-acciones">
                    <button type="button" class="au-btn au-btn-sm" id="bg-recargar" title="Recargar"><i class="fas fa-sync-alt"></i></button>
                    <button type="button" class="au-btn au-btn-sm" id="bg-zoom-menos" title="Alejar" aria-label="Alejar"><i class="fas fa-search-minus"></i></button>
                    <button type="button" class="au-btn au-btn-sm" id="bg-zoom-mas" title="Acercar" aria-label="Acercar"><i class="fas fa-search-plus"></i></button>
                    <button type="button" class="au-btn au-btn-sm" id="bg-ajustar" title="Ajustar a la pantalla"><i class="fas fa-expand"></i> Ajustar</button>
                    <button type="button" class="au-btn au-btn-sm" id="bg-png" title="Descargar imagen PNG"><i class="fas fa-image"></i> PNG</button>
                </div>
            </div>
            <div class="bg-aviso" id="bg-aviso" role="status" hidden></div>
        </div>
    </section>

    <div class="bg-area">
        <div class="bg-lienzo-wrap">
            <div class="bg-lienzo" id="bg-lienzo" aria-label="Grafo de notas"></div>
            <div class="bg-cargando" id="bg-cargando"><i class="fas fa-circle-notch fa-spin"></i> Cargando grafo…</div>
            <ul class="bg-leyenda" id="bg-leyenda" aria-label="Leyenda por tipo"></ul>
        </div>

        <aside class="bg-panel" id="bg-panel" aria-label="Nota seleccionada">
            <div class="bg-panel-vacio" id="bg-panel-vacio">
                <p style="margin:0">Selecciona una nota del grafo para ver sus datos.</p>
                <p class="bg-ayuda">
                    El tamaño indica cuántas conexiones tiene; el color, su tipo. Borde punteado rojo = nota sensible.
                    Línea punteada = enlace desde el frontmatter. Las páginas de manuales se ocultan salvo que actives
                    “Incluir texto de manuales”.
                </p>
            </div>
            <div class="bg-panel-info" id="bg-panel-info" hidden>
                <h2 class="bg-p-titulo" id="bg-p-titulo"></h2>
                <div class="bg-p-badges" id="bg-p-badges"></div>
                <dl class="bg-p-datos">
                    <dt>Carpeta</dt><dd id="bg-p-carpeta"></dd>
                    <dt>Conexiones</dt><dd id="bg-p-grado"></dd>
                </dl>
                <div class="bg-p-botones">
                    <a class="au-btn au-btn-primary au-btn-sm" id="bg-p-abrir" href="#"><i class="fas fa-external-link-alt"></i> Abrir nota</a>
                    <button type="button" class="au-btn au-btn-sm" id="bg-p-centrar"><i class="fas fa-bullseye"></i> Centrar aquí</button>
                </div>
                <div class="bg-p-sub">Enlaza a</div>
                <ul class="bg-p-lista" id="bg-p-salientes"></ul>
                <div class="bg-p-sub">Enlazada desde</div>
                <ul class="bg-p-lista" id="bg-p-entrantes"></ul>
            </div>
        </aside>
    </div>
@endsection

@push('scripts')
    <script src="https://cdn.jsdelivr.net/npm/cytoscape@3.30.2/dist/cytoscape.min.js" crossorigin="anonymous"></script>
    <script>
        window.AU_BOVEDA_GRAFO = @json($grafo, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    </script>
    <script src="{{ asset('admin-ui/js/boveda/grafo.js') }}?v={{ filemtime(public_path('admin-ui/js/boveda/grafo.js')) }}"></script>
@endpush
