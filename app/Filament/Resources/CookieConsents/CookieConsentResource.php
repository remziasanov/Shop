<?php

declare(strict_types=1);

namespace App\Filament\Resources\CookieConsents;

use App\Enums\CookieConsentAction;
use App\Filament\Resources\CookieConsents\Pages\ListCookieConsents;
use App\Filament\Support\EmptyState;
use App\Models\CookieConsent;
use App\Models\CookieConsentText;
use App\Services\Users\PermissionService;
use App\Settings\LegalSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * «Система → Согласия на cookie» (CK-15, `cookie_consents.view`). Read only; in the menu once the journal was ever on.
 */
class CookieConsentResource extends Resource
{
    protected static ?string $model = CookieConsent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $slug = 'cookie-consents';

    protected static ?int $navigationSort = 112;

    public static function canViewAny(): bool
    {
        return app(LegalSettings::class)->cookie_journal_seen
            && app(PermissionService::class)->allowsCurrent('cookie_consents.view');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.system');
    }

    public static function getNavigationLabel(): string
    {
        return __('cookies.journal.title');
    }

    public static function getModelLabel(): string
    {
        return __('cookies.journal.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cookies.journal.title');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'cookie_consents')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('customer:id,name,email'))
            ->columns([
                TextColumn::make('created_at')->label(__('cookies.journal.time'))->dateTime()->sortable(),
                TextColumn::make('customer.name')->label(__('cookies.journal.customer'))->placeholder(__('cookies.journal.guest')),
                TextColumn::make('action')->label(__('cookies.journal.action'))->formatStateUsing(fn (CookieConsent $record): string => $record->action->label())->badge(),
                IconColumn::make('analytics')->label(__('cookies.journal.analytics'))->boolean(),
                IconColumn::make('marketing')->label(__('cookies.journal.marketing'))->boolean(),
                TextColumn::make('source')->label(__('cookies.journal.source'))->formatStateUsing(fn (CookieConsent $record): string => $record->source->label()),
                TextColumn::make('channel')->label(__('cookies.journal.channel'))->formatStateUsing(fn (CookieConsent $record): string => $record->channel->label()),
                TextColumn::make('ip')->label(__('cookies.journal.ip'))->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('action')->label(__('cookies.journal.action'))
                    ->options(array_combine(array_column(CookieConsentAction::cases(), 'value'), array_map(fn (CookieConsentAction $a): string => $a->label(), CookieConsentAction::cases()))),
                SelectFilter::make('customer_id')->label(__('cookies.journal.customer'))->relationship('customer', 'name')->searchable(),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('cookies.journal.period_from')),
                        DatePicker::make('until')->label(__('cookies.journal.period_to')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '>=', $date.' 00:00:00'))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '<=', $date.' 23:59:59'))),
            ])
            ->recordActions([
                Action::make('text')
                    ->label(__('cookies.journal.show_text'))
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->modalHeading(__('cookies.journal.text_heading'))
                    ->modalContent(fn (CookieConsent $record): HtmlString => self::textOf($record))
                    ->modalSubmitAction(false),
            ])
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(50);
    }

    private static function textOf(CookieConsent $record): HtmlString
    {
        $body = json_decode((string) CookieConsentText::query()->where('hash', $record->text_hash)->value('body'), true);

        if (! is_array($body)) {
            return new HtmlString(e(__('cookies.journal.text_missing')));
        }

        $html = '';

        foreach (['banner', 'necessary', 'analytics', 'marketing'] as $key) {
            $html .= '<p><strong>'.e(__('cookies.journal.texts.'.$key)).'.</strong> '.e((string) ($body[$key] ?? '')).'</p>';
        }

        return new HtmlString('<div class="space-y-2">'.$html.'</div>');
    }

    public static function getPages(): array
    {
        return ['index' => ListCookieConsents::route('/')];
    }
}
