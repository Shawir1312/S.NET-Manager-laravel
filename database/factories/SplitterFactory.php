<?php

namespace Database\Factories;

use App\Models\Router;
use App\Models\Splitter;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Splitter> */
class SplitterFactory extends Factory
{
    public function definition(): array
    {
        return [
            'router_id' => Router::factory(),
            'pon_port' => 1,
            'name' => 'SPL-'.fake()->unique()->numerify('##'),
            'ratio' => 2,
            'latitude' => fake()->latitude(0.7, 0.8),
            'longitude' => fake()->longitude(127.3, 127.4),
        ];
    }
}
