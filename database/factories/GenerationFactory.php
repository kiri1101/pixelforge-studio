<?php

namespace Database\Factories;

use App\Generations\Generation;
use App\Generations\Status;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    protected $model = Generation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'client_submission_id' => (string) Str::uuid(),
            'api_key_label' => 'dev',
            'prompt' => 'A lighthouse at dawn, oil on canvas',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
            'status' => Status::Pending,
            'markup' => '1.25',
            'estimate_min_usd' => '0.0500',
            'estimate_max_usd' => '0.0900',
        ];
    }
}
