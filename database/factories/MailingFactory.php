<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Mailing;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Mailing>
 */
class MailingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'demo '.fake()->words(2, true),
            'code' => 'demo-'.fake()->unique()->numberBetween(1, 999999),
            'channels' => ['email'],
            'subject' => 'Тема',
            'body' => 'Текст',
        ];
    }
}
