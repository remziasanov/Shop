<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\MailTemplateKey;
use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerSegment;
use App\Models\Mailing;
use App\Models\MailTemplate;
use App\Models\MarketingMessage;
use App\Models\User;
use App\Services\Marketing\ConsentService;
use App\Services\Marketing\Mailings\MailingPreparer;
use App\Services\Marketing\Mailings\MailingSaver;
use App\Services\Marketing\Mailings\MailingService;
use App\Services\Segments\CustomerStatsCalculator;
use App\Services\Segments\SegmentConditions;
use App\Services\Segments\SegmentService;
use App\Services\Users\PermissionService;
use Illuminate\Support\Str;
use Throwable;

/**
 * Demo data of version 3.3 (NF-125): demonstration customers, a third of them with consent, their figures, the six
 * ready segments, a draft mailing, a finished one with journal rows in final states and one changed letter. No switch
 * is turned on and nothing is sent or queued. Everything is recognised by the `demo` prefix and removed by `--fresh`.
 * On a shop with real customers only the segments and the draft are made. Idempotent.
 */
final class DemoMarketingSeeder
{
    public const EMAIL = 'demo-customer-%d@example.test';

    public const PREFIX = 'demo';

    public const DRAFT_CODE = 'demo-draft';

    public const SENT_CODE = 'demo-sale';

    public const TEMPLATE_SUBJECT = 'demo: спасибо за заказ {order_number}';

    private const CUSTOMERS = 9;

    private const NAMES = ['Анна', 'Борис', 'Виктор', 'Галина', 'Дмитрий', 'Елена', 'Жанна', 'Захар', 'Ирина'];

    public function __construct(
        private readonly ConsentService $consent,
        private readonly CustomerStatsCalculator $figures,
        private readonly MailingSaver $saver,
        private readonly MailingService $mailings,
        private readonly PermissionService $permissions,
    ) {}

    public function run(): void
    {
        $real = $this->hasRealCustomers();
        $customers = $real ? [] : $this->customers();

        if ($customers !== []) {
            foreach (array_values(array_filter($customers, fn (Customer $customer, int $index): bool => $index % 3 === 0, ARRAY_FILTER_USE_BOTH)) as $customer) {
                $this->consent->grantDemo($customer);
            }

            $this->figures->calculate(array_map(fn (Customer $customer): int => $customer->id, $customers), evenWhenOff: true);
        }

        $this->segments();
        $this->draft();

        if ($customers !== []) {
            $this->finished($customers);
            $this->template();
        }
    }

    public function fresh(): void
    {
        // Only the demo's own records: staff may use the same prefix for real ones.
        Mailing::query()->whereIn('code', [self::DRAFT_CODE, self::SENT_CODE])->get()->each->delete();

        foreach (CustomerSegment::query()->where('name', 'like', self::PREFIX.' · %')->get() as $segment) {
            try {
                $segment->delete();
            } catch (Throwable) {
                // A promo code of the owner uses it.
            }
        }

        MailTemplate::query()->where('subject', self::TEMPLATE_SUBJECT)->delete();

        foreach (Customer::query()->where('email', 'like', str_replace('%d', '%', self::EMAIL))->get() as $customer) {
            try {
                $customer->delete();
            } catch (Throwable) {
                // Requests of the demo customer stay with them.
            }
        }
    }

    private function hasRealCustomers(): bool
    {
        return Customer::query()->whereNull('anonymized_at')
            ->where('email', 'not like', '%@example.test')->where('email', 'not like', '%@example.com')->exists();
    }

    /**
     * @return list<Customer>
     */
    private function customers(): array
    {
        $customers = [];
        $group = CustomerGroup::retail()->id;

        foreach (range(1, self::CUSTOMERS) as $number) {
            $email = sprintf(self::EMAIL, $number);
            $customer = Customer::query()->where('email', $email)->first();

            if ($customer === null) {
                $customer = new Customer;
                $customer->forceFill([
                    'name' => self::NAMES[$number - 1],
                    'email' => $email,
                    'password' => Str::random(40),
                    'email_verified_at' => now(),
                    'consent_at' => now(),
                    'customer_group_id' => $group,
                ])->save();
            }

            $customers[] = $customer;
        }

        return $customers;
    }

