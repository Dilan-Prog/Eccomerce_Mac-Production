{{-- Lector del folleto (Catálogo General). Se monta en #catalogo-mdn con js/folletos-sitio.js. --}}
@php
    $vf = fn ($archivo) => asset('catalogo-mdn/' . $archivo) . '?v=' . @filemtime(public_path('catalogo-mdn/' . $archivo));
@endphp
<section class="mdn-folletos" aria-label="Folletos · Catálogo General">
    <h1 class="visually-hidden">Catálogo General 2026 de Mac del Norte</h1>
    <div id="catalogo-mdn"></div>
</section>

{{-- Datos en vivo (productos activos) y lector --}}
<script src="{{ route('folletos.fuente') }}"></script>
<script src="{{ $vf('js/familias.js') }}"></script>
<script src="{{ $vf('js/catalog-data.js') }}"></script>
<script src="{{ $vf('js/mdn-paginas.js') }}"></script>
<script src="{{ $vf('js/lector.js') }}"></script>
<script src="{{ $vf('js/folletos-sitio.js') }}"></script>
