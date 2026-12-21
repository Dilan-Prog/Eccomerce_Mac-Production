<?php

namespace Database\Factories;

use App\Models\BovedaNota;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BovedaNota> */
class BovedaNotaFactory extends Factory
{
    protected $model = BovedaNota::class;

    public function definition(): array
    {
        $titulo = 'Nota ' . $this->faker->unique()->numberBetween(1, 999999);
        $ruta = '20 Situaciones/' . $titulo;
        $contenido = "# {$titulo}\n\n" . $this->faker->paragraph();

        return [
            'boveda' => BovedaNota::BOVEDA_CLIENTES,
            'ruta' => $ruta,
            'ruta_hash' => BovedaNota::hashRuta($ruta),
            'titulo' => $titulo,
            'carpeta' => '20 Situaciones',
            'tipo' => 'situacion',
            'frontmatter' => ['tipo' => 'situacion'],
            'contenido' => $contenido,
            'aplica' => null,
            'pasar_a_humano' => false,
            'orden' => null,
            'indexar' => true,
            'sensible' => false,
            'estado' => BovedaNota::ESTADO_ACTIVA,
            'version' => 1,
            'hash_contenido' => hash('sha256', $contenido),
        ];
    }

    /** Ficha de equipo de la bóveda técnica. */
    public function equipo(string $modelo = 'UDC2500', string $marca = 'Honeywell'): static
    {
        return $this->state(function () use ($modelo, $marca) {
            $titulo = "{$marca} {$modelo}";
            $ruta = '10 Equipos/' . $titulo;

            return [
                'boveda' => BovedaNota::BOVEDA_TECNICA,
                'ruta' => $ruta,
                'ruta_hash' => BovedaNota::hashRuta($ruta),
                'titulo' => $titulo,
                'carpeta' => '10 Equipos',
                'tipo' => 'equipo',
                'frontmatter' => ['tipo' => 'equipo', 'marca' => $marca, 'modelo' => $modelo],
                'marca' => $marca,
                'modelo' => $modelo,
                'modelos_norm' => ',' . strtolower(preg_replace('/[\s\-]/', '', $modelo)) . ',',
            ];
        });
    }

    public function archivada(): static
    {
        return $this->state(['estado' => BovedaNota::ESTADO_ARCHIVADA]);
    }

    public function sensible(): static
    {
        return $this->state(['indexar' => false, 'sensible' => true]);
    }
}
