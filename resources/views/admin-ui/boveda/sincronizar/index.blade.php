@extends('admin-ui.layouts.master')

@section('title', 'Bóveda · Sincronizar')

@push('styles')
    <link rel="stylesheet" href="{{ asset('admin-ui/css/components/boveda-herramientas.css') }}?v={{ filemtime(public_path('admin-ui/css/components/boveda-herramientas.css')) }}">
@endpush

@php
    $nombres = ['clientes' => 'Clientes (agente de ventas)', 'tecnica' => 'Técnica (equipos y manuales)'];
    $hayImportables = collect($bovedas)->contains(fn ($b) => $b['importable']);
@endphp

@section('content')
    @include('admin-ui.layouts.page-header', [
        'title' => 'Bóveda — Importar y exportar',
        'subtitle' => 'Sincroniza la documentación con las carpetas de Obsidian.',
        'breadcrumbs' => [
            ['label' => 'Escritorio', 'url' => route('admin.dashboard')],
            ['label' => 'Bóveda', 'url' => route('admin.boveda.index')],
            ['label' => 'Sincronizar'],
        ],
    ])

    <div class="bv-herr-grid">
        @foreach ($bovedas as $clave => $b)
            <section class="au-card" aria-labelledby="bv-sync-{{ $clave }}" data-bv-resumen="{{ $clave }}">
                <div class="au-card-header">
                    <h2 class="au-card-title" id="bv-sync-{{ $clave }}">{{ $nombres[$clave] ?? $clave }}</h2>
                    @if ($puedeExportar)
                        <a class="au-btn au-btn-sm" href="{{ route('admin.boveda.exportar', ['boveda' => $clave]) }}" data-bv-exportar="{{ $clave }}">
                            <i class="fas fa-file-archive"></i> Exportar a Obsidian (.zip)
                        </a>
                    @endif
                </div>
                <div class="au-card-body">
                    <dl class="bv-herr-cifras">
                        <div><dt>Notas activas</dt><dd data-k="activas">{{ number_format($b['activas']) }}</dd></div>
                        <div><dt>Archivadas</dt><dd data-k="archivadas">{{ number_format($b['archivadas']) }}</dd></div>
                        <div><dt>Sensibles</dt><dd data-k="sensibles">{{ number_format($b['sensibles']) }}</dd></div>
                        <div><dt>Páginas de manual</dt><dd data-k="paginas">{{ number_format($b['paginas']) }}</dd></div>
                        <div><dt>Enlaces rotos</dt><dd data-k="enlaces_rotos">{{ number_format($b['enlaces_rotos']) }}</dd></div>
                        <div>
                            <dt>Propuestas pendientes</dt>
                            <dd data-k="propuestas_pendientes">
                                @if ($b['propuestas_pendientes'] > 0)
                                    <a href="{{ route('admin.boveda.propuestas.index') }}">{{ number_format($b['propuestas_pendientes']) }}</a>
                                @else
                                    0
                                @endif
                            </dd>
                        </div>
                    </dl>
                    <p class="au-help-text bv-herr-ultima">
                        Última importación:
                        <strong data-k="ultima_importacion">{{ $b['ultima_importacion'] ? \Illuminate\Support\Carbon::parse($b['ultima_importacion'])->format('d/m/Y H:i') : 'nunca' }}</strong>
                    </p>
                    @if ($b['importable'])
                        <p class="au-help-text">Carpeta en el servidor: <code>{{ $b['ruta'] }}</code></p>
                    @else
                        <div class="bv-herr-aviso">
                            @if ($b['ruta_configurada'])
                                La carpeta configurada para esta bóveda no existe en el servidor.
                            @else
                                No hay carpeta configurada en el servidor
                                (<code>BOVEDA_RUTA_{{ strtoupper($clave) }}</code> en el <code>.env</code>).
                            @endif
                            Para importar, corre en el servidor:
                            <div class="bv-herr-comando">
                                <code>{{ $b['comando'] }}</code>
                                <button type="button" class="au-btn au-btn-sm" data-au-copy="{{ $b['comando'] }}" title="Copiar comando"><i class="fas fa-copy"></i></button>
                            </div>
                            y luego sin <code>--dry-run</code>.
                        </div>
                    @endif
                </div>
            </section>
        @endforeach
    </div>

    @if ($puedeImportar)
        <section class="au-card" aria-labelledby="bv-sync-importar-titulo">
            <div class="au-card-header">
                <h2 class="au-card-title" id="bv-sync-importar-titulo">Importar desde Obsidian</h2>
            </div>
            <div class="au-card-body">
                <form id="bv-importar-form" data-url="{{ route('admin.boveda.importar') }}" novalidate>
                    <div class="bv-herr-fila">
                        <div class="au-field">
                            <label class="au-label" for="bv-importar-boveda">Bóveda</label>
                            <select class="au-select" id="bv-importar-boveda" name="boveda" @disabled(!$hayImportables)>
                                @foreach ($bovedas as $clave => $b)
                                    <option value="{{ $clave }}" @disabled(!$b['importable'])>{{ $nombres[$clave] ?? $clave }}{{ $b['importable'] ? '' : ' — sin carpeta en el servidor' }}</option>
                                @endforeach
                            </select>
                        </div>
                        <label class="bv-herr-check">
                            <input type="checkbox" name="dry_run" value="1" checked @disabled(!$hayImportables)>
                            <span><strong>Solo simular</strong> (dry-run): lee y cuenta, no guarda nada.</span>
                        </label>
                        <label class="bv-herr-check">
                            <input type="checkbox" name="sobrescribir_panel" value="1" @disabled(!$hayImportables)>
                            <span><strong>Sobrescribir lo editado en la web.</strong> Sin esto, las notas cuya última versión vino del panel o de una propuesta se conservan y se reportan como conflicto.</span>
                        </label>
                    </div>
                    <div class="bv-herr-acciones">
                        <button type="submit" class="au-btn au-btn-primary" @disabled(!$hayImportables)><i class="fas fa-file-import"></i> Importar</button>
                        <span class="au-help-text" data-bv-estado></span>
                    </div>
                    @unless ($hayImportables)
                        <p class="au-help-text">Ninguna bóveda tiene carpeta en el servidor: usa el comando artisan que aparece arriba.</p>
                    @endunless
                </form>

                <div id="bv-importar-resultado" class="bv-herr-resultado" hidden></div>
            </div>
        </section>
    @endif
@endsection

@push('scripts')
    <script src="{{ asset('admin-ui/js/boveda/sincronizar.js') }}?v={{ filemtime(public_path('admin-ui/js/boveda/sincronizar.js')) }}"></script>
@endpush
