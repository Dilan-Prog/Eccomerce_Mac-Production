@extends('admin-ui.layouts.master')

@section('title', 'Bóveda · Tokens API')

@push('styles')
    <link rel="stylesheet" href="{{ asset('admin-ui/css/components/boveda-herramientas.css') }}?v={{ filemtime(public_path('admin-ui/css/components/boveda-herramientas.css')) }}">
@endpush

@section('content')
    @include('admin-ui.layouts.page-header', [
        'title' => 'Bóveda — Tokens de la API',
        'subtitle' => 'Accesos de n8n a /api/boveda/*. El token completo se muestra una sola vez, al crearlo.',
        'breadcrumbs' => [
            ['label' => 'Escritorio', 'url' => route('admin.dashboard')],
            ['label' => 'Bóveda', 'url' => route('admin.boveda.index')],
            ['label' => 'Tokens API'],
        ],
    ])

    <div class="bv-herr-grid">
        @if ($puedeCrear)
            <section class="au-card" aria-labelledby="bv-token-crear-titulo">
                <div class="au-card-header">
                    <h2 class="au-card-title" id="bv-token-crear-titulo">Crear token</h2>
                </div>
                <div class="au-card-body">
                    <form id="bv-token-form" data-url="{{ route('admin.boveda.tokens.store') }}" novalidate>
                        <div class="au-field">
                            <label class="au-label" for="bv-token-nombre">Nombre<span class="au-required-mark">*</span></label>
                            <input type="text" class="au-input" id="bv-token-nombre" name="name" maxlength="200" placeholder="Ej. n8n Kommo (agente de clientes)" required>
                            <span class="au-help-text">Solo para identificarlo en la lista.</span>
                        </div>
                        <div class="au-field">
                            <label class="au-label" for="bv-token-scope">Permiso<span class="au-required-mark">*</span></label>
                            <select class="au-select" id="bv-token-scope" name="scope" required>
                                @foreach ($scopes as $valor => $etiqueta)
                                    <option value="{{ $valor }}">{{ $etiqueta }}</option>
                                @endforeach
                            </select>
                            <span class="au-help-text"><em>Solo lectura</em> alcanza para el agente. <em>Lectura y propuestas</em> además deja que n8n envíe propuestas de notas, que alguien revisa en el panel antes de aplicarlas.</span>
                        </div>
                        <div class="au-field">
                            <label class="au-label" for="bv-token-expira">Vence (opcional)</label>
                            <input type="date" class="au-input" id="bv-token-expira" name="expires_at" min="{{ now()->addDay()->format('Y-m-d') }}">
                            <span class="au-help-text">Vacío = no vence. Vence al final del día elegido.</span>
                        </div>
                        <div class="bv-herr-acciones">
                            <button type="submit" class="au-btn au-btn-primary"><i class="fas fa-key"></i> Crear token</button>
                        </div>
                    </form>
                </div>
            </section>
        @endif

        <section class="au-card" aria-labelledby="bv-token-ayuda-titulo">
            <div class="au-card-header">
                <h2 class="au-card-title" id="bv-token-ayuda-titulo">Cómo usarlo en n8n</h2>
            </div>
            <div class="au-card-body bv-herr-ayuda">
                <ol>
                    <li>En n8n crea una credencial <strong>Header Auth</strong>.</li>
                    <li>Nombre del header: <code>Authorization</code></li>
                    <li>Valor: <code>Bearer bv_xxxxxxxxxxxxxxxx.secreto</code> (la palabra <code>Bearer</code>, un espacio y el token completo).</li>
                    <li>Úsala en los nodos <strong>HTTP Request</strong> que llaman a estas rutas:</li>
                </ol>
                <table class="bv-herr-endpoints">
                    <tbody>
                        @foreach ($endpoints as [$metodo, $url, $descripcion, $scope])
                            <tr>
                                <td><span class="au-badge {{ $metodo === 'GET' ? 'au-badge-info' : 'au-badge-warning' }}">{{ $metodo }}</span></td>
                                <td>
                                    <code class="bv-herr-url">{{ $url }}</code>
                                    <div class="au-help-text">{{ $descripcion }}@if ($scope === 'propuestas') · requiere <em>Lectura y propuestas</em>@endif</div>
                                </td>
                                <td><button type="button" class="au-btn au-btn-sm" data-au-copy="{{ $url }}" title="Copiar URL"><i class="fas fa-copy"></i></button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="au-help-text">
                    Un token revocado o vencido responde <code>401</code>; uno de solo lectura que intenta proponer responde <code>403</code>.
                    En <code>clientes/notas</code>, activa <em>Always Output Data</em> en n8n (si no hay notas devuelve <code>[]</code>).
                </p>
            </div>
        </section>
    </div>

    <div id="bv-tokens-table"></div>
@endsection

@push('scripts')
    <script src="{{ asset('admin-ui/js/table/column-types.js') }}"></script>
    <script src="{{ asset('admin-ui/js/table/bulk-actions.js') }}"></script>
    <script src="{{ asset('admin-ui/js/table/column-visibility.js') }}"></script>
    <script src="{{ asset('admin-ui/js/table/admin-table.js') }}"></script>
    <script>
        window.AU_BOVEDA_TOKENS = {
            tableEl: '#bv-tokens-table',
            tableData: @json(route('admin.boveda.tokens.table-data')),
            initialFilter: @json(request('filter')),
        };
    </script>
    <script src="{{ asset('admin-ui/js/boveda/tokens.js') }}?v={{ filemtime(public_path('admin-ui/js/boveda/tokens.js')) }}"></script>
@endpush
