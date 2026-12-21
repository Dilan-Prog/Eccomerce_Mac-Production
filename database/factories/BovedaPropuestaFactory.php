<?php

namespace Database\Factories;

use App\Models\BovedaNota;
use App\Models\BovedaPropuesta;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BovedaPropuesta> */
class BovedaPropuestaFactory extends Factory
{
    protected $model = BovedaPropuesta::class;

    public function definition(): array
    {
        return [
            'nota_id' => null,
            'boveda' => BovedaNota::BOVEDA_CLIENTES,
            'titulo' => 'Propuesta ' . $this->faker->words(3, true),
            'contenido' => $this->faker->paragraph(),
            'estado' => BovedaPropuesta::ESTADO_PENDIENTE,
        ];
    }
}
