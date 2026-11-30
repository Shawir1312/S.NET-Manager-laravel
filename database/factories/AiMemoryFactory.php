<?php

namespace Database\Factories;

use App\Models\AiMemory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiMemory> */
class AiMemoryFactory extends Factory
{
    public function definition(): array
    {
        return ['content' => fake()->sentence(), 'created_by' => '6281'.fake()->numerify('########'), 'group_jid' => null];
    }
}
