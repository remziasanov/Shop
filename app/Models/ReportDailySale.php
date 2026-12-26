<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReportDimension;
use App\Models\Concerns\HasReportDay;
use Database\Factories\ReportDailySaleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * RP-06: sales of one day for one value of a dimension. Derived data, rebuilt from the orders.
 * Money columns are decimal strings.
 *
 * @property int $id
 * @property string $day
 * @property ReportDimension $dimension
 * @property string $dim_key
 * @property string $dim_hash sha1 of the key, set on save
 * @property string|null $label
 * @property int $orders_count
 * @property int $items_qty
 * @property string $goods_total
 * @property string $discount_total
 * @property string $delivery_total
 * @property string $revenue
 * @property string $costed_goods_total
 * @property string $cost_total
 * @property string $certificate_total
 * @property string $points_total
 */
class ReportDailySale extends Model
{
    /** @use HasFactory<ReportDailySaleFactory> */
    use HasFactory, HasReportDay;

    public $timestamps = false;

    protected $fillable = ['day', 'dimension', 'dim_key', 'label', 'orders_count', 'items_qty', 'goods_total', 'discount_total',
        'delivery_total', 'revenue', 'costed_goods_total', 'cost_total',
    ];

    protected static function booted(): void
    {
        static::saving(function (ReportDailySale $row): void {
            $row->dim_hash = sha1((string) $row->dim_key);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'certificate_total' => 'decimal:2',
            'points_total' => 'decimal:2',
            'dimension' => ReportDimension::class,
            'orders_count' => 'integer',
            'items_qty' => 'integer',
            'goods_total' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'delivery_total' => 'decimal:2',
            'revenue' => 'decimal:2',
            'costed_goods_total' => 'decimal:2',
            'cost_total' => 'decimal:2',
        ];
    }
}
