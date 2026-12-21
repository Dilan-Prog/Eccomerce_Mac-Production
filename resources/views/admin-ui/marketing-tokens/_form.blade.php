{{-- Fragment injected into AU.FormModal — no @extends/layout, just the form. --}}
<form>
    @csrf
    <div class="au-field">
        <label class="au-label">Nombre<span class="au-required-mark">*</span></label>
        <input type="text" class="au-input" name="name" value="{{ $marketingApiToken->name ?? '' }}" placeholder="Ej. n8n Kommo (agente de clientes)" required>
        <span class="au-help-text">Solo para identificarlo en la lista — no afecta el valor del token.</span>
    </div>

    @php
        // Sin token (crear) o sin valor guardado (antes de migrar) = Email Marketing.
        $currentScope = ($marketingApiToken->scope ?? null) ?: 'marketing';
        $currentExpires = isset($marketingApiToken) && $marketingApiToken->expires_at ? $marketingApiToken->expires_at->format('Y-m-d') : '';
    @endphp
    <div class="au-field">
        <label class="au-label" for="au-mt-scope">Uso del token<span class="au-required-mark">*</span></label>
        <select class="au-select" name="scope" id="au-mt-scope" required>
            <option value="marketing" @selected($currentScope === 'marketing')>Email Marketing (/api/marketing/*)</option>
            <option value="attribution" @selected($currentScope === 'attribution')>Atribución Google Ads (/api/attribution/lookup)</option>
            <option value="boveda_lectura" @selected($currentScope === 'boveda_lectura')>Bóveda — lectura (GET /api/boveda/*)</option>
            <option value="boveda_propuestas" @selected($currentScope === 'boveda_propuestas')>Bóveda — lectura y propuestas (+ POST /api/boveda/propuestas)</option>
        </select>
        <span class="au-help-text">Cada token sirve solo para su uso: uno de Email Marketing no abre la Bóveda ni la atribución, y así con los demás. Para el agente de WhatsApp basta <em>Bóveda — lectura</em>.</span>
    </div>

    <div class="au-field">
        <label class="au-label" for="au-mt-expires">Vence (opcional)</label>
        <input type="date" class="au-input" name="expires_at" id="au-mt-expires" value="{{ $currentExpires }}" @unless(isset($marketingApiToken)) min="{{ now()->addDay()->format('Y-m-d') }}" @endunless>
        <span class="au-help-text">Vacío = no vence. Vence al final del día elegido; un token vencido deja de funcionar.</span>
    </div>

    @if (isset($marketingApiToken))
        <div class="au-field">
            <label class="au-label">Key ID</label>
            <input type="text" class="au-input au-mono" value="{{ $marketingApiToken->key_id }}" readonly>
            <span class="au-help-text">El secreto solo se muestra una vez, al crear o regenerar el token — aquí solo se puede renombrar, cambiar el uso o el vencimiento, o revocar.</span>
        </div>

        @include('admin-ui.partials._toggle-field', [
            'name' => 'status',
            'label' => 'Estado',
            'description' => 'Un token revocado deja de autenticar las rutas de su uso de inmediato.',
            'checked' => (int) $marketingApiToken->status === 1,
        ])
    @endif
</form>
