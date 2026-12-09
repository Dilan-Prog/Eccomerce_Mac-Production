<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\GeneralSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SettingController extends Controller
{
    public function __construct()
    {
        $this->middleware('can-access-module:settings');
    }

    public function index(){
        $generalSettings = GeneralSetting::first();

        // Último tipo de cambio USD->MXN sincronizado desde Aspel para
        // Cotizaciones (cotizacion_monedas_aspel, ver
        // App\Support\CotizacionExchange) — solo para mostrarlo en la vista;
        // los dos campos manuales de abajo siguen siendo el respaldo si esto
        // es null.
        $cotizacionAspelRate = DB::table('cotizacion_monedas_aspel')->where('cve_moned', 'USD')->first();

        // Tipo de cambio USD que usa la TIENDA (monedas_aspel, catálogo de
        // Productos). Aspel no lo sincroniza: se captura a mano aquí y
        // app:sync-aspel-prices lo aplica a los productos con precio en USD.
        $tiendaUsd = DB::table('monedas_aspel')->where('cve_moned', 'USD')->first();
        $tiendaUsdProductos = $tiendaUsd
            ? DB::table('products as p')
                ->join('aspel_products as ap', 'ap.cve_art', '=', 'p.sku')
                ->where('ap.num_mon', $tiendaUsd->num_moneda)
                ->count()
            : 0;

        return view('admin-ui.settings.index', compact('generalSettings', 'cotizacionAspelRate', 'tiendaUsd', 'tiendaUsdProductos'));

    }


    public function generalSettingUpdate(Request $request){
        $request->validate([
            'site_name' => ['required', 'max:200'],
            'layout' =>['required', 'max:200'],
            'contact_email' =>['required', 'max:200'],
            'currency_name' =>['required', 'max:200'],
            'currency_icon' =>['required', 'max:200'],
            'time_zone' =>['required', 'max:200'],
            // Exclusivos del módulo de Cotizaciones — ver App\Support\CotizacionExchange.
            'tipo_cambio_usd_mxn' => ['required', 'numeric', 'min:0.0001'],
            'tipo_cambio_mxn_usd' => ['required', 'numeric', 'min:0.0001'],
        ]);

        GeneralSetting::updateOrCreate(
            ['id' => 1],
            [
                'site_name' => $request->site_name,
                'layout' => $request->layout,
                'contact_email' => $request->contact_email,
                'currency_name' => $request->currency_name,
                'currency_icon' => $request->currency_icon,
                'time_zone' => $request->time_zone,
                'tipo_cambio_usd_mxn' => $request->tipo_cambio_usd_mxn,
                'tipo_cambio_mxn_usd' => $request->tipo_cambio_mxn_usd,
            ]
        );

        toastr('Guardado Correctamente', 'success', 'Success');
        return redirect()->back();
    }

    /**
     * Cambia el tipo de cambio USD->MXN de la tienda (monedas_aspel) y
     * recalcula de inmediato aspel_price/aspel_offert_price de los productos
     * en USD. Los que tienen precio personalizado no cambian en la tienda
     * porque Product::effectivePrice() usa su precio manual.
     */
    public function tiendaTipoCambioUpdate(Request $request)
    {
        $request->validate([
            'tienda_tipo_cambio_usd' => ['required', 'numeric', 'min:1', 'max:1000'],
        ]);

        $moneda = DB::table('monedas_aspel')->where('cve_moned', 'USD')->first();
        if (!$moneda) {
            toastr('No existe la moneda USD en monedas_aspel', 'error', 'Error');
            return redirect()->back();
        }

        $anterior = (float) $moneda->tipo_cambio;
        $nuevo = round((float) $request->tienda_tipo_cambio_usd, 4);

        $datos = ['tipo_cambio' => $nuevo];
        if (Schema::hasColumn('monedas_aspel', 'updated_at')) {
            $datos['updated_at'] = now();
        }

        // Productos en USD sin nivel de precio guardado (aspel_price_tier /
        // aspel_offert_price_tier en null): app:sync-aspel-prices no los
        // recalcula, así que su precio guardado (que ya trae el tipo de
        // cambio anterior aplicado) se escala por nuevo/anterior.
        $escalados = ['aspel_price' => 0, 'aspel_offert_price' => 0];
        DB::transaction(function () use ($moneda, $datos, $anterior, $nuevo, &$escalados) {
            DB::table('monedas_aspel')->where('cve_moned', 'USD')->update($datos);

            if ($anterior <= 0 || abs($nuevo - $anterior) < 0.00001) {
                return;
            }
            $factor = $nuevo / $anterior;
            foreach (['aspel_price' => 'aspel_price_tier', 'aspel_offert_price' => 'aspel_offert_price_tier'] as $col => $tierCol) {
                $escalados[$col] = DB::table('products')
                    ->whereIn('sku', DB::table('aspel_products')->where('num_mon', $moneda->num_moneda)->select('cve_art'))
                    ->whereNull($tierCol)
                    ->where($col, '>', 0)
                    ->update([$col => DB::raw('ROUND(' . $col . ' * ' . sprintf('%.10F', $factor) . ', 2)')]);
            }
        });

        Log::info('Tipo de cambio de la tienda actualizado', [
            'admin_id' => auth()->id(),
            'anterior' => $anterior,
            'nuevo' => $nuevo,
            'escalados_sin_nivel' => $escalados,
        ]);

        // Aplica el nuevo tipo de cambio a los precios ya, sin esperar al cron horario.
        try {
            Artisan::call('app:sync-aspel-prices', ['--batch' => 1000]);
            toastr('Tipo de cambio de la tienda guardado ($' . number_format($nuevo, 4) . ') y precios recalculados', 'success', 'Success');
        } catch (\Throwable $e) {
            Log::error('Fallo al recalcular precios tras cambiar el tipo de cambio', ['error' => $e->getMessage()]);
            toastr('Tipo de cambio guardado; los precios se recalcularán en la próxima hora', 'warning', 'Aviso');
        }

        return redirect()->back();
    }
}
