<?php

namespace Database\Factories;

use App\Models\AllowedHost;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AllowedHost> */
class AllowedHostFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'host' => fake()->unique()->slug(2).'.test',
            'is_active' => true,
        ];
    }
}
