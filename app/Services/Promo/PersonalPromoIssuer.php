<?php

declare(strict_types=1);

namespace App\Services\Promo;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageStatus;
use App\Enums\PromoBatchStatus;
use App\Enums\PromoScope;
use App\Models\Customer;
use App\Models\MarketingMessage;
use App\Models\PromoCode;
use App\Models\PromoCodeBatch;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only way a personal code is made (SG-11): one use, for one customer, counted in a system batch. {@see issue()} only makes a
 * code; advertising messages use {@see issueForMessage()} and {@see release()}.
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
            $this->saveUnderNewText($code, $prefix);
            // The owner is the restriction: any group the customer has now or later is fine. One INSERT (NF-118).
            DB::table('promo_code_groups')->insertUsing(
                ['promo_code_id', 'customer_group_id'],
                DB::table('customer_groups')->selectRaw('?, id', [$code->id]),
            );

            $batch->count++;
            $batch->generated++;
            $batch->save();

            return $code;
        });
    }

    /**
     * AC-07, TC-08, ML-19: the code of an outbox row. It is stored on the row before sending, so a repeated try uses the
     * same one (NF-119), and both channels of one reason share it. There is never a second code for a reason.
     *
     * @return PromoCode|null null when the code of the reason has expired, is used up or was switched off
     */
    public function issueForMessage(MarketingMessage $message, Customer $customer, PersonalPromoSpec $spec): ?PromoCode
    {
        // The row has its code already (a mailing issues them while it is prepared): nothing to lock or write (NF-118).
        $stored = $message->promo_code_id === null ? null : PromoCode::query()->find($message->promo_code_id);

        if ($stored !== null) {
            return $this->usable($stored) ? $stored : null;
        }

        return DB::transaction(function () use ($message, $customer, $spec): ?PromoCode {
            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();

            $code = $this->existing($message) ?? $this->issue($customer, $spec);

            MarketingMessage::query()->whereKey($message->id)->update(['promo_code_id' => $code->id]);
            $message->promo_code_id = $code->id;

            return $this->usable($code) ? $code : null;
        });
    }

    private function usable(PromoCode $code): bool
    {
        return $code->is_active && ($code->ends_at === null || $code->ends_at->isFuture())
            && ($code->usage_limit === null || $code->usage_count < $code->usage_limit);
    }

    /**
     * Narrows a bulk cancellation to the rows whose release may switch a code off: they carry one, or a row of the same
     * customer and kind does (the other channel may have received it first, ML-19).
     *
     * @param  Builder<MarketingMessage>  $query
     * @return Builder<MarketingMessage>
     */
    public function mayHoldCode(Builder $query): Builder
    {
        return $query->where(fn (Builder $either) => $either->whereNotNull('marketing_messages.promo_code_id')->orWhereExists(
            fn ($other) => $other->selectRaw('1')->from('marketing_messages as coded')
                ->whereColumn('coded.customer_id', 'marketing_messages.customer_id')
                ->whereColumn('coded.kind', 'marketing_messages.kind')
                ->whereNotNull('coded.promo_code_id'),
        ));
    }

    /**
     * The message will never be sent: the code of its reason is switched off unless another message carries it, the
     * other channel still waits for it, or it was used.
     */
    public function release(MarketingMessage $message): void
    {
        $codeId = MarketingMessage::query()->whereKey($message->id)->value('promo_code_id')
            ?? $this->reason($message)->whereNotNull('promo_code_id')->value('promo_code_id');

        if ($codeId === null) {
            return;
        }

        $waiting = [MarketingMessageStatus::Queued->value, MarketingMessageStatus::Sending->value];
        $shared = MarketingMessage::query()->where('promo_code_id', $codeId)->whereKeyNot($message->id)
            ->whereIn('status', [...$waiting, MarketingMessageStatus::Sent->value, MarketingMessageStatus::Unknown->value])->exists()
            || $this->reason($message)->whereKeyNot($message->id)->whereIn('status', $waiting)->exists();
        $code = PromoCode::query()->find($codeId);

        if ($shared || $code === null || $code->customer_id === null || $code->usage_count > 0) {
            return;
        }

        $code->forceFill(['is_active' => false])->save();
        // Only what this service put there; `updated_at` of the cart stays.
        DB::table('carts')->where('customer_id', $code->customer_id)->where('promo_code', $code->code)
            ->where('promo_applied_manually', false)->update(['promo_code' => null]);
    }

    /** The code of this message or of the other channel of the same reason, whatever its state, in one query. */
    private function existing(MarketingMessage $message): ?PromoCode
    {
        return PromoCode::query()
            ->whereIn('id', $this->reason($message)->whereNotNull('promo_code_id')->select('promo_code_id'))
            ->first();
    }

    /**
     * The rows of one reason: the same dedupe key but for the channel at its end (cart version, welcome, last order),
     * for a mailing the same subject.
     *
     * @return Builder<MarketingMessage>
     */
    private function reason(MarketingMessage $message): Builder
    {
        $suffix = ':'.$message->channel->value;
        $keys = [$message->dedupe_key];

        if (str_ends_with($message->dedupe_key, $suffix)) {
            $reason = substr($message->dedupe_key, 0, -strlen($suffix));
            $keys = array_map(fn (MarketingChannel $channel): string => $reason.':'.$channel->value, MarketingChannel::cases());
        }

        return MarketingMessage::query()
            ->where('customer_id', $message->customer_id)
            ->where('kind', $message->kind->value)
            ->where(fn (Builder $query) => $query
                ->whereIn('dedupe_key', $keys)
                ->when($message->subject_type === 'mailing', fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query
                    ->where('subject_type', $message->subject_type)
                    ->where('subject_id', $message->subject_id))));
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

    /**
     * Saves the code under a free random text: the unique index decides, so there is no read before the insert.
     */
    private function saveUnderNewText(PromoCode $code, string $prefix): void
    {
        for ($attempt = 1; ; $attempt++) {
            $code->code = $prefix.$this->generator->randomPart(self::CODE_LENGTH);

            try {
                $code->save();

                return;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }
}
