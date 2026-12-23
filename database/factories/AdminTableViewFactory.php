<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AdminTable;
use App\Models\AdminTableView;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AdminTableView>
 */
class AdminTableViewFactory extends Factory
{
    protected $model = AdminTableView::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'table_key' => AdminTable::Orders,
            'user_id' => User::factory(),
            'name' => 'Вид '.$this->faker->unique()->numberBetween(1, 100000),
            'state' => ['filters' => []],
            'position' => 0,
        ];
    }

    public function shared(): static
    {
        return $this->state(fn (): array => ['user_id' => null]);
    }
}
