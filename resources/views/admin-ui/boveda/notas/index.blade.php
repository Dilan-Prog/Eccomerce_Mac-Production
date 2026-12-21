@extends('admin-ui.layouts.master')

@section('title', 'Bóveda · Notas')

@php
    $puedeCrear = auth()->user()?->canPerform('boveda', 'create');
    $acciones = '';
    if ($pendientes > 0) {
        $acciones .= '<a href="' . e(route('admin.boveda.propuestas.index')) . '" class="au-btn"><i class="fas fa-inbox"></i> '
            . e($pendientes) . ' ' . ($pendientes === 1 ? 'propuesta pendiente' : 'propuestas pendientes') . '</a>';
    }
    $configTabla = [
        'tableData' => route('admin.boveda.notas.table-data'),
        'notaBase' => url('admin/boveda/notas'),
        'crear' => route('admin.boveda.notas.create'),
        'carpetas' => $carpetas,
    ];
    if ($puedeCrear) {
        $acciones .= '<a href="' . e(route('admin.boveda.notas.create')) . '" class="au-btn au-btn-primary" id="bv-nueva-nota"><i class="fas fa-plus"></i> Nueva nota</a>';
    }
@endphp

@section('content')
    @include('admin-ui.layouts.page-header', [
        'title' => 'Notas de la Bóveda',
        'subtitle' => 'Documentación que usa el agente de WhatsApp (clientes) y la base técnica de equipos y manuales.',
        'breadcrumbs' => [
            ['label' => 'Escritorio', 'url' => route('admin.dashboard')],
            ['label' => 'Bóveda'],
            ['label' => 'Notas'],
        ],
        'actions' => $acciones,
    ])

    <div class="bv-filtros" role="group" aria-label="Filtros de notas">
        <label class="bv-filtro">
            <span>Bóveda</span>
            <select id="bv-filtro-boveda" class="au-select">
                <option value="">Todas</option>
                <option value="clientes">Clientes</option>
                <option value="tecnica">Técnica</option>
            </select>
        </label>
        <label class="bv-filtro">
            <span>Carpeta</span>
            <select id="bv-filtro-carpeta" class="au-select">
                <option value="">Todas las carpetas</option>
            </select>
        </label>
        <label class="bv-filtro">
            <span>Tipo</span>
            <select id="bv-filtro-tipo" class="au-select">
                <option value="">Todos los tipos</option>
                @foreach ($tipos as $tipo)
                    <option value="{{ $tipo }}">{{ $tipo }}</option>
                @endforeach
                <option value="(sin tipo)">(sin tipo)</option>
            </select>
        </label>
        <label class="bv-filtro">
            <span>Sensibles</span>
            <select id="bv-filtro-sensible" class="au-select">
                <option value="">Todas</option>
                <option value="si">Solo sensibles</option>
                <option value="no">Sin sensibles</option>
            </select>
        </label>
    </div>

    <div id="bv-notas-tabla"></div>
@endsection

@push('styles')
    <link rel="stylesheet" href="{{ asset('admin-ui/css/components/boveda.css') }}?v={{ filemtime(public_path('admin-ui/css/components/boveda.css')) }}">
@endpush

@push('scripts')
    <script src="{{ asset('admin-ui/js/table/column-types.js') }}"></script>
    <script src="{{ asset('admin-ui/js/table/bulk-actions.js') }}"></script>
    <script src="{{ asset('admin-ui/js/table/column-visibility.js') }}"></script>
    <script src="{{ asset('admin-ui/js/table/admin-table.js') }}"></script>
    <script>
        window.AU_BOVEDA_NOTAS = @json($configTabla);
    </script>
    <script src="{{ asset('admin-ui/js/boveda/notas.js') }}?v={{ filemtime(public_path('admin-ui/js/boveda/notas.js')) }}"></script>
@endpush
