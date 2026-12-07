<?php

namespace Database\Factories;

use App\Models\WorkflowTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WorkflowTemplate> */
class WorkflowTemplateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'id' => fake()->uuid(),
            'name' => fake()->sentence(3),
            'description' => fake()->sentence(),
            'nodes' => ['start' => ['id' => 'start', 'subsystem' => 'start', 'next' => []]],
        ];
    }
}
