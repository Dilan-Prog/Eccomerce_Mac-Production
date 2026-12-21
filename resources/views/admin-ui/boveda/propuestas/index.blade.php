@extends('admin-ui.layouts.master')

@section('title', 'Bóveda · Propuestas de la IA')

@section('content')
    @include('admin-ui.layouts.page-header', [
        'title' => 'Propuestas de la IA',
        'subtitle' => 'Borradores que manda el agente (n8n) para crear o corregir notas. Nada cambia hasta que alguien los aprueba.',
        'breadcrumbs' => [
            ['label' => 'Escritorio', 'url' => route('admin.dashboard')],
            ['label' => 'Bóveda', 'url' => route('admin.boveda.index')],
            ['label' => 'Propuestas'],
        ],
    ])

    <div class="bv-filtros" role="group" aria-label="Filtros de propuestas">
        <label class="bv-filtro">
            <span>Bóveda</span>
            <select id="bv-filtro-boveda" class="au-select">
                <option value="">Todas</option>
                <option value="clientes">Clientes</option>
                <option value="tecnica">Técnica</option>
            </select>
        </label>
    </div>

    <div id="bv-propuestas-tabla"></div>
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
        window.AU_BOVEDA_PROPUESTAS = @json(['tableData' => route('admin.boveda.propuestas.table-data'), 'base' => url('admin/boveda/propuestas')]);
    </script>
    <script src="{{ asset('admin-ui/js/boveda/propuestas.js') }}?v={{ filemtime(public_path('admin-ui/js/boveda/propuestas.js')) }}"></script>
@endpush