    private function segments(): void
    {
        foreach (SegmentService::presets() as $key => $conditions) {
            $name = self::PREFIX.' · '.__('segments.presets.'.$key);

            if (CustomerSegment::query()->where('name', $name)->exists() || CustomerSegment::query()->count() >= SegmentService::MAX_SEGMENTS) {
                continue;
            }

            CustomerSegment::query()->create(['name' => $name, 'conditions' => SegmentConditions::fromArray($conditions)->items, 'is_active' => true]);
        }
    }

    private function draft(): void
    {
        if (Mailing::query()->where('code', self::DRAFT_CODE)->exists()) {
            return;
        }

        $this->saver->createDemo([
            'name' => 'demo · Новинки недели',
            'code' => self::DRAFT_CODE,
            'channels' => [MarketingChannel::Email->value],
            'subject' => 'Новинки в {shop_name}',
            'body' => "Здравствуйте, {name}!\n\nЗагляните в [каталог](/catalog): мы добавили новые товары.",
            'button_text' => 'В каталог',
            'button_url' => '/catalog',
        ], $this->author());
    }

    /**
     * A mailing that is over: the rows are written in their final states, never queued.
     *
     * @param  list<Customer>  $customers
     */
    private function finished(array $customers): void
    {
        if (Mailing::query()->where('code', self::SENT_CODE)->exists()) {
            return;
        }

        $when = now()->subDays(5);
        $author = $this->author();
        $mailing = $this->saver->createDemo([
            'name' => 'demo · Распродажа',
            'code' => self::SENT_CODE,
            'channels' => [MarketingChannel::Email->value],
            'subject' => 'Распродажа в {shop_name}',
            'body' => 'Здравствуйте, {name}! Скидки всю неделю.',
        ], $author);

        foreach ($customers as $index => $customer) {
            if ($index % 3 !== 0) {
                continue;
            }

            $skip = $index === 6;
            $row = new MarketingMessage;
            $row->forceFill([
                'kind' => MarketingMessageKind::Mailing,
                'channel' => MarketingChannel::Email,
                'customer_id' => $customer->id,
                'mailing_id' => $mailing->id,
                'subject_type' => MailingPreparer::SUBJECT_TYPE,
                'subject_id' => $mailing->id,
                'dedupe_key' => 'mailing:'.$mailing->id.':'.$customer->id.':'.MarketingChannel::Email->value,
                'priority' => MarketingMessageKind::Mailing->priority(),
                'status' => $skip ? MarketingMessageStatus::Skipped : MarketingMessageStatus::Sent,
                'skip_reason' => $skip ? MarketingSkipReason::NoConsent : null,
                'send_started_at' => $skip ? null : $when,
                'sent_at' => $skip ? null : $when,
                'created_at' => $when,
            ])->save();
        }

        $this->mailings->closeDemo($mailing, $when, $author);
    }

    /** The first staff account that may send mailings (the administrator); none on an empty installation. */
    private function author(): ?User
    {
        return User::query()->where('is_active', true)->orderBy('id')->limit(100)->get()
            ->first(fn (User $user): bool => $this->permissions->allows($user, 'mailings.send'));
    }

    private function template(): void
    {
        $key = MailTemplateKey::OrderPlaced->value;

        if (MailTemplate::query()->where('key', $key)->exists()) {
            return;
        }

        MailTemplate::query()->create([
            'key' => $key,
            'subject' => self::TEMPLATE_SUBJECT,
            'intro' => "Здравствуйте, {customer_name}!\n\nСпасибо за заказ в магазине {shop_name}.",
        ]);
    }
}
