<?php

namespace Tests\Unit\Boveda;

use App\Models\BovedaPropuesta;
use App\Services\Boveda\AprobadorPropuestas;
use App\Services\Boveda\EditorNotas;
use App\Services\Boveda\Excepciones\BovedaException;
use App\Services\Boveda\Excepciones\RutaInvalidaException;
use Tests\TestCase;

/**
 * Partes de EditorNotas / AprobadorPropuestas que no tocan la BD: YAML del editor, validación de
 * rutas (antes de revisar si está ocupada) y ruta por defecto de una propuesta.
 */
class EditorNotasTest extends TestCase
{
    public function test_yaml_ida_y_vuelta_con_el_lector_del_importador(): void
    {
        $editor = new EditorNotas();
        $frontmatter = [
            'tipo' => 'situacion',
            'aplica' => ['cotizacion', 'a, b'],
            'pasar_a_humano' => true,
            'reemplazo' => '[[Honeywell DC2800]]',
            'version' => '1.0',
        ];

        $yaml = $editor->yamlDesdeFrontmatter($frontmatter);
        $this->assertStringNotContainsString('---', $yaml);
        $this->assertStringStartsWith('tipo: situacion', $yaml);
        $this->assertSame($frontmatter, EditorNotas::frontmatterDesdeYaml($yaml));

        $this->assertSame('', $editor->yamlDesdeFrontmatter(null));
        $this->assertSame([], EditorNotas::frontmatterDesdeYaml("  \n"));
        $this->assertSame(['tipo' => 'regla'], EditorNotas::frontmatterDesdeYaml("tipo: regla\r\n"));
    }

    public function test_yaml_con_separador_se_rechaza(): void
    {
        $this->expectException(BovedaException::class);
        EditorNotas::frontmatterDesdeYaml("tipo: x\n---\notra: y");
    }

    public function test_markdown_igual_al_renderizador(): void
    {
        $editor = new EditorNotas();
        $this->assertSame("---\ntipo: regla\n---\n\nHola\n", $editor->markdown(['tipo' => 'regla'], "Hola\r\n"));
        $this->assertSame("Hola\n", $editor->markdown(null, 'Hola'));
    }

    /** @dataProvider rutasInvalidas */
    public function test_rutas_invalidas(string $ruta): void
    {
        $this->expectException(RutaInvalidaException::class);
        (new EditorNotas())->validarRuta('clientes', $ruta, null);
    }

    public static function rutasInvalidas(): array
    {
        return [
            'vacía' => [''],
            'solo .md' => ['.md'],
            'punto' => ['./.oculta/Nota'],
            'padre' => ['../Nota'],
            'corchetes' => ['20 Situaciones/[[x]]'],
            'gato' => ['Nota #1'],
            'dos puntos' => ['Hora: 10'],
            'barra vertical' => ['a|b'],
            'espacio al final' => ['Carpeta /Nota'],
            'carpeta excluida' => ['Plantillas/Nota'],
            'excluida en otro nivel' => ['10 X/_sistema/Nota'],
            'larga' => [str_repeat('a', 601)],
            'título largo' => ['C/' . str_repeat('b', 256)],
        ];
    }

    public function test_ruta_sugerida_de_propuesta(): void
    {
        $aprobador = new AprobadorPropuestas();

        $p = new BovedaPropuesta(['titulo' => 'Precio: ¿cuál? [nuevo]', 'ruta_sugerida' => null]);
        $this->assertSame('00 Entrada/Precio- ¿cuál- -nuevo', $aprobador->rutaSugerida($p));

        $p = new BovedaPropuesta(['titulo' => 'X', 'ruta_sugerida' => '30 Empresa/Datos']);
        $this->assertSame('30 Empresa/Datos', $aprobador->rutaSugerida($p));

        $p = new BovedaPropuesta(['titulo' => ' /// ', 'ruta_sugerida' => '']);
        $p->id = 9;
        $this->assertSame('00 Entrada/Propuesta 9', $aprobador->rutaSugerida($p));
    }

    public function test_separar_frontmatter_del_contenido_propuesto(): void
    {
        $aprobador = new AprobadorPropuestas();

        $p = new BovedaPropuesta(['contenido' => "---\ntipo: regla\n---\nCuerpo", 'frontmatter' => ['aplica' => ['a']]]);
        $this->assertSame(['contenido' => 'Cuerpo', 'frontmatter' => ['aplica' => ['a'], 'tipo' => 'regla']], $aprobador->separar($p));

        $p = new BovedaPropuesta(['contenido' => "Solo cuerpo\r\n", 'frontmatter' => null]);
        $this->assertSame(['contenido' => "Solo cuerpo\n", 'frontmatter' => null], $aprobador->separar($p));
    }
}
