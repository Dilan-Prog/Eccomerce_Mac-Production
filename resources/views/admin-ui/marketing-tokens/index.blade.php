@extends('admin-ui.layouts.master')

@section('title', 'Integraciones · n8n')

@section('content')
    @include('admin-ui.layouts.page-header', [
        'title' => 'Integraciones — n8n',
        'subtitle' => 'Todos los tokens que usa n8n: Email Marketing, Atribución Google Ads y Bóveda. Cada token abre solo las rutas de su uso.',
        'breadcrumbs' => [
            ['label' => 'Escritorio', 'url' => route('admin.dashboard')],
            ['label' => 'Integraciones'],
            ['label' => 'n8n'],
        ],
        'actions' => '<button type="button" class="au-btn au-btn-primary" data-au-open-modal="' . e(json_encode([
            'title' => 'Crear token',
            'subtitle' => 'Nuevo acceso para n8n',
            'icon' => 'fas fa-key',
            'fragmentUrl' => route('admin.marketing-tokens.create-fragment'),
            'submitUrl' => route('admin.marketing-tokens.store'),
            'method' => 'POST',
        ])) . '">+ Crear Nuevo</button>',
    ])

    <div class="au-help-text" style="display:block;margin:-4px 0 16px;padding:10px 12px;background:var(--au-neutral-bg, #F5F7FA);border-radius:var(--au-radius-sm, 8px)">
        Cada token se crea con un <strong>uso</strong> y solo abre las rutas de ese uso:
        <em>Email Marketing</em> → <code>/api/marketing/*</code> ·
        <em>Atribución Google Ads</em> → <code>GET /api/attribution/lookup</code> ·
        <em>Bóveda (lectura)</em> → <code>GET /api/boveda/*</code> ·
        <em>Bóveda (lectura y propuestas)</em> → lo mismo + <code>POST /api/boveda/propuestas</code>.
        n8n manda el header <code>Authorization: Bearer {key_id}.{secret}</code> con un token Activo y sin vencer. El token completo se muestra una sola vez, al crearlo o regenerarlo.
        Los tokens de Aspel son aparte (Panel Administrativo → Integración).
    </div>

    <div id="marketing-tokens-table" style="margin-bottom:16px"></div>

    @isset($attribution)
        @php
            $attrUrl = $attribution['lookup_url'];
            $attrByFolio = $attrUrl . '?folio={{ $json.folio }}';
            $attrByWindow = $attrUrl . '?type=phone_click&from={{ $json.from }}&to={{ $json.to }}';
        @endphp
        <section class="au-card" style="margin:0 0 16px" aria-labelledby="attribution-api-title">
            <div class="au-card-header">
                <h2 class="au-card-title" id="attribution-api-title">API de atribución (Google Ads)</h2>
                {{-- Configurado = token válido en el .env O al menos un token activo con uso Atribución (solo conteo). --}}
                @if(($attribution['db_tokens_active'] ?? 0) > 0 || ($attribution['token_configured'] && $attribution['token_length_ok']))
                    <span class="au-badge au-badge-success">Token configurado</span>
                @elseif(!$attribution['token_configured'])
                    <span class="au-badge au-badge-critical">Token no configurado</span>
                @else
                    <span class="au-badge au-badge-warning">Token demasiado corto</span>
                @endif
            </div>
            <div class="au-card-body">
                <p class="au-help-text" style="margin:0 0 12px">
                    Para que n8n recupere de qué anuncio vino un contacto, pega esta URL en el nodo <strong>HTTP Request</strong> (método <code>GET</code>) que consulta el sitio.
                    Crea un token con <strong>+ Crear Nuevo</strong> eligiendo el uso <em>Atribución Google Ads</em>; se muestra una sola vez para copiarlo. Pégalo en n8n como <code>Authorization: Bearer &lt;key_id&gt;.&lt;secret&gt;</code>.
                    (Respaldo: <code>ATTRIBUTION_API_TOKEN</code> del <code>.env</code>, mínimo {{ $attribution['min_length'] }} caracteres.)
                </p>

                @foreach([
                    ['URL base', $attrUrl],
                    ['Por folio (WhatsApp / correo / cotización)', $attrByFolio],
                    ['Por ventana de tiempo (llamadas, máx. 15 min)', $attrByWindow],
                ] as [$label, $value])
                    <div class="au-field" style="margin-bottom:10px">
                        <label class="au-label">{{ $label }}</label>
                        <div style="display:flex;gap:8px;align-items:center">
                            <input type="text" class="au-input" readonly value="{{ $value }}" style="font-family:monospace;font-size:12px" onclick="this.select()">
                            <button type="button" class="au-btn au-btn-sm" data-au-copy="{{ $value }}"><i class="fas fa-copy"></i> Copiar</button>
                        </div>
                    </div>
                @endforeach

                <div class="au-field" style="margin-bottom:10px">
                    <label class="au-label">Encabezado de autenticación</label>
                    <div style="display:flex;gap:8px;align-items:center">
                        <input type="text" class="au-input" readonly value="Authorization: Bearer &lt;key_id&gt;.&lt;secret&gt;" style="font-family:monospace;font-size:12px" onclick="this.select()">
                    </div>
                </div>

                <p class="au-help-text" style="margin:0">
                    La respuesta es JSON y trae <code>gclid</code>, <code>utm_*</code>, <code>attribution_source</code> e <code>is_test</code>: n8n debe <strong>ignorar</strong> los eventos con <code>is_test = true</code> antes de subir cualquier conversión a Google Ads.
                    El valor <code>@{{ $json.folio }}</code> es una expresión de n8n con el folio <code>MN…</code> que extrajiste del mensaje. Para probar el flujo completo usa el
                    <a href="{{ route('admin.attribution-lab.index') }}">Laboratorio de atribución</a>.
                </p>
            </div>
        </section>
    @endisset

    @isset($boveda)
        <section class="au-card" style="margin:0 0 16px" aria-labelledby="boveda-api-title">
            <div class="au-card-header">
                <h2 class="au-card-title" id="boveda-api-title">API de la Bóveda (agente de WhatsApp)</h2>
            </div>
            <div class="au-card-body">
                <p class="au-help-text" style="margin:0 0 12px">
                    Crea un token con <strong>+ Crear Nuevo</strong> eligiendo el uso <em>Bóveda (lectura)</em>; <em>Bóveda (lectura y propuestas)</em> además deja que n8n envíe propuestas de notas, que alguien revisa en Bóveda → Propuestas de la IA antes de aplicarlas.
                    En n8n crea una credencial <strong>Header Auth</strong> con nombre <code>Authorization</code> y valor <code>Bearer &lt;key_id&gt;.&lt;secret&gt;</code>, y úsala en los nodos <strong>HTTP Request</strong>:
                </p>

                @foreach($boveda as [$metodo, $url, $descripcion, $soloPropuestas])
                    <div class="au-field" style="margin-bottom:10px">
                        <label class="au-label">
                            <span class="au-badge {{ $metodo === 'GET' ? 'au-badge-info' : 'au-badge-warning' }}">{{ $metodo }}</span>
                            {{ $descripcion }}@if($soloPropuestas) · requiere <em>Bóveda (lectura y propuestas)</em>@endif
                        </label>
                        <div style="display:flex;gap:8px;align-items:center">
                            <input type="text" class="au-input" readonly value="{{ $url }}" style="font-family:monospace;font-size:12px" onclick="this.select()">
                            <button type="button" class="au-btn au-btn-sm" data-au-copy="{{ $url }}"><i class="fas fa-copy"></i> Copiar</button>
                        </div>
                    </div>
                @endforeach

                <p class="au-help-text" style="margin:0">
                    Un token revocado, vencido o de otro uso responde <code>401</code>; uno de solo lectura que intenta proponer responde <code>403</code>.
                    En <code>clientes/notas</code> activa <em>Always Output Data</em> en n8n (si no hay notas devuelve <code>[]</code>).
                </p>
            </div>
        </section>
    @endisset
@endsection

@push('scripts')
    <script src="{{ asset('admin-ui/js/table/column-types.js') }}"></script>
    <script src="{{ asset('admin-ui/js/table/bulk-actions.js') }}"></script>
    <script src="{{ asset('admin-ui/js/table/column-visibility.js') }}"></script>
    <script src="{{ asset('admin-ui/js/table/admin-table.js') }}"></script>
    <script>
        new AU.AdminTable({
            el: '#marketing-tokens-table',
            endpoint: '{{ route('admin.marketing-tokens.table-data') }}',
            rowSelectable: false,
            initialFilter: @json(request('filter')),
        });
    </script>
@endpush
