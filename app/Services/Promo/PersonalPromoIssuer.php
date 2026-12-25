<?php

declare(strict_types=1);

namespace App\Services\Promo;

use App\Enums\PromoBatchStatus;
use App\Enums\PromoScope;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\PromoCode;
use App\Models\PromoCodeBatch;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only way a personal code is made (SG-11): one use, for one customer, counted in a system batch. The caller keeps
 * the code id with its message, so a repeated job does not issue a second one.
 */
final class PersonalPromoIssuer
{
    public const CODE_LENGTH = 8;

    public const MAX_DAYS = 365;

    private const ATTEMPTS = 20;

    public function __construct(
        private readonly PromoBatchGenerator $generator,
        private readonly PromoCodeSaver $saver,
    ) {}

    public function issue(Customer $customer, PersonalPromoSpec $spec): PromoCode
    {
        $prefix = PromoCodeNormalizer::normalize($spec->prefix);

        if (strlen($prefix) > PromoBatchService::MAX_PREFIX || ($prefix !== '' && preg_match('/^[A-Z0-9-]+$/', $prefix) !== 1)) {
            throw new InvalidArgumentException(__('promo.errors.prefix_invalid'));
        }

        $problem = $this->saver->valueProblem($spec->type->value, $spec->value);

        if ($problem !== null) {
            throw new InvalidArgumentException(__('promo_admin.codes.validation.'.$problem));
        }

        if ($spec->days < 1 || $spec->days > self::MAX_DAYS || $spec->batchName === '') {
            throw new InvalidArgumentException('Invalid personal code.');
        }

        $value = $spec->type->hasValue() ? bcadd((string) $spec->value, '0', 2) : null;
        $minOrder = filled($spec->minOrderAmount) && Money::fromRubles((string) $spec->minOrderAmount) > 0
            ? Money::toRubles(Money::fromRubles((string) $spec->minOrderAmount))
            : null;

        return DB::transaction(function () use ($customer, $spec, $prefix, $value, $minOrder): PromoCode {
            $batch = $this->batch($spec, $prefix);
            $code = new PromoCode;
            $code->fill([
                'code' => $this->text($prefix),
                'name' => $batch->name,
                'type' => $spec->type,
                'value' => $value,
                'scope' => PromoScope::All,
                'include_subcategories' => false,
                'min_order_amount' => $minOrder,
                'ends_at' => now()->addDays($spec->days),
                'usage_limit' => 1,
                'per_customer_limit' => 1,
                'only_registered' => true,
                'applies_to_discounted' => $spec->appliesToDiscounted,
                'stackable_with_promotions' => $spec->stackable,
                'is_active' => true,
                'batch_id' => $batch->id,
            ]);
            $code->customer_id = $customer->id;
            $code->save();
            // The owner is the restriction: any group the customer has now or later is fine.
            $code->groups()->sync(CustomerGroup::query()->pluck('id')->all());

            $batch->count++;
            $batch->generated++;
            $batch->save();

            return $code;
        });
    }

    private function batch(PersonalPromoSpec $spec, string $prefix): PromoCodeBatch
    {
        $batch = PromoCodeBatch::query()->where('is_system', true)->where('name', $spec->batchName)->lockForUpdate()->first();

        if ($batch !== null) {
            return $batch;
        }

        $batch = new PromoCodeBatch([
            'name' => $spec->batchName,
            'prefix' => $prefix,
            'count' => 0,
            'code_length' => self::CODE_LENGTH,
            'template' => ['type' => ($spec->type)->value],
            'generated' => 0,
            'status' => PromoBatchStatus::Done,
        ]);
        $batch->is_system = true;
        $batch->save();

        return $batch;
    }

    private function text(string $prefix): string
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $text = $prefix.$this->generator->randomPart(self::CODE_LENGTH);

            if (! $this->saver->codeTaken($text)) {
                return $text;
            }
        }

        throw new RuntimeException('Could not find a free promo code.');
    }
}
