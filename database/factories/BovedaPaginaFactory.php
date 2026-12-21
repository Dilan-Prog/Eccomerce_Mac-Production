<?php

namespace Database\Factories;

use App\Models\BovedaNota;
use App\Models\BovedaPagina;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BovedaPagina> */
class BovedaPaginaFactory extends Factory
{
    protected $model = BovedaPagina::class;

    public function definition(): array
    {
        return [
            'nota_id' => BovedaNota::factory(),
            'numero' => 1,
            'texto' => $this->faker->paragraphs(3, true),
        ];
    }
}
