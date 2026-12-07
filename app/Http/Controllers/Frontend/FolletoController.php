<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Folletos (Catálogo General: lector a doble página + PDF).
 *
 *   GET /folletos            → página del sitio (header y footer del sitio; el body es solo el folleto)
 *   GET /folletos/pdf        → hojas carta para imprimir / guardar como PDF (public/catalogo-mdn/pdf.html)
 *   GET /folletos/fuente.js  → productos activos en vivo (window.MDN_FUENTE)
 *
 * Los archivos del lector (css, js, img) viven en public/catalogo-mdn/. Cómo se agrupan los productos
 * en familias y páginas se edita en public/catalogo-mdn/js/familias.js.
 * Regla de productos: activo, aprobado y de marca activa (con o sin existencia). Sin precios.
 */
class FolletoController extends Controller
{
    private const CARPETA = 'catalogo-mdn';

    public function index()
    {
        return view('frontend.pages.folletos');
    }

    public function pdf()
    {
        $ruta = public_path(self::CARPETA . '/pdf.html');
        abort_unless(File::exists($ruta), 404);

        // Rutas relativas del paquete (css/…, js/…, img/…) → /catalogo-mdn/…  y datos → /folletos/fuente.js
        $base = asset(self::CARPETA) . '/';
        $html = File::get($ruta);
        $html = str_replace('js/catalogo-fuente.js', route('folletos.fuente') . '?v=' . time(), $html);
        $html = preg_replace('#(src|href)="(css|js|img)/#', '$1="' . $base . '$2/', $html);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    public function fuente()
    {
        $productos = DB::table('products as p')
            ->join('brands as b', 'b.id', '=', 'p.brand_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('subcategories as s', 's.id', '=', 'p.sub_category_id')
            ->leftJoin('child_categories as cc', 'cc.id', '=', 'p.child_category_id')
            ->where('p.status', 1)
            ->where('p.is_approved', 1)
            ->where('b.status', 1)
            ->orderBy('p.id')
            ->get([
                'p.id', 'p.name', 'p.slug', 'p.thumb_image', 'p.productModel', 'p.sku', 'p.url_PDF',
                'b.name as marca', 'b.logo as marca_logo',
                'c.name as categoria', 's.name as subcategoria', 'cc.name as familia',
            ]);

        $marcas = $productos->unique('marca')->map(fn ($p) => [
            'nombre' => $p->marca,
            'logo'   => $this->urlImagen($p->marca_logo),
        ])->values();

        $fuente = [
            'actualizado' => now('America/Monterrey')->toDateString(),
            'origen'      => 'en vivo',
            'marcas'      => $marcas,
            'productos'   => $productos->map(fn ($p) => [
                'id'           => $p->id,
                'nombre'       => trim(preg_replace('/\s+/', ' ', (string) $p->name)),
                'slug'         => $p->slug,
                'img'          => $this->urlImagen($p->thumb_image),
                'marca'        => $p->marca,
                'categoria'    => (string) $p->categoria,
                'subcategoria' => (string) $p->subcategoria,
                'familia'      => (string) $p->familia,
                'modelo'       => (string) $p->productModel,
                'sku'          => (string) $p->sku,
                'ficha'        => (string) $p->url_PDF,
            ])->values(),
        ];

        $js = 'window.MDN_FUENTE = ' . json_encode($fuente, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ";\n";

        return response($js, 200, [
            'Content-Type'  => 'application/javascript; charset=UTF-8',
            // Sin caché: si se activa o desactiva un producto en el panel, el folleto cambia en la siguiente visita
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Robots-Tag'  => 'noindex',
        ]);
    }

    /** En la BD hay imágenes con URL completa y otras con ruta "uploads/..." */
    private function urlImagen(?string $valor): ?string
    {
        if (!$valor) {
            return null;
        }
        return preg_match('#^https?://#i', $valor) ? $valor : asset(ltrim($valor, '/'));
    }
}
