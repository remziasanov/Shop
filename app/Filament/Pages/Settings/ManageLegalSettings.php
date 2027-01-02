<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\CookieBannerMode;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Support\FeatureStatus;
use App\Models\Page;
use App\Services\Consent\CookieSettings;
use App\Services\Consent\CookieSettingsWriter;
use App\Services\Consent\CookieStatus;
use App\Settings\LegalSettings;
use BackedEnum;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

class ManageLegalSettings extends SettingsPage
{
    use AdminOnlySettingsPage;

    protected static string $settings = LegalSettings::class;

    private ?string $previousSignature = null;

    protected static string $translationKey = 'legal';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?int $navigationSort = 70;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Textarea::make('seller_details')
                ->label(__('shop.settings.legal.fields.seller_details'))
                ->rows(4)
                ->maxLength(2000)
                ->columnSpanFull(),
            Select::make('privacy_page_id')
                ->label(__('shop.settings.legal.fields.privacy_page_id'))
                ->helperText(__('shop.settings.legal.hints.privacy_page_id'))
                ->options(fn (): array => Page::query()->orderBy('title')->pluck('title', 'id')->all())
                ->searchable()
                ->native(false),
            Select::make('consent_page_id')
                ->label(__('shop.settings.legal.fields.consent_page_id'))
                ->helperText(__('shop.settings.legal.hints.consent_page_id'))
                ->options(fn (): array => Page::query()->orderBy('title')->pluck('title', 'id')->all())
                ->searchable()
                ->native(false),
            Textarea::make('consent_text')
                ->label(__('shop.settings.legal.fields.consent_text'))
                ->helperText(__('shop.settings.legal.hints.check_with_lawyer'))
                ->required()
                ->rows(2)
                ->maxLength(1000)
                ->columnSpanFull(),
            $this->cookieSection(),
            // CX-10, CX-11: the seller's bank requisites turn the PDF «Бланк заказа» into «Счёт на оплату».
            Section::make(__('shop.settings.legal.sections.bank'))
                ->description(__('shop.settings.legal.hints.bank'))
                ->schema([
                    TextInput::make('bank_name')
                        ->label(__('shop.settings.legal.fields.bank_name'))
                        ->maxLength(255),
                    TextInput::make('bik')
                        ->label(__('shop.settings.legal.fields.bik'))
                        ->regex('/^\d{9}$/')
                        ->validationMessages(['regex' => __('shop.settings.legal.hints.digits', ['count' => 9])])
                        ->inputMode('numeric'),
                    TextInput::make('account')
                        ->label(__('shop.settings.legal.fields.account'))
                        ->regex('/^\d{20}$/')
                        ->validationMessages(['regex' => __('shop.settings.legal.hints.digits', ['count' => 20])])
                        ->inputMode('numeric'),
                    TextInput::make('corr_account')
                        ->label(__('shop.settings.legal.fields.corr_account'))
                        ->regex('/^\d{20}$/')
                        ->validationMessages(['regex' => __('shop.settings.legal.hints.digits', ['count' => 20])])
                        ->inputMode('numeric'),
                    TextInput::make('vat_note')
                        ->label(__('shop.settings.legal.fields.vat_note'))
                        ->helperText(__('shop.settings.legal.hints.vat_note'))
                        ->maxLength(255),
                    FileUpload::make('signature_image')
                        ->label(__('shop.settings.legal.fields.signature_image'))
                        ->helperText(__('shop.settings.legal.hints.signature_image'))
                        ->disk('local')
                        ->directory('legal')
                        ->visibility('private')
                        ->acceptedFileTypes(['image/png', 'image/jpeg'])
                        ->maxSize(1024),
                    Textarea::make('invoice_footer')
                        ->label(__('shop.settings.legal.fields.invoice_footer'))
                        ->helperText(__('shop.settings.legal.hints.invoice_footer'))
                        ->rows(3)
                        ->maxLength(1000)
                        ->columnSpanFull(),
                ])->columns(2),
        ]);
    }

    /**
     * CK-16: the «Cookie» block: state and warnings above the mode, the texts and the journal. The values are checked
     * again by {@see CookieSettingsWriter}.
     */
    private function cookieSection(): Section
    {
        $choice = fn (Get $get): bool => self::modeValue($get('cookie_mode')) === CookieBannerMode::Choice->value;

        return Section::make(__('cookies.admin.section'))
            ->schema([
                Text::make(fn (): string => app(CookieStatus::class)->summary())->columnSpanFull(),
                Text::make(fn (): string => implode(' ', app(CookieStatus::class)->warnings()))
                    ->color('warning')
                    ->visible(fn (): bool => app(CookieStatus::class)->warnings() !== [])
                    ->columnSpanFull(),
                FeatureStatus::make(['cookie_banner', 'cookie_journal']),
                Toggle::make('cookie_banner_enabled')
                    ->label(__('shop.settings.legal.fields.cookie_banner_enabled'))
                    ->helperText(__('shop.settings.legal.hints.cookie_banner_enabled'))
                    ->columnSpanFull(),
                Select::make('cookie_mode')
                    ->label(__('cookies.admin.mode'))
                    ->helperText(__('cookies.hints.cookie_mode'))
                    ->options(array_combine(array_column(CookieBannerMode::cases(), 'value'), array_map(fn (CookieBannerMode $mode): string => $mode->label(), CookieBannerMode::cases())))
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live()
                    ->columnSpanFull(),
                Textarea::make('cookie_banner_text')
                    ->label(__('shop.settings.legal.fields.cookie_banner_text'))
                    ->required()
                    ->rows(2)
                    ->maxLength(1000)
                    ->columnSpanFull(),
                Textarea::make('cookie_choice_text')->label(__('cookies.admin.choice_text'))->required()->rows(2)->maxLength(1000)->visible($choice)->columnSpanFull(),
                Textarea::make('cookie_necessary_text')->label(__('cookies.admin.necessary_text'))->required()->rows(2)->maxLength(1000)->visible($choice)->columnSpanFull(),
                Textarea::make('cookie_analytics_text')->label(__('cookies.admin.analytics_text'))->required()->rows(2)->maxLength(1000)->visible($choice)->columnSpanFull(),
                Textarea::make('cookie_marketing_text')->label(__('cookies.admin.marketing_text'))->required()->rows(2)->maxLength(1000)->visible($choice)->columnSpanFull(),
                TextInput::make('cookie_choice_days')->label(__('cookies.admin.choice_days'))->integer()
                    ->minValue(CookieSettings::CHOICE_DAYS_MIN)->maxValue(CookieSettings::CHOICE_DAYS_MAX)->required()->visible($choice),
                TagsInput::make('cookie_cleanup_names')
                    ->label(__('cookies.admin.cleanup_names'))
                    ->helperText(__('cookies.hints.cookie_cleanup_names'))
                    ->nestedRecursiveRules(['regex:'.CookieSettings::CLEANUP_NAME_PATTERN])
                    ->rules(['max:'.CookieSettings::CLEANUP_NAMES_MAX])
                    ->visible($choice)
                    ->columnSpanFull(),
                Toggle::make('cookie_journal_enabled')->label(__('cookies.admin.journal'))->helperText(__('cookies.hints.cookie_journal_enabled'))->visible($choice)->live(),
                TextInput::make('cookie_journal_days')->label(__('cookies.admin.journal_days'))->integer()
                    ->minValue(CookieSettings::JOURNAL_DAYS_MIN)->maxValue(CookieSettings::JOURNAL_DAYS_MAX)->required()->visible($choice),
                Text::make(fn (): HtmlString => new HtmlString('<a class="fi-link underline" target="_blank" rel="noopener" href="'.e(route('admin.cookie-banner.preview')).'">'.e(__('cookies.admin.preview')).'</a>'))
                    ->columnSpanFull(),
            ])
            ->columns(2)
            ->columnSpanFull();
    }

    private static function modeValue(mixed $mode): string
    {
        return $mode instanceof CookieBannerMode ? $mode->value : (string) $mode;
    }

    /** @var array<string, mixed> */
    private array $previousCookieValues = [];

    protected function beforeSave(): void
    {
        $this->previousCookieValues = app(CookieSettingsWriter::class)->snapshot();
        $previous = app(LegalSettings::class)->signature_image;
        $this->previousSignature = filled($previous) ? $previous : null;
    }

    /**
     * A replaced or cleared signature image leaves the private disk.
     */
    protected function afterSave(): void
    {
        app(CookieSettingsWriter::class)->audit($this->previousCookieValues);

        $current = app(static::getSettings())->signature_image;

        if ($this->previousSignature !== null
            && $this->previousSignature !== $current
            && str_starts_with($this->previousSignature, 'legal/')
            && ! str_contains($this->previousSignature, '..')) {
            Storage::disk('local')->delete($this->previousSignature);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['seller_details'] = filled($data['seller_details'] ?? null) ? $data['seller_details'] : null;

        foreach (['privacy_page_id', 'consent_page_id'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? (int) $data[$field] : null;
        }

        foreach (['bank_name', 'bik', 'account', 'corr_account', 'vat_note', 'signature_image'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? trim((string) $data[$field]) : null;
        }

        $data['invoice_footer'] = (string) ($data['invoice_footer'] ?? '');

        return app(CookieSettingsWriter::class)->prepare($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['cookie_mode'] = self::modeValue($data['cookie_mode'] ?? CookieBannerMode::Simple);

        return $data;
    }
}
