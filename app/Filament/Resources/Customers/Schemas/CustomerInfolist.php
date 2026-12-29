<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Schemas;

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentAction;
use App\Enums\MarketingConsentSource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\CustomerSegments\Support\SegmentActions;
use App\Filament\Resources\PriceLists\PriceListAssignment;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Support\CreditControls;
use App\Filament\Support\TagControls;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\LoyaltyReferral;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Services\Loyalty\ReferralFeatures;
use App\Services\Marketing\ConsentService;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Segments\SegmentMembers;
use App\Services\Users\PermissionService;
use App\Settings\B2bSettings;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

/**
 * Customer card (CA-20): account data, state (confirmation, block with the reason, deletion request, anonymization)
 * and the company requisites. The tabs of orders, addresses and wholesale applications are relation managers.
 */
final class CustomerInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('customers.view.section_main'))
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('name')->label(__('customers.view.name'))->weight('bold'),
                        TextEntry::make('email')
                            ->label(__('customers.view.email'))
                            ->copyable()
                            ->url(fn (Customer $record): ?string => $record->anonymized_at === null ? 'mailto:'.$record->email : null),
                        TextEntry::make('phone')
                            ->label(__('customers.view.phone'))
                            ->placeholder(__('customers.view.dash'))
                            ->url(fn (Customer $record): ?string => $record->phone === null ? null : 'tel:'.$record->phone),
                        TextEntry::make('group.name')->label(__('customers.view.group'))->badge()->color('gray'),
                        // CP-08: shown only while contract prices are on.
                        TextEntry::make('price_list')
                            ->label(__('b2b.price_lists.fields.price_list'))
                            ->state(fn (Customer $record): string => PriceListAssignment::listName($record))
                            ->visible(fn (): bool => PriceListAssignment::visible()),
                        TextEntry::make('created_at')->label(__('customers.view.registered'))->dateTime('d.m.Y H:i'),
                        TextEntry::make('last_login_at')->label(__('customers.view.last_login'))->dateTime('d.m.Y H:i')->placeholder(__('customers.view.dash')),
                        // SG-08.
                        TextEntry::make('segments')->label(__('segments.members.card'))->columnSpanFull()
                            ->visible(fn (): bool => SegmentActions::may('segments.view'))
                            ->state(fn (Customer $record): string => app(SegmentMembers::class)->namesOf($record->id)->implode(', '))
                            ->placeholder('—'),
                        TagControls::entry()->columnSpanFull(),
                        TextEntry::make('uuid')->label(__('customers.view.uuid'))->copyable()->columnSpanFull(),
                    ]),

                CreditControls::section(),

                Section::make(__('customers.view.section_status'))
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('email_verified_at')
                            ->label(__('customers.view.verified_at'))
                            ->dateTime('d.m.Y H:i')
                            ->placeholder(__('customers.view.not_verified'))
                            ->color(fn (Customer $record): ?string => $record->email_verified_at === null ? 'warning' : null),
                        TextEntry::make('phone_verified_at')
                            ->label(__('customers.view.phone_verified'))
                            ->state(fn (Customer $record): string => $record->phone_verified_at === null ? __('customers.view.phone_not_verified') : __('phone_verification.screen.verified'))
                            ->badge()
                            ->color(fn (Customer $record): string => $record->phone_verified_at === null ? 'gray' : 'success'),
                        TextEntry::make('is_blocked')
                            ->label(__('customers.view.blocked'))
                            ->state(fn (Customer $record): string => $record->is_blocked ? __('customers.view.blocked_yes') : __('customers.view.blocked_no'))
                            ->badge()
                            ->color(fn (Customer $record): string => $record->is_blocked ? 'danger' : 'gray'),
                        TextEntry::make('blocked_reason')
                            ->label(__('customers.view.blocked_reason'))
                            ->placeholder(__('customers.view.dash'))
                            ->visible(fn (Customer $record): bool => $record->is_blocked),
                        TextEntry::make('deletion_requested_at')
                            ->label(__('customers.view.deletion_requested'))
                            ->dateTime('d.m.Y H:i')
                            ->placeholder(__('customers.view.deletion_none'))
                            ->color(fn (Customer $record): ?string => $record->deletion_requested_at !== null ? 'danger' : null),
                        TextEntry::make('anonymized_at')
                            ->label(__('customers.view.anonymized'))
                            ->dateTime('d.m.Y H:i')
                            ->placeholder(__('customers.view.anonymized_none')),
                        TextEntry::make('consent_at')
                            ->label(__('customers.view.consent'))
                            ->state(fn (Customer $record): string => $record->consent_at === null
                                ? __('customers.view.dash')
                                : __('customers.view.consent_value', [
                                    'time' => $record->consent_at->format('d.m.Y H:i'),
                                    'ip' => $record->consent_ip ?? __('customers.view.dash'),
                                ])),
                    ]),

                // LP-45: only once invitations exist and the viewer may see them.
                Section::make(__('loyalty.referral.admin.invited'))
                    ->visible(fn (Customer $record): bool => app(ReferralFeatures::class)->used() && app(PermissionService::class)->allowsCurrent('loyalty.view'))
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        TextEntry::make('referrals_invited')
                            ->hiddenLabel()
                            ->state(fn (Customer $record): string => __('loyalty.referral.admin.invited_value', ['count' => LoyaltyReferral::query()->where('referrer_id', $record->id)->count()]))
                            ->url(fn (): string => ReferralResource::getUrl('index')),
                        TextEntry::make('referrals_invited_by')
                            ->label(__('loyalty.referral.admin.invited_by'))
                            ->state(fn (Customer $record): ?string => self::inviter($record)?->name)
                            ->url(function (Customer $record): ?string {
                                $referrer = self::inviter($record);

                                return $referrer === null ? null : CustomerResource::getUrl('view', ['record' => $referrer]);
                            })
                            ->placeholder(__('customers.view.dash')),
                    ]),

                // SB-10: only while consent is collected; the page itself needs `customers.view`.
                Section::make(__('consent.admin.section'))
                    ->visible(fn (): bool => app(MarketingFeatures::class)->consent())
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('marketing_email_state')
                            ->label(__('consent.cabinet.email'))
                            ->state(fn (Customer $record): string => self::consentState($record, MarketingChannel::Email)),
                        TextEntry::make('marketing_telegram_state')
                            ->label(__('consent.cabinet.telegram'))
                            ->state(fn (Customer $record): string => self::consentState($record, MarketingChannel::Telegram)),
                        TextEntry::make('marketing_email_failed_at')
                            ->label(__('reengagement.skip_reasons.email_undeliverable'))
                            ->formatStateUsing(fn (Customer $record): string => __('consent.admin.undeliverable', ['date' => $record->marketing_email_failed_at?->format('d.m.Y')]))
                            ->color('danger')
                            ->visible(fn (Customer $record): bool => $record->marketing_email_failed_at !== null),
                        RepeatableEntry::make('marketingConsents')
                            ->label(__('consent.admin.journal'))
                            ->columnSpanFull()
                            ->columns(['default' => 1, 'md' => 6])
                            ->schema([
                                TextEntry::make('created_at')->label(__('consent.admin.date'))->dateTime('d.m.Y H:i'),
                                TextEntry::make('channel')->label(__('consent.admin.channel'))->formatStateUsing(fn (MarketingChannel $state): string => $state->label()),
                                TextEntry::make('action')->label(__('consent.admin.action'))->formatStateUsing(fn (MarketingConsentAction $state): string => $state->label()),
                                TextEntry::make('source')->label(__('consent.admin.source'))->formatStateUsing(fn (MarketingConsentSource $state): string => $state->label()),
                                TextEntry::make('consentText.label')->label(__('consent.admin.text_version'))->placeholder('—'),
                                TextEntry::make('ip')->label(__('consent.admin.ip'))->placeholder('—')
                                    ->visible(fn (): bool => Auth::user() instanceof User && app(PermissionService::class)->allows(Auth::user(), 'customers.update')),
                            ]),
                    ]),

                Section::make(__('customers.view.section_company'))
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('company.name')->label(__('customers.view.company_name'))->placeholder(__('customers.view.company_none')),
                        TextEntry::make('company.inn')->label(__('customers.view.inn'))->placeholder(__('customers.view.dash'))->copyable(),
                        TextEntry::make('company.kpp')->label(__('customers.view.kpp'))->placeholder(__('customers.view.dash')),
                        TextEntry::make('company.ogrn')->label(__('customers.view.ogrn'))->placeholder(__('customers.view.dash')),
                        TextEntry::make('company.legal_address')->label(__('customers.view.legal_address'))->placeholder(__('customers.view.dash'))->columnSpan(['default' => 1, 'md' => 2]),
                        // CO-09: the companies of the customer and the roles, once companies were switched on.
                        TextEntry::make('companies_roles')
                            ->label(__('b2b.companies.admin.customer_card'))
                            ->listWithLineBreaks()
                            ->placeholder('—')
                            ->columnSpanFull()
                            ->visible(fn (): bool => app(B2bSettings::class)->companies_seen)
                            ->state(fn (Customer $record): array => CompanyMember::query()->with('company')->where('customer_id', $record->id)->orderBy('id')->get()
                                ->map(fn (CompanyMember $member): string => ($member->company->name ?? '').' — '.$member->role->label())->all()),
                    ]),
            ]);
    }

    /** LP-45: who invited the customer, read once for the name and the link. */
    private static function inviter(Customer $record): ?Customer
    {
        $id = $record->id;

        return once(fn (): ?Customer => LoyaltyReferral::query()->with('referrer')->where('friend_id', $id)->first()?->referrer);
    }

    /** «Есть с 12.01.2027 (Регистрация)» or «Нет». */
    private static function consentState(Customer $record, MarketingChannel $channel): string
    {
        $since = $record->{ConsentService::column($channel)};

        if ($since === null) {
            return __('consent.admin.none');
        }

        $row = $record->marketingConsents->first(fn (MarketingConsent $row): bool => $row->channel === $channel && $row->action === MarketingConsentAction::Granted);

        return __('consent.admin.given', ['date' => $since->format('d.m.Y'), 'source' => $row?->source->label() ?? '—']);
    }
}
