@extends('frontend.layouts.master')

{{-- Folletos: Catálogo General a doble página (lector + PDF). Header y footer del sitio; el body es solo el folleto.
     Controlador: App\Http\Controllers\Frontend\FolletoController. Archivos del lector: public/catalogo-mdn/.
     Productos en vivo desde /folletos/fuente.js (activos, aprobados, marca activa; sin precios). --}}

@php
    $urlCanonica = route('folletos');
    $descripcion = 'Catálogo General 2026 de Mac del Norte: controladores, PLC, combustión, válvulas, sensores e instrumentación industrial. Hojéalo en línea o descárgalo en PDF.';
    $v = fn ($archivo) => asset('catalogo-mdn/' . $archivo) . '?v=' . @filemtime(public_path('catalogo-mdn/' . $archivo));
@endphp

@section('title', 'Folletos | Catálogo General 2026 · Mac del Norte')

@section('meta_description', $descripcion)

@section('canonical_URL')
    <link rel="canonical" href="{{ $urlCanonica }}">
@endsection

@section('social_meta')
    <meta property="og:type" content="website">
    <meta property="og:title" content="Folletos | Catálogo General 2026 · Mac del Norte">
    <meta property="og:description" content="{{ $descripcion }}">
    <meta property="og:url" content="{{ $urlCanonica }}">
@endsection

@push('styles')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ $v('css/lector.css') }}">
@endpush

@section('content')
    @include('frontend.pages.partials.folleto')
@endsection
