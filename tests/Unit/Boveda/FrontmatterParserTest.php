<?php

namespace Tests\Unit\Boveda;

use App\Services\Boveda\FrontmatterParser;
use PHPUnit\Framework\TestCase;

/** Lector propio de frontmatter (docs/boveda/01-diseno.md §4.1), con formatos de las bóvedas reales. */
class FrontmatterParserTest extends TestCase
{
    private FrontmatterParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new FrontmatterParser();
    }

    public function test_ficha_de_equipo_tecnica(): void
    {
        $raw = <<<'MD'
---
tipo: equipo
marca: Honeywell
modelo: UDC2500
codigo: DC2500
estado_comercial: reemplazado por UDC2800
reemplazo: "[[Honeywell DC2800]]"
fuente: M:\2) Especificaciones Técnicas\7) Process Instruments\Controladores\DC2500
tags: [equipo, controlador]
documentos: ["M/7) Process Instruments/Controladores/UDC2800","Manual DC2800"]
---

# Honeywell UDC2500
MD;

        $r = $this->parser->parse($raw);
        $fm = $r['frontmatter'];

        $this->assertSame('equipo', $fm['tipo']);
        $this->assertSame('UDC2500', $fm['modelo']);
        $this->assertSame('[[Honeywell DC2800]]', $fm['reemplazo']);
        $this->assertSame('M:\2) Especificaciones Técnicas\7) Process Instruments\Controladores\DC2500', $fm['fuente']);
        $this->assertSame(['equipo', 'controlador'], $fm['tags']);
        $this->assertSame(['M/7) Process Instruments/Controladores/UDC2800', 'Manual DC2800'], $fm['documentos']);
        $this->assertSame("\n# Honeywell UDC2500", $r['cuerpo']);
    }

    public function test_situacion_de_clientes_con_lista_y_booleano(): void
    {
        $r = $this->parser->parse("---\ntipo: situacion\naplica: [cotizacion, refaccion]\npasar_a_humano: true\n---\n\n# Cotización completa\n");

        $this->assertSame(['tipo' => 'situacion', 'aplica' => ['cotizacion', 'refaccion'], 'pasar_a_humano' => true], $r['frontmatter']);
        $this->assertSame("\n# Cotización completa\n", $r['cuerpo']);
    }

    public function test_lista_en_bloque_lista_vacia_y_null(): void
    {
        $r = $this->parser->parse("---\naplica:\n  - cierre\n  - \"con espacio\"\nvacia: []\nnada:\notra: ~\n---\ncuerpo");

        $this->assertSame(['cierre', 'con espacio'], $r['frontmatter']['aplica']);
        $this->assertSame([], $r['frontmatter']['vacia']);
        $this->assertNull($r['frontmatter']['nada']);
        $this->assertNull($r['frontmatter']['otra']);
        $this->assertSame('cuerpo', $r['cuerpo']);
    }

    public function test_comillas_numeros_y_booleanos(): void
    {
        $r = $this->parser->parse(<<<'MD'
---
paginas: 14
version: 1.5
codigo: 0083
activo: false
simple: 'it''s'
doble: "dice \"hola\""
lista: ["b c", 'd', 3, true]
estado: borrador — reemplazar con frases reales
---
MD);
        $fm = $r['frontmatter'];

        $this->assertSame(14, $fm['paginas']);
        $this->assertSame(1.5, $fm['version']);
        $this->assertSame('0083', $fm['codigo'], 'Los ceros a la izquierda no se pierden');
        $this->assertFalse($fm['activo']);
        $this->assertSame("it's", $fm['simple']);
        $this->assertSame('dice "hola"', $fm['doble']);
        $this->assertSame(['b c', 'd', 3, true], $fm['lista']);
        $this->assertSame('borrador — reemplazar con frases reales', $fm['estado']);
        $this->assertSame('', $r['cuerpo']);
    }

    public function test_bom_y_crlf(): void
    {
        $r = $this->parser->parse("\xEF\xBB\xBF---\r\ntipo: regla\r\nprioridad: siempre\r\n---\r\n\r\n# Reglas firmes\r\n");

        $this->assertSame(['tipo' => 'regla', 'prioridad' => 'siempre'], $r['frontmatter']);
        $this->assertSame("\n# Reglas firmes\n", $r['cuerpo']);
    }

    public function test_sin_frontmatter_o_sin_cierre(): void
    {
        $this->assertSame(['frontmatter' => [], 'cuerpo' => "# Hola\n---\n"], $this->parser->parse("# Hola\n---\n"));
        $this->assertSame(['frontmatter' => [], 'cuerpo' => "---\ntipo: x\nsin cierre"], $this->parser->parse("---\ntipo: x\nsin cierre"));
        $this->assertSame(['frontmatter' => [], 'cuerpo' => ''], $this->parser->parse(''));
    }

    public function test_lineas_que_no_entiende_se_guardan_crudas(): void
    {
        $r = $this->parser->parse("---\ntipo: equipo\n- suelto\n: raro\n---\ntexto");

        $this->assertSame('equipo', $r['frontmatter']['tipo']);
        $this->assertSame(['- suelto', ': raro'], $r['frontmatter'][FrontmatterParser::CLAVE_CRUDO]);
        $this->assertSame('texto', $r['cuerpo']);
    }

    public function test_frontmatter_vacio(): void
    {
        $r = $this->parser->parse("---\n---\n# Solo cuerpo");

        $this->assertSame([], $r['frontmatter']);
        $this->assertSame('# Solo cuerpo', $r['cuerpo']);
    }
}
