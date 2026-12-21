<?php

namespace Tests\Unit\Boveda;

use App\Services\Boveda\ImportadorObsidian;
use Tests\TestCase;

/** Lista de exclusión de config/boveda.php con nombres reales de la bóveda técnica (§4.3 paso 3). */
class PatronesSensiblesTest extends TestCase
{
    private ImportadorObsidian $importador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importador = new ImportadorObsidian();
    }

    /** @return array<string, array{0: string}> */
    public static function rutasSensibles(): array
    {
        return [
            'ENRAF Price list' => ['80 Texto de manuales/GUIAS DE SELECCION HPS - ENRAF - Price list V13'],
            'ENRAF Tank gauging' => ['80 Texto de manuales/GUIAS DE SELECCION HPS - ENRAF - Tank gauging Price list 2015 - V13 (Global)'],
            'pricelist junto' => ['80 Texto de manuales/GUIAS DE SELECCION HPS - ENRAF - Tank gauging pricelist 2014 Global V13'],
            'Price Communication' => ['80 Texto de manuales/GUIAS DE SELECCION HPS - ENRAF - Storage EUR GMB_EFS_Enraf OIL_2014 Price Communication_R1_05 11 2014'],
            'Pricebook' => ['80 Texto de manuales/GUIAS DE SELECCION HPS - controladores modulares - experion - Experion HS pricebook V311_4'],
            'Pricebook solo' => ['Pricebook'],
            'Price Book' => ['80 Texto de manuales/GUIAS DE SELECCION HPS - controladores modulares - masterlogic - ML200_Price Book_US_JAN_ 2012'],
            'Price Book solo' => ['Price Book'],
            'Hoja de Precios' => ['80 Texto de manuales/3) Wireless - XYR 3000 - XYR 3000 Hoja de Precios'],
            'Pricing sin limite de palabra' => ['80 Texto de manuales/3) Wireless - XYR 6000 - Mobile Station - Mobile_Station_Pricing_eop'],
            'lista de precios' => ['20 Categorías/Lista de precios 2024'],
            'ruta exacta quimicalderas' => ['80 Texto de manuales/GUIAS DE SELECCION HPS - quimicalderas - 0083'],
            'ruta exacta Bray' => ['80 Texto de manuales/Bray - MAC DEL NORTE PMS-210219-MTY'],
            'ruta exacta con .md y \\' => ['80 Texto de manuales\\Bray - MAC DEL NORTE PMS-210219-MTY.md'],
        ];
    }

    /** @dataProvider rutasSensibles */
    public function test_rutas_sensibles(string $ruta): void
    {
        $this->assertTrue($this->importador->esRutaSensible($ruta), $ruta);
    }

    /** @return array<string, array{0: string}> */
    public static function rutasNoSensibles(): array
    {
        return [
            'Herramientas de Cotizacion' => ['80 Texto de manuales/4) Flujo - Herramientas de Cotizacion - FlowProductSelection'],
            'Herramientas de Cotizacion software' => ['80 Texto de manuales/4) Flujo - Herramientas de Cotizacion - Herramientas de Software - VersaFlow Coriolis Sizing Program Users Guide'],
            'Cotización completa (clientes)' => ['20 Situaciones/Cotización completa'],
            'Guía de selección normal' => ['80 Texto de manuales/GUIAS DE SELECCION HPS - controladores - UDC2500'],
            'ficha' => ['10 Equipos/Honeywell UDC2500'],
            'otra quimicalderas' => ['80 Texto de manuales/GUIAS DE SELECCION HPS - quimicalderas - 0084'],
        ];
    }

    /** @dataProvider rutasNoSensibles */
    public function test_rutas_no_sensibles(string $ruta): void
    {
        $this->assertFalse($this->importador->esRutaSensible($ruta), $ruta);
    }

    public function test_contenido_de_cotizacion_con_datos_de_cliente(): void
    {
        $this->assertTrue($this->importador->esContenidoSensible("COTIZACIÓN No. 123\nCliente: EMPRESA"));
        $this->assertTrue($this->importador->esContenidoSensible("COTIZACION\nRFC: XAXX010101000"));
        $this->assertFalse($this->importador->esContenidoSensible('COTIZACIÓN sin datos de nadie'));
        $this->assertFalse($this->importador->esContenidoSensible('Cliente y RFC sin la palabra clave'));
        $this->assertFalse($this->importador->esContenidoSensible('cotización en minúsculas para el cliente'));
        $this->assertFalse($this->importador->esContenidoSensible(null));
    }
}
