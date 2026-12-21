<?php

namespace Tests\Unit\Boveda;

use App\Services\Boveda\ContenidoParaAgente;
use PHPUnit\Framework\TestCase;

/**
 * Conversión del cuerpo de una nota al texto que recibe el agente de n8n (igual que la Data Table
 * "Boveda-Clientes"). Se comprobó contra las 23 notas reales: salida idéntica.
 */
class ContenidoParaAgenteTest extends TestCase
{
    public function test_wikilinks_se_vuelven_texto(): void
    {
        $this->assertSame('Ver Tono de Maximiliano.', ContenidoParaAgente::convertir('Ver [[Tono de Maximiliano]].'));
        $this->assertSame('Ver la guía.', ContenidoParaAgente::convertir('Ver [[Datos para cotizar|la guía]].'));
        $this->assertSame('Ver abrir aquí.', ContenidoParaAgente::convertir('Ver [[Manual UDC#page=3|abrir aquí]].'));
        $this->assertSame('Ver Manual UDC.', ContenidoParaAgente::convertir('Ver [[Manual UDC#page=3]].'));
        $this->assertSame('Imagen: diagrama.png', ContenidoParaAgente::convertir('Imagen: ![[diagrama.png]]'));
        $this->assertSame('A y B', ContenidoParaAgente::convertir('[[A]] y [[B]]'));
        $this->assertSame('Ir a Cuándo', ContenidoParaAgente::convertir('Ir a [[#Cuándo]]'));
    }

    public function test_callouts(): void
    {
        $this->assertSame(
            "> WARNING: PENDIENTE\n> Texto del aviso.",
            ContenidoParaAgente::convertir("> [!warning] PENDIENTE\n> Texto del aviso.")
        );
        $this->assertSame('> NOTE:', ContenidoParaAgente::convertir('> [!note]'));
        $this->assertSame('> TIP: Dato', ContenidoParaAgente::convertir('> [!tip]- Dato'));
        $this->assertSame('> INFO: Cómo se usa', ContenidoParaAgente::convertir('>[!info] Cómo se usa'));
        // Una cita normal no cambia.
        $this->assertSame('> cita [!x] normal', ContenidoParaAgente::convertir('> cita [!x] normal'));
    }

    public function test_quita_cercas_de_tildes_y_normaliza(): void
    {
        $this->assertSame(
            "Antes\ntexto del manual\nDespués",
            ContenidoParaAgente::convertir("\u{FEFF}Antes\r\n~~~~text\r\ntexto del manual\r\n~~~~\r\nDespués\r\n")
        );
        // ``` no se toca (la Data Table tampoco lo hacía).
        $this->assertSame("```\ncodigo\n```", ContenidoParaAgente::convertir("```\ncodigo\n```"));
        $this->assertSame('', ContenidoParaAgente::convertir(''));
        $this->assertSame('', ContenidoParaAgente::convertir(null));
    }

    public function test_nota_real_frases_base(): void
    {
        $entrada = "\n# Frases base\n\n> [!warning] PENDIENTE\n> Estas frases son una base.\n\n| Momento | Frase |\n|---|---|\n| Saludo | \"Qué tal ing.\" |\n\nRelacionado: [[Tono de Maximiliano]]\n";
        $esperado = "# Frases base\n\n> WARNING: PENDIENTE\n> Estas frases son una base.\n\n| Momento | Frase |\n|---|---|\n| Saludo | \"Qué tal ing.\" |\n\nRelacionado: Tono de Maximiliano";

        $this->assertSame($esperado, ContenidoParaAgente::convertir($entrada));
    }
}
