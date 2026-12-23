<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasReportDay;
use Database\Factories\ReportDailyProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * RP-06: sales of one day of a product or variant. 0 means «none» (deleted product, no variant, no category); there are
 * no foreign keys, so a deleted product keeps its history. Money columns are decimal strings.
 *
 * @property int $id
 * @property string $day
 * @property int $product_id
 * @property int $variant_id
 * @property int $category_id
 * @property int $orders_count
 * @property int $qty
 * @property string $goods_total
 * @property int $costed_qty
 * @property string $costed_goods_total
 * @property string $cost_total
 */
class ReportDailyProduct extends Model
{
    /** @use HasFactory<ReportDailyProductFactory> */
    use HasFactory, HasReportDay;

    public $timestamps = false;

    protected $fillable = ['day', 'product_id', 'variant_id', 'category_id', 'orders_count', 'qty', 'goods_total', 'costed_qty',
        'costed_goods_total', 'cost_total',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'variant_id' => 'integer',
            'category_id' => 'integer',
            'orders_count' => 'integer',
            'qty' => 'integer',
            'goods_total' => 'decimal:2',
            'costed_qty' => 'integer',
            'costed_goods_total' => 'decimal:2',
            'cost_total' => 'decimal:2',
        ];
    }
}
