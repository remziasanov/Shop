<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftCertificates\Support;

use App\Enums\CertificateBasis;
use App\Enums\ExportType;
use App\Enums\GiftCertificateStatus;
use App\Exceptions\CertificateException;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\User;
use App\Services\Certificates\CertificateBatchService;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Certificates\CertificateGrants;
use App\Services\Certificates\CertificateService;
use App\Services\Certificates\IssueData;
use App\Services\Users\PermissionService;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * The actions of the certificate list and card (GC-05, GC-06, GC-26, GC-32). Visibility follows the policy; the service
 * checks the right again. No action takes or keeps a code: codes are shown by CertificateController only.
 */
final class CertificateActions
{
    public static function issue(): Action
    {
        return Action::make('issue')
            ->label(__('certificates.actions.issue'))
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => Gate::allows('create', GiftCertificate::class))
            ->modalHeading(__('certificates.actions.issue'))
            ->modalWidth('2xl')
            ->schema([
                ...self::termFields(),
                ...self::basisFields(true),
                TextInput::make('recipient_name')->label(__('certificates.fields.recipient_name'))->maxLength(100),
                TextInput::make('recipient_email')->label(__('certificates.fields.recipient_email'))->email()->maxLength(255),
                Textarea::make('message')->label(__('certificates.fields.message'))->maxLength(500)->rows(2),
                self::customerSelect(),
                Toggle::make('send')->label(__('certificates.sending.toggle')),
            ])
            ->action(function (array $data) {
                abort_unless(Gate::allows('create', GiftCertificate::class), 403);
                $user = self::user();

                $certificate = self::attempt(fn (): GiftCertificate => app(CertificateService::class)->issue($user, new IssueData(
                    amount: self::kopecks($data['amount'] ?? null),
                    basis: CertificateBasis::from((string) $data['basis']),
                    reason: (string) ($data['reason'] ?? ''),
                    expiresAt: self::expiry($data),
                    saleAmount: filled($data['sale_amount'] ?? null) ? self::kopecks($data['sale_amount']) : null,
                    saleDocument: $data['sale_document'] ?? null,
                    customerId: self::mayPickCustomer() && filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null,
                    recipientName: $data['recipient_name'] ?? null,
                    recipientEmail: $data['recipient_email'] ?? null,
                    message: $data['message'] ?? null,
                )));

                if ($certificate === null) {
                    return null;
                }

                if (($data['send'] ?? false) && self::attempt(fn () => app(CertificateService::class)->send($user, $certificate, justIssued: true)) !== null) {
                    Notification::make()->success()->title(__('certificates.sending.queued'))->send();
                }

                app(CertificateGrants::class)->put($certificate->id, CertificateGrants::SCREEN, $user->id, justIssued: true);
                app(CertificateGrants::class)->put($certificate->id, CertificateGrants::SEND, $user->id, justIssued: true);

                return redirect()->route('admin.certificates.code', ['certificate' => $certificate->id]);
            });
    }

    public static function issueBatch(): Action
    {
        return Action::make('issueBatch')
            ->label(__('certificates.actions.issue_batch'))
            ->icon('heroicon-o-queue-list')
            ->color('gray')
            ->visible(fn (): bool => Gate::allows('create', GiftCertificate::class))
            ->modalHeading(__('certificates.actions.issue_batch'))
            ->modalWidth('2xl')
            ->schema([
                TextInput::make('name')->label(__('certificates.fields.batch_name'))->required()->maxLength(150),
                TextInput::make('count')->label(__('certificates.fields.count'))->numeric()->integer()->required()
                    ->minValue(CertificateBatchService::MIN_COUNT)->maxValue(CertificateBatchService::MAX_COUNT),
                ...self::termFields(),
                ...self::basisFields(false),
            ])
            ->action(function (array $data): void {
                abort_unless(Gate::allows('create', GiftCertificate::class), 403);

                $batch = self::attempt(fn () => app(CertificateBatchService::class)->create(
                    self::user(),
                    (string) $data['name'],
                    (int) $data['count'],
                    self::kopecks($data['amount'] ?? null),
                    self::expiry($data),
                    CertificateBasis::from((string) $data['basis']),
                    (string) ($data['reason'] ?? ''),
                ));

                if ($batch !== null) {
                    Notification::make()->success()->title(__('certificates.notifications.batch_started', ['count' => $batch->count]))->send();
                }
            });
    }

    public static function exportList(): Action
    {
        return Action::make('export')
            ->label(__('certificates.actions.export'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (): bool => self::allows('gift_certificates.export'))
            ->action(function (): void {
                abort_unless(self::allows('gift_certificates.export'), 403);
                ListExports::start([], self::user(), ExportType::Certificates);
            });
    }

    public static function findByCode(): Action
    {
        return Action::make('findByCode')
            ->label(__('certificates.find.title'))
            ->icon('heroicon-o-magnifying-glass')
            ->color('gray')
            ->visible(fn (): bool => self::allows('gift_certificates.redeem') || self::allows('gift_certificates.reveal'))
            ->url(fn (): string => route('admin.certificates.find-form'));
    }

    /**
     * «Показать код»: the one-time grant, then the plain page (GC-32).
     */
    public static function showCode(): Action
    {
        return Action::make('showCode')
            ->label(__('certificates.actions.show_code'))
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->visible(fn (GiftCertificate $record): bool => Gate::allows('reveal', $record))
            ->action(function (GiftCertificate $record) {
                abort_unless(Gate::allows('reveal', $record), 403);
                app(CertificateGrants::class)->put($record->id, CertificateGrants::SCREEN, self::user()->id);

                return redirect()->route('admin.certificates.code', ['certificate' => $record->id]);
            });
    }

    /** GC-31: the letter to the recipient. */
    public static function send(): Action
    {
        return Action::make('send')
            ->label(__('certificates.sending.action'))
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->visible(fn (GiftCertificate $record): bool => Gate::allows('reveal', $record) && filled($record->recipient_email)
                && app(CertificateFeatures::class)->enabled() && in_array($record->status, [GiftCertificateStatus::Active, GiftCertificateStatus::Used], true))
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.loyalty.certificate_send'))
            ->action(function (GiftCertificate $record): void {
                abort_unless(Gate::allows('reveal', $record), 403);

                if (self::attempt(fn () => app(CertificateService::class)->send(self::user(), $record)) !== null) {
                    Notification::make()->success()->title(__('certificates.sending.queued'))->send();
                }
            });
    }

    public static function downloadPdf(): Action
    {
        return Action::make('downloadPdf')
            ->label(__('certificates.actions.pdf'))
            ->icon('heroicon-o-document-arrow-down')
            ->color('gray')
            ->visible(fn (GiftCertificate $record): bool => Gate::allows('reveal', $record))
            ->url(fn (GiftCertificate $record): string => route('admin.certificates.pdf', ['certificate' => $record->id]));
    }

    public static function block(): Action
    {
        return self::reasonAction('block', 'heroicon-o-lock-closed', 'warning', 'update',
            [GiftCertificateStatus::Active, GiftCertificateStatus::Used],
            fn (GiftCertificate $record, array $data) => app(CertificateService::class)->block(self::user(), $record, (string) $data['reason'], (int) $data['version']));
    }

    public static function unblock(): Action
    {
        return Action::make('unblock')
            ->label(__('certificates.actions.unblock'))
            ->icon('heroicon-o-lock-open')
            ->color('gray')
            ->visible(fn (GiftCertificate $record): bool => Gate::allows('update', $record) && $record->status === GiftCertificateStatus::Blocked)
            ->fillForm(fn (GiftCertificate $record): array => ['version' => $record->version])
            ->schema([Hidden::make('version')])
            ->requiresConfirmation()
            ->action(function (GiftCertificate $record, array $data): void {
                abort_unless(Gate::allows('update', $record), 403);
                self::done(self::attempt(fn () => app(CertificateService::class)->unblock(self::user(), $record, (int) $data['version'])));
            });
    }

    public static function extend(): Action
    {
        return Action::make('extend')
            ->label(__('certificates.actions.extend'))
            ->icon('heroicon-o-calendar')
            ->color('gray')
            ->visible(fn (GiftCertificate $record): bool => Gate::allows('update', $record) && $record->expires_at !== null && $record->status !== GiftCertificateStatus::Voided)
            ->fillForm(fn (GiftCertificate $record): array => ['version' => $record->version])
            ->schema([
                Hidden::make('version'),
                DatePicker::make('date')->label(__('certificates.fields.new_date'))->required()->minDate(now()->addDay()->startOfDay()),
            ])
            ->action(function (GiftCertificate $record, array $data): void {
                abort_unless(Gate::allows('update', $record), 403);
                self::done(self::attempt(fn () => app(CertificateService::class)->extend(self::user(), $record, CarbonImmutable::parse((string) $data['date']), (int) $data['version'])));
            });
    }

    public static function adjust(): Action
    {
        return Action::make('adjust')
            ->label(__('certificates.actions.adjust'))
            ->icon('heroicon-o-banknotes')
            ->color('gray')
            ->modalDescription(__('help_actions.loyalty.certificate_adjust'))
            ->visible(fn (GiftCertificate $record): bool => Gate::allows('adjust', $record) && ! in_array($record->status, [GiftCertificateStatus::Voided, GiftCertificateStatus::Expired], true))
            ->fillForm(fn (GiftCertificate $record): array => ['version' => $record->version])
            ->schema([
                Hidden::make('version'),
                TextInput::make('amount')->label(__('certificates.fields.adjust_amount'))->helperText(__('certificates.fields.adjust_hint'))->required()->regex('/^-?\d+([.,]\d{1,2})?$/'),
                Textarea::make('reason')->label(__('certificates.fields.reason'))->helperText(__('certificates.fields.reason_hint'))->required()->maxLength(255)->rows(2),
            ])
            ->action(function (GiftCertificate $record, array $data): void {
                abort_unless(Gate::allows('adjust', $record), 403);
                self::done(self::attempt(fn () => app(CertificateService::class)->adjust(self::user(), $record, self::kopecks($data['amount']), (string) $data['reason'], (int) $data['version'])));
            });
    }

    public static function void(): Action
    {
        return self::reasonAction('void', 'heroicon-o-x-circle', 'danger', 'adjust',
            [GiftCertificateStatus::Active, GiftCertificateStatus::Used, GiftCertificateStatus::Blocked, GiftCertificateStatus::Expired],
            fn (GiftCertificate $record, array $data) => app(CertificateService::class)->void(self::user(), $record, (string) $data['reason'], (int) $data['version']));
    }

    public static function editDetails(): Action
    {
        return Action::make('editDetails')
            ->label(__('certificates.actions.edit'))
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->visible(fn (GiftCertificate $record): bool => Gate::allows('update', $record) && $record->status !== GiftCertificateStatus::Voided)
            ->fillForm(fn (GiftCertificate $record): array => [
                'version' => $record->version,
                'recipient_name' => $record->recipient_name,
                'recipient_email' => $record->recipient_email,
                'message' => $record->message,
                'customer_id' => $record->customer_id,
            ])
            ->schema([
                Hidden::make('version'),
                TextInput::make('recipient_name')->label(__('certificates.fields.recipient_name'))->maxLength(100),
                TextInput::make('recipient_email')->label(__('certificates.fields.recipient_email'))->email()->maxLength(255),
                Textarea::make('message')->label(__('certificates.fields.message'))->maxLength(500)->rows(2),
                self::customerSelect(),
            ])
            ->action(function (GiftCertificate $record, array $data): void {
                abort_unless(Gate::allows('update', $record), 403);
                // Without the right to see customers the field is absent: the binding stays as it is.
                $customer = self::mayPickCustomer() ? (filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null) : $record->customer_id;

                self::done(self::attempt(fn () => app(CertificateService::class)->updateDetails(
                    self::user(), $record, $data['recipient_name'] ?? null, $data['recipient_email'] ?? null, $data['message'] ?? null, $customer, (int) $data['version'],
                )));
            });
    }

    /**
     * @return list<Action>
     */
    public static function card(): array
    {
        return [self::showCode(), self::downloadPdf(), self::send(), self::editDetails(), self::extend(), self::block(), self::unblock(), self::adjust(), self::void()];
    }

    /**
     * @param  list<GiftCertificateStatus>  $statuses
     * @param  Closure(GiftCertificate, array<string, mixed>): mixed  $run
     */
    private static function reasonAction(string $name, string $icon, string $color, string $ability, array $statuses, Closure $run): Action
    {
        return Action::make($name)
            ->label(__('certificates.actions.'.$name))
            ->icon($icon)
            ->color($color)
            // HN-14: voiding cannot be undone; blocking can (there is «Разблокировать»).
            ->modalDescription($name === 'void' ? __('help_actions.loyalty.certificate_void') : null)
            ->visible(fn (GiftCertificate $record): bool => Gate::allows($ability, $record) && in_array($record->status, $statuses, true))
            ->fillForm(fn (GiftCertificate $record): array => ['version' => $record->version])
            ->schema([
                Hidden::make('version'),
                Textarea::make('reason')->label(__('certificates.fields.reason'))->helperText(__('certificates.fields.reason_hint'))->required()->maxLength(255)->rows(2),
            ])
            ->action(function (GiftCertificate $record, array $data) use ($ability, $run): void {
                abort_unless(Gate::allows($ability, $record), 403);
                self::done(self::attempt(fn () => $run($record, $data)));
            });
    }

    /**
     * @return list<Component>
     */
    private static function termFields(): array
    {
        return [
            TextInput::make('amount')->label(__('certificates.fields.amount'))->numeric()->integer()->required()
                ->minValue(CertificateFeatures::MIN_AMOUNT_RUBLES)
                ->maxValue(fn (): int => app(CertificateFeatures::class)->maxAmountRubles()),
            Select::make('expiry_mode')->label(__('certificates.fields.expiry_mode'))->options([
                'days' => __('certificates.expiry_mode.days'),
                'date' => __('certificates.expiry_mode.date'),
                'none' => __('certificates.expiry_mode.none'),
            ])->default(fn (): string => app(LoyaltySettings::class)->certificate_default_days > 0 ? 'days' : 'none')
                ->live()->required()->selectablePlaceholder(false),
            TextInput::make('days')->label(__('certificates.fields.days'))->numeric()->integer()->minValue(1)->maxValue(3650)
                ->default(fn (): int => max(1, app(LoyaltySettings::class)->certificate_default_days))
                ->visible(fn (Get $get): bool => $get('expiry_mode') === 'days')->required(),
            DatePicker::make('date')->label(__('certificates.fields.date'))->minDate(now()->addDay()->startOfDay())
                ->visible(fn (Get $get): bool => $get('expiry_mode') === 'date')->required(),
        ];
    }

    /**
     * @return list<Component>
     */
    private static function basisFields(bool $withSale): array
    {
        $options = CertificateBasis::options();

        if (! $withSale) {
            unset($options[CertificateBasis::PaidOffline->value]);
        }

        $paid = fn (Get $get): bool => $get('basis') === CertificateBasis::PaidOffline->value;

        $fields = [
            Select::make('basis')->label(__('certificates.fields.basis'))->options($options)->required()->live(),
            Textarea::make('reason')->label(__('certificates.fields.reason'))->helperText(__('certificates.fields.reason_hint'))->required()->maxLength(255)->rows(2),
        ];

        if ($withSale) {
            $fields[] = TextInput::make('sale_amount')->label(__('certificates.fields.sale_amount'))->helperText(__('certificates.fields.sale_warning'))
                ->regex('/^\d+([.,]\d{1,2})?$/')->required()->visible($paid);
            $fields[] = TextInput::make('sale_document')->label(__('certificates.fields.sale_document'))->maxLength(100)->required()->visible($paid);
        }

        return $fields;
    }

    private static function customerSelect(): Select
    {
        return Select::make('customer_id')
            ->label(__('certificates.fields.customer'))
            ->helperText(__('certificates.fields.customer_hint'))
            ->visible(fn (): bool => self::mayPickCustomer())
            ->searchable()
            ->getSearchResultsUsing(fn (string $search): array => self::mayPickCustomer()
                ? Customer::query()->whereNull('anonymized_at')
                    ->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')->orWhere('phone', 'like', '%'.$search.'%'))
                    ->orderBy('id')->limit(20)->get(['id', 'name', 'email'])
                    ->mapWithKeys(fn (Customer $customer): array => [$customer->id => $customer->name.' ('.$customer->email.')'])->all()
                : [])
            ->getOptionLabelUsing(fn (mixed $value): ?string => self::mayPickCustomer()
                ? Customer::query()->whereKey((int) $value)->first(['id', 'name', 'email'])?->name
                : null);
    }

    private static function mayPickCustomer(): bool
    {
        return self::allows('customers.view');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function expiry(array $data): ?CarbonImmutable
    {
        return match ($data['expiry_mode'] ?? null) {
            'days' => CarbonImmutable::now()->addDays(max(1, (int) ($data['days'] ?? 1))),
            'date' => CarbonImmutable::parse((string) $data['date']),
            default => null,
        };
    }

    private static function kopecks(mixed $rubles): int
    {
        try {
            return Money::fromRubles(is_scalar($rubles) ? (string) $rubles : null);
        } catch (InvalidArgumentException) {
            return 0;
        }
    }

    private static function allows(string $permission): bool
    {
        return app(PermissionService::class)->allowsCurrent($permission);
    }

    private static function user(): User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : throw new AuthorizationException;
    }

    /**
     * Runs a service call and turns a refusal into a notification.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T|null
     */
    private static function attempt(Closure $call): mixed
    {
        try {
            return $call();
        } catch (CertificateException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return null;
        }
    }

    private static function done(mixed $result): void
    {
        if ($result instanceof GiftCertificate) {
            Notification::make()->success()->title(__('certificates.notifications.saved'))->send();
        }
    }
}
