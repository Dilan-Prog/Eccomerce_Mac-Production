<?php

namespace Tests\Unit\Boveda;

use App\Models\BovedaEnlace;
use App\Services\Boveda\NotaParser;
use PHPUnit\Framework\TestCase;

/** NotaParser (docs/boveda/01-diseno.md §4.2) con los formatos de las dos bóvedas reales. */
class NotaParserTest extends TestCase
{
    private NotaParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new NotaParser();
    }

    /** @return array<int, array<string, mixed>> */
    private function enlacesPorDestino(array $enlaces): array
    {
        $porDestino = [];
        foreach ($enlaces as $e) {
            $porDestino[$e['destino']][] = $e;
        }

        return $porDestino;
    }

    public function test_ruta_titulo_carpeta_y_hash(): void
    {
        $raw = "---\r\ntipo: regla\r\n---\r\n# Hola\r\n";
        $nota = $this->parser->parse('10 Reglas\\Reglas firmes.md', $raw);

        $this->assertSame('10 Reglas/Reglas firmes', $nota->ruta);
        $this->assertSame('Reglas firmes', $nota->titulo);
        $this->assertSame('10 Reglas', $nota->carpeta);
        $this->assertSame('regla', $nota->tipo);
        $this->assertSame(hash('sha256', "---\ntipo: regla\n---\n# Hola\n"), $nota->hash);
        $this->assertSame('# Hola', $nota->contenido);

        // BOM + CRLF dan el mismo hash que el texto limpio.
        $this->assertSame($nota->hash, $this->parser->parse('x.md', "\xEF\xBB\xBF" . $raw)->hash);

        $raiz = $this->parser->parse('Inicio.md', "# Inicio");
        $this->assertNull($raiz->carpeta);
        $this->assertSame('Inicio', $raiz->titulo);

        $profunda = $this->parser->parse('a/b/c/Nota.md', 'x');
        $this->assertSame('a', $profunda->carpeta);
        $this->assertSame('Nota', $profunda->titulo);
    }

    public function test_ficha_de_equipo_con_reemplazo_y_documentos(): void
    {
        $raw = <<<'MD'
---
tipo: equipo
marca: Honeywell
modelo: UDC2500
codigo: DC2500
estado_comercial: reemplazado por UDC2800
reemplazo: "[[Honeywell DC2800]]"
tags: [equipo, controlador]
---

# Honeywell UDC2500

El [[Honeywell DC2800]] es su reemplazo directo.

%% documentos:inicio %%
## Documentos (2)
- [[90 Biblioteca/M/7) Process Instruments/Controladores/DC2500/dc2500.pdf|dc2500.pdf]] · 246 págs. · [[80 Texto de manuales/Controladores - DC2500 - dc2500|buscar texto]]
%% documentos:fin %%
MD;
        $nota = $this->parser->parse('10 Equipos/Honeywell UDC2500.md', $raw);

        $this->assertSame('Honeywell', $nota->marca);
        $this->assertSame('UDC2500', $nota->modelo);
        $this->assertSame('DC2500', $nota->codigo);
        $this->assertSame('reemplazado por UDC2800', $nota->estadoComercial);
        $this->assertSame(',udc2500,dc2500,', $nota->modelosNorm);
        $this->assertSame([], $nota->paginas);

        $e = $this->enlacesPorDestino($nota->enlaces);
        $this->assertCount(4, $nota->enlaces);

        // Uno del cuerpo y otro del frontmatter.
        $this->assertCount(2, $e['Honeywell DC2800']);
        $this->assertSame(BovedaEnlace::TIPO_NOTA, $e['Honeywell DC2800'][0]['tipo']);
        $this->assertNull($e['Honeywell DC2800'][0]['campo']);
        $this->assertSame(BovedaEnlace::TIPO_FRONTMATTER, $e['Honeywell DC2800'][1]['tipo']);
        $this->assertSame('reemplazo', $e['Honeywell DC2800'][1]['campo']);

        $externo = $e['90 Biblioteca/M/7) Process Instruments/Controladores/DC2500/dc2500.pdf'][0];
        $this->assertSame(BovedaEnlace::TIPO_EXTERNO, $externo['tipo']);
        $this->assertSame('dc2500.pdf', $externo['alias']);

        $texto = $e['80 Texto de manuales/Controladores - DC2500 - dc2500'][0];
        $this->assertSame(BovedaEnlace::TIPO_NOTA, $texto['tipo']);
        $this->assertSame('buscar texto', $texto['alias']);
    }

    public function test_codigo_con_parentesis_y_lista(): void
    {
        $nota = $this->parser->parse('10 Equipos/X.md', "---\nmodelo: UDC2800\ncodigo: DC2800 (código de pedido; ej. DC2800CE)\nmarca: [Honeywell, Otro]\n---\n");

        $this->assertSame('Honeywell, Otro', $nota->marca);
        $this->assertSame(',udc2800,dc2800,dc2800ce,', $nota->modelosNorm);
    }

    public function test_texto_manual_con_paginas_y_fences(): void
    {
        $raw = <<<'MD'
---
tipo: texto-manual
documento: "M/7) Process Instruments/Controladores/DC2500/UDC2500 Controller Specification.pdf"
paginas: 3
---

# UDC2500 Controller Specification.pdf

[[90 Biblioteca/M/DC2500/UDC2500 Controller Specification.pdf|Abrir documento]]

## Pág. 1 · [[90 Biblioteca/M/DC2500/UDC2500 Controller Specification.pdf#page=1|abrir aquí]]

~~~~text
UDC2500      Page 1 of 3
  Universal Digital Controller
~~~~

## Pág. 2 · [[90 Biblioteca/M/DC2500/UDC2500 Controller Specification.pdf#page=2|abrir aquí]]

~~~~text
## Pág. 99 · dentro del fence no es encabezado
[[No es enlace]]
~~~
```
sigue dentro
~~~~

## Otro encabezado

Agregado a mano: [[Honeywell UDC2500]]

## Pág. 3 · [abrir aquí](file:///M:/2%29%20Especificaciones/UDC2500.pdf)

~~~~text
Ordering information.
~~~~
MD;
        $nota = $this->parser->parse('80 Texto de manuales/Controladores - DC2500 - UDC2500 Controller Specification.md', $raw);

        $this->assertSame('texto-manual', $nota->tipo);
        $this->assertSame([1, 2, 3], array_keys($nota->paginas));
        $this->assertSame("UDC2500      Page 1 of 3\n  Universal Digital Controller", $nota->paginas[1]);
        $this->assertSame(
            "## Pág. 99 · dentro del fence no es encabezado\n[[No es enlace]]\n~~~\n```\nsigue dentro\n\n## Otro encabezado\n\nAgregado a mano: [[Honeywell UDC2500]]",
            $nota->paginas[2]
        );
        $this->assertSame('Ordering information.', $nota->paginas[3]);
        $this->assertSame(
            "# UDC2500 Controller Specification.pdf\n\n[[90 Biblioteca/M/DC2500/UDC2500 Controller Specification.pdf|Abrir documento]]",
            $nota->contenido
        );

        // Ni los encabezados de página ni lo que está dentro del fence generan enlaces.
        $destinos = array_column($nota->enlaces, 'destino');
        $this->assertSame(['90 Biblioteca/M/DC2500/UDC2500 Controller Specification.pdf', 'Honeywell UDC2500'], $destinos);
        $this->assertNull($nota->enlaces[0]['ancla']);
    }

    public function test_encabezado_de_pagina_solo_en_texto_manual(): void
    {
        $nota = $this->parser->parse('a.md', "---\ntipo: equipo\n---\n## Pág. 1 · [[X#page=1|abrir aquí]]\ntexto");

        $this->assertSame([], $nota->paginas);
        $this->assertStringContainsString('## Pág. 1', $nota->contenido);
    }

    public function test_paginas_duplicadas_se_juntan(): void
    {
        $nota = $this->parser->parse('m.md', "---\ntipo: texto-manual\n---\n## Pág. 1\nuno\n## Pág. 1\ndos\n");

        $this->assertSame("uno\n\ndos", $nota->paginas[1]);
    }

    public function test_fence_de_backticks_comentarios_codigo_en_linea_embeds_y_anclas(): void
    {
        $raw = <<<'MD'
# Nota

Reemplaza al ![[Honeywell UDC2500]]. Ver [[#Datos clave]] y [[Otra nota#Sección|alias]].

```
M:\ruta [[Dentro de fence]]
```

Código: `[[codigo en linea]]` y %% [[comentado]] %% fuera [[Visible]].

%%
Comentario de varias líneas con [[comentado multilinea]]
%%

Tabla: [[Destino con tabla\|alias tabla]] y [[Nota.md]]
MD;
        $nota = $this->parser->parse('n.md', $raw);
        $e = $this->enlacesPorDestino($nota->enlaces);

        $this->assertSame(['Honeywell UDC2500', 'Otra nota', 'Visible', 'Destino con tabla', 'Nota'], array_keys($e));
        $this->assertSame('Sección', $e['Otra nota'][0]['ancla']);
        $this->assertSame('alias', $e['Otra nota'][0]['alias']);
        $this->assertSame('alias tabla', $e['Destino con tabla'][0]['alias']);
    }

    public function test_enlaces_duplicados_se_guardan_una_vez(): void
    {
        $nota = $this->parser->parse('n.md', "[[A]] y [[A]] y [[a]]\n[[A|otro]]");

        $this->assertCount(2, $nota->enlaces);
    }

    public function test_clientes_aplica_y_pasar_a_humano(): void
    {
        $lista = $this->parser->parse('20 Situaciones/Cotización completa.md', "---\ntipo: situacion\naplica: [cotizacion, refaccion]\npasar_a_humano: true\n---\n# X");
        $this->assertSame(['cotizacion', 'refaccion'], $lista->aplica);
        $this->assertTrue($lista->pasarAHumano);

        $texto = $this->parser->parse('a.md', "---\naplica: cotizacion, saludo_sin_contexto\npasar_a_humano: \"false\"\n---\n");
        $this->assertSame(['cotizacion', 'saludo_sin_contexto'], $texto->aplica);
        $this->assertFalse($texto->pasarAHumano);

        $vacia = $this->parser->parse('b.md', "---\naplica: []\n---\n");
        $this->assertNull($vacia->aplica);
        $this->assertFalse($vacia->pasarAHumano);
    }

    public function test_archivo_vacio(): void
    {
        $nota = $this->parser->parse('10 Equipos/501302.md', '');

        $this->assertTrue($nota->vacia);
        $this->assertSame('', $nota->contenido);
        $this->assertSame([], $nota->frontmatter);
        $this->assertSame([], $nota->enlaces);
        $this->assertNull($nota->tipo);
        $this->assertSame(hash('sha256', ''), $nota->hash);
    }

    public function test_utf8_invalido_se_limpia_sin_cambiar_el_hash(): void
    {
        $raw = "# Texto \xC3\x28 roto";
        $nota = $this->parser->parse('x.md', $raw);

        $this->assertSame(hash('sha256', $raw), $nota->hash);
        $this->assertTrue(mb_check_encoding($nota->contenido, 'UTF-8'));
    }

    public function test_archivo_grande_sin_backtracking(): void
    {
        $partes = ["---\ntipo: texto-manual\n---\n# Grande\n"];
        for ($i = 1; $i <= 1500; $i++) {
            $partes[] = "## Pág. {$i} · [[90 Biblioteca/x.pdf#page={$i}|abrir aquí]]\n\n~~~~text\n" . str_repeat("línea de texto del manual {$i}\n", 150) . "~~~~\n\n";
        }
        $raw = implode('', $partes);
        $this->assertGreaterThan(6 * 1024 * 1024, strlen($raw));

        $nota = $this->parser->parse('80 Texto de manuales/Grande.md', $raw);

        $this->assertCount(1500, $nota->paginas);
        $this->assertSame([], $nota->enlaces);
        $this->assertSame('# Grande', $nota->contenido);
    }
}
