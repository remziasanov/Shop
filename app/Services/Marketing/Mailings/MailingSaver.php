<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\MailingAudience;
use App\Enums\MailingPromoMode;
use App\Enums\MailingStatus;
use App\Enums\MarketingChannel;
use App\Enums\PromoType;
use App\Exceptions\MailingException;
use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\Mailing;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Marketing\TelegramMarketingMessage;
use App\Services\Promo\PromoCodeSaver;
use App\Services\Users\PermissionService;
use App\Settings\ReengagementSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Saves a draft of a mailing (ML-14, ML-15, ML-18, ML-19). Only drafts are changed; `version` refuses the save of a
 * person who saw an older one. A change of the content asks for a new test send (ML-20).
 */
final class MailingSaver
{
    public const NAME_LENGTH = 100;

    public const SUBJECT_LENGTH = 150;

    public const BODY_LENGTH = 20000;

    public const TELEGRAM_LENGTH = 1000;

    public const BUTTON_LENGTH = 64;

    public const MAX_PRODUCTS = 6;

    public const DEMO_PREFIX = 'demo-';

    /** Fields whose change needs a new test send. */
    private const CONTENT = ['channels', 'subject', 'preheader', 'body', 'telegram_body', 'button_text', 'button_url', 'product_ids', 'promo_mode', 'promo_code_id', 'promo_params'];

    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly PermissionService $permissions,
        private readonly MailingText $text,
        private readonly MailingUrls $urls,
        private readonly MailingLinks $links,
        private readonly MailingRenderer $renderer,
        private readonly PromoCodeSaver $promoCodes,
        private readonly AgeRestrictionResolver $ages,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the form; `version` is the one the editor saw
     *
     * @throws AuthorizationException|MailingException|ValidationException
     */
    public function save(User $actor, ?Mailing $mailing, array $data): Mailing
    {
        $permission = $mailing === null ? 'mailings.create' : 'mailings.update';

        if (! $this->features->isEnabled(Mailing::kind()) || ! $this->permissions->allows($actor, $permission)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $mailing, $data): Mailing {
            if ($mailing !== null) {
                $mailing = Mailing::query()->whereKey($mailing->id)->lockForUpdate()->firstOrFail();

                if ($mailing->status !== MailingStatus::Draft) {
                    throw new MailingException(__('mailings.errors.not_draft'));
                }

                if (isset($data['version']) && (int) $data['version'] !== $mailing->version) {
                    throw new MailingException(__('mailings.errors.conflict'));
                }
            }

            $attributes = $this->normalize($data);
            $subject = $mailing ?? new Mailing(['created_by' => $actor->id]);
            $subject->fill($attributes);
            $problems = $this->problems($subject, complete: false);

            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }

            if ($mailing !== null) {
                if (array_intersect(array_keys($subject->getDirty()), self::CONTENT) !== []) {
                    $subject->forceFill(['test_sent_at' => null]);
                }

                $subject->forceFill(['version' => $mailing->version + 1]);
            }

            $subject->save();

            return $subject;
        });
    }

    /**
     * The draft of the demonstration data (NF-125): `shop:demo` switches nothing on and may run before there is a staff
     * account, so neither the switch nor a right is asked; the rules of the content are the same. Only `demo` codes.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function createDemo(array $data, ?User $author): Mailing
    {
        $mailing = new Mailing(['created_by' => $author?->id]);
        $mailing->fill($this->normalize($data));

        if (! str_starts_with((string) $mailing->code, self::DEMO_PREFIX)) {
            throw new InvalidArgumentException('Only demonstration mailings.');
        }

        $problems = $this->problems($mailing, complete: true);

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        $mailing->save();

        return $mailing;
    }

    /**
     * The unsaved mailing of the form, for the preview (ML-15).
     *
     * @param  array<string, mixed>  $data
     */
    public function draft(array $data): Mailing
    {
        return new Mailing($this->normalize($data));
    }

    /**
     * What is wrong, by field. A draft may be incomplete; `$complete` asks for everything a start or a test needs.
     *
     * @return array<string, string>
     */
    public function problems(Mailing $mailing, bool $complete): array
    {
        $errors = [];
        $email = in_array(MarketingChannel::Email->value, $mailing->channels ?? [], true);
        $telegram = in_array(MarketingChannel::Telegram->value, $mailing->channels ?? [], true);
        $add = function (string $field, string $message) use (&$errors): void {
            $errors[$field] ??= $message;
        };

        if (trim((string) $mailing->name) === '' || mb_strlen((string) $mailing->name) > self::NAME_LENGTH) {
            $add('name', __('mailings.errors.name'));
        }

        if (preg_match('/^[a-z0-9-]{1,40}$/', (string) $mailing->code) !== 1) {
            $add('code', __('mailings.errors.code'));
        } elseif (Mailing::query()->where('code', $mailing->code)->when($mailing->exists, fn ($query) => $query->whereKeyNot($mailing->id))->exists()) {
            $add('code', __('mailings.errors.code_taken'));
        }

        if (! $email && ! $telegram) {
            $add('channels', __('mailings.errors.channels'));
        }

        if ($mailing->audience === MailingAudience::Segment) {
            if ($mailing->segment_id !== null && ! CustomerSegment::query()->whereKey($mailing->segment_id)->exists()) {
                $add('segment_id', __('mailings.errors.segment'));
            } elseif ($complete && $mailing->segment_id === null) {
                $add('segment_id', __('mailings.errors.segment'));
            }
        }

        foreach (['subject' => self::SUBJECT_LENGTH, 'preheader' => self::SUBJECT_LENGTH, 'body' => self::BODY_LENGTH, 'telegram_body' => self::TELEGRAM_LENGTH, 'button_text' => self::BUTTON_LENGTH] as $field => $max) {
            if (mb_strlen((string) $mailing->{$field}) > $max) {
                $add($field, __('mailings.errors.too_long', ['max' => $max]));

                continue;
            }

            $markdown = in_array($field, ['body', 'telegram_body'], true);

            foreach ($this->text->problems((string) $mailing->{$field}, $markdown, $field === 'telegram_body') as $problem) {
                $add($field, $problem);
            }
        }

        if ($complete) {
            foreach (array_merge($email ? ['subject', 'body'] : [], $telegram ? ['telegram_body'] : []) as $field) {
                if (blank($mailing->{$field})) {
                    $add($field, __('mailings.errors.required'));
                }
            }
        }

        if (filled($mailing->button_url) && $this->urls->normalize((string) $mailing->button_url) === null) {
            $add('button_url', __('mailings.errors.link', ['url' => mb_substr((string) $mailing->button_url, 0, 80)]));
        }

        // The button is a plain label: nothing is substituted in it (ML-15).
        if (preg_match('/\{[A-Za-z_]+\}/', (string) $mailing->button_text) === 1) {
            $add('button_text', __('mailings.errors.button_variables'));
        }

        if (filled($mailing->button_url) !== filled($mailing->button_text)) {
            $add('button_text', __('mailings.errors.button'));
        }

        $this->promoProblems($mailing, $add);
        $this->productProblems($mailing, $add);

        if ($errors !== []) {
            return $errors;
        }

        $destinations = [];

        foreach ($mailing->channels as $channel) {
            foreach ($this->links->destinations($mailing, MarketingChannel::from($channel)) as $destination) {
                $destinations[MailingText::key($destination)] = true;
            }
        }

        if (count($destinations) > MailingLinks::MAX) {
            $add('body', __('mailings.errors.too_many_links', ['max' => MailingLinks::MAX]));
        }

        if ($telegram && filled($mailing->telegram_body) && $this->telegramLength($mailing) > TelegramMarketingMessage::MAX_LENGTH) {
            $add('telegram_body', __('mailings.errors.telegram_length'));
        }

        return $errors;
    }

    /**
     * ML-19: the codes a mailing may use.
     *
     * @param  callable(string, string): void  $add
     */
    private function promoProblems(Mailing $mailing, callable $add): void
    {
        $used = array_merge(...array_map(
            fn (?string $source): array => preg_match_all('/\{('.implode('|', MailingText::PROMO_VARIABLES).')\}/', (string) $source, $m) > 0 ? $m[1] : [],
            [$mailing->subject, $mailing->preheader, $mailing->body, $mailing->telegram_body, $mailing->button_text],
        ));

        if ($mailing->promo_mode === MailingPromoMode::None && $used !== []) {
            $add('promo_mode', __('mailings.errors.promo_variables', ['name' => '{'.$used[0].'}']));
        }

        if ($mailing->promo_mode === MailingPromoMode::Shared) {
            $code = $mailing->promo_code_id === null ? null : PromoCode::query()->find($mailing->promo_code_id);

            if ($code === null || $code->customer_id !== null || ! $code->is_active) {
                $add('promo_code_id', __('mailings.errors.promo_code'));
            }
        }

        if ($mailing->promo_mode === MailingPromoMode::Personal) {
            $params = $mailing->promo_params ?? [];
            $type = PromoType::tryFrom((string) ($params['type'] ?? ''));
            $value = isset($params['value']) ? (string) $params['value'] : null;

            if ($type === null) {
                $add('promo_params.type', __('mailings.errors.required'));
            } elseif (($problem = $this->promoCodes->valueProblem($type->value, $value)) !== null) {
                $add('promo_params.value', __('promo_admin.codes.validation.'.$problem));
            }

            $days = (int) ($params['days'] ?? 0);

            if ($days < 1 || $days > 365) {
                $add('promo_params.days', __('mailings.errors.days'));
            }
        }
    }

    /**
     * @param  callable(string, string): void  $add
     */
    private function productProblems(Mailing $mailing, callable $add): void
    {
        $ids = array_map('intval', $mailing->product_ids ?? []);

        if (count($ids) > self::MAX_PRODUCTS) {
            $add('product_ids', __('mailings.errors.products', ['max' => self::MAX_PRODUCTS]));

            return;
        }

        $products = $ids === [] ? collect() : Product::query()->whereKey($ids)->get();

        if ($products->count() !== count($ids)) {
            $add('product_ids', __('mailings.errors.product_missing'));
        }

        if (app(ReengagementSettings::class)->adult_in_messages) {
            return;
        }

        foreach ($products as $product) {
            if ($this->ages->forProduct($product) !== null) {
                $add('product_ids', __('mailings.errors.adult', ['name' => $product->name]));
            }
        }
    }

    /** The visible length of the longest Telegram message these texts can make. */
    private function telegramLength(Mailing $mailing): int
    {
        try {
            $customer = new Customer(['name' => str_repeat('Ш', 255)]);
            $promo = $mailing->promo_mode === MailingPromoMode::None ? null
                : ['code' => str_repeat('W', 40), 'discount' => Money::format(9_999_999_999), 'until' => '31.12.2099'];
            $content = $this->renderer->content($mailing, $customer, MarketingChannel::Telegram, $promo);
            $label = trim(app(ReengagementSettings::class)->ad_label);
            $text = ($label === '' ? '' : $label."\n\n").$content->telegramHtml;

            return mb_strlen(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        } catch (Throwable $e) {
            report($e);

            return TelegramMarketingMessage::MAX_LENGTH + 1;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        $string = fn (string $key): ?string => filled($data[$key] ?? null) && is_string($data[$key]) ? trim($data[$key]) : null;
        $channels = array_values(array_intersect(
            array_map(fn (MarketingChannel $channel): string => $channel->value, MarketingChannel::cases()),
            array_filter((array) ($data['channels'] ?? []), 'is_string'),
        ));
        $audience = $data['audience'] ?? null;
        $audience = $audience instanceof MailingAudience ? $audience : (MailingAudience::tryFrom((string) $audience) ?? MailingAudience::All);
        $mode = $data['promo_mode'] ?? null;
        $mode = $mode instanceof MailingPromoMode ? $mode : (MailingPromoMode::tryFrom((string) $mode) ?? MailingPromoMode::None);
        $int = fn (string $key, int $default, int $min, int $max): int => min($max, max($min, filled($data[$key] ?? null) ? (int) $data[$key] : $default));
        $scheduled = null;

        if (filled($data['scheduled_at'] ?? null)) {
            try {
                $scheduled = CarbonImmutable::parse((string) $data['scheduled_at']);
            } catch (Throwable) {
                throw ValidationException::withMessages(['scheduled_at' => __('mailings.errors.date')]);
            }
        }

        $params = (array) ($data['promo_params'] ?? []);

        return [
            'name' => trim((string) ($data['name'] ?? '')),
            'code' => mb_strtolower(trim((string) ($data['code'] ?? ''))),
            'channels' => $channels,
            'audience' => $audience,
            'segment_id' => $audience === MailingAudience::Segment && filled($data['segment_id'] ?? null) ? (int) $data['segment_id'] : null,
            'subject' => $string('subject'),
            'preheader' => $string('preheader'),
            'body' => $string('body'),
            'telegram_body' => in_array(MarketingChannel::Telegram->value, $channels, true) ? $string('telegram_body') : null,
            'button_text' => $string('button_text'),
            'button_url' => $string('button_url'),
            'product_ids' => array_values(array_unique(array_map('intval', array_filter((array) ($data['product_ids'] ?? []))))),
            'promo_mode' => $mode,
            'promo_code_id' => $mode === MailingPromoMode::Shared && filled($data['promo_code_id'] ?? null) ? (int) $data['promo_code_id'] : null,
            'promo_params' => $mode === MailingPromoMode::Personal ? [
                'type' => (string) ($params['type'] ?? ''),
                'value' => filled($params['value'] ?? null) ? str_replace(',', '.', trim((string) $params['value'])) : null,
                'days' => (int) ($params['days'] ?? 14),
                'min_total' => filled($params['min_total'] ?? null) ? str_replace(',', '.', trim((string) $params['min_total'])) : null,
                'stackable' => (bool) ($params['stackable'] ?? false),
            ] : null,
            'exclude_recent_days' => $int('exclude_recent_days', app(ReengagementSettings::class)->mailing_min_interval_days, 0, 365),
            'scheduled_at' => $scheduled,
            'send_days' => $int('send_days', 7, 1, 30),
        ];
    }
}
