<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ExchangeFormat;
use App\Enums\ExchangeMissingUnits;
use App\Enums\ExchangeSchedule;
use App\Enums\ExchangeSourceKind;
use App\Models\ExchangeSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExchangeSource>
 */
class ExchangeSourceFactory extends Factory
{
    protected $model = ExchangeSource::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Source '.fake()->unique()->numberBetween(1, 99999),
            'code' => 'src-'.fake()->unique()->numberBetween(1, 999999),
            'kind' => ExchangeSourceKind::Folder,
            'format' => ExchangeFormat::Xlsx,
            'schedule' => ExchangeSchedule::Hourly,
            'missing_units' => ExchangeMissingUnits::Keep,
            'is_active' => true,
        ];
    }

    public function url(string $url = 'https://files.example.com/stock.xlsx'): static
    {
        return $this->state(fn (): array => ['kind' => ExchangeSourceKind::Url, 'url' => $url, 'url_host' => (string) parse_url($url, PHP_URL_HOST)]);
    }
}
