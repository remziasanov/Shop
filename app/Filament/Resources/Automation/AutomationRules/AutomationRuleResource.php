<?php

declare(strict_types=1);

namespace App\Filament\Resources\Automation\AutomationRules;

use App\Enums\AutomationAction;
use App\Enums\AutomationTrigger;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TagKind;
use App\Filament\Resources\Automation\AutomationRules\Pages\CreateAutomationRule;
use App\Filament\Resources\Automation\AutomationRules\Pages\EditAutomationRule;
use App\Filament\Resources\Automation\AutomationRules\Pages\ListAutomationRules;
use App\Filament\Support\EmptyState;
use App\Models\AutomationRule;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Automation\AutomationFeatures;
use App\Services\Automation\AutomationRules;
use App\Services\Automation\RuleConditions;
use App\Services\Automation\RuleRunner;
use App\Services\Catalog\CategoryTree;
use App\Services\Tags\TagFeatures;
use App\Services\Tags\Tags;
use App\Services\Users\PermissionService;
use App\Settings\SalesSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * «Интеграции → Правила» (AR-03, AR-07): «когда случилось А — сделай Б» out of fixed lists. Every change goes through
 * {@see AutomationRules}; the section appears once rules were switched on (AR-01).
 */
class AutomationRuleResource extends Resource
{
    protected static ?string $model = AutomationRule::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'automation-rules';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static ?int $navigationSort = 40;

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        $permissions = app(PermissionService::class);

        return app(AutomationFeatures::class)->seen()
            && ($permissions->allowsCurrent('automation_rules.view') || $permissions->allowsCurrent('automation_rules.manage'));
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('integrations.navigation.group');
    }

    public static function getNavigationBadge(): ?string
    {
        return app(AutomationFeatures::class)->enabled() ? null : __('automation.rules.off_badge');
    }

    public static function getNavigationLabel(): string
    {
        return __('automation.rules.title');
    }

    public static function getModelLabel(): string
    {
        return __('automation.rules.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('automation.rules.title');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('automation.rules.name'))->required()->maxLength(255),
            Select::make('trigger')
                ->label(__('automation.rules.trigger'))
                ->options(fn (?AutomationRule $record): array => self::triggerOptions($record))->helperText(__('automation.hints.trigger'))
                ->live()
                ->required(),
            Text::make(__('automation.rules.duplicate_notice'))
                ->color('warning')
                ->visible(fn (Get $get): bool => app(AutomationRules::class)->duplicatesShopNotice(self::trigger($get('trigger')), $get('conditions.stage'))),
            Section::make(__('automation.rules.conditions'))
                ->description(__('automation.rules.conditions_hint'))
                ->visible(fn (Get $get): bool => self::trigger($get('trigger')) !== null)
                ->columns(['default' => 1, 'md' => 2])
                ->schema(self::conditionFields()),
            Repeater::make('actions')
                ->label(__('automation.rules.actions_section'))
                ->schema(self::actionFields())
                ->minItems(1)
                ->maxItems(AutomationRules::MAX_ACTIONS)
                ->defaultItems(1)
                ->reorderable()
                ->addActionLabel(__('automation.rules.add_action'))
                ->required(),
            Toggle::make('is_active')->label(__('automation.rules.is_active'))->helperText(__('automation.hints.is_active'))->default(false),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'automation_rules', [CreateAction::make()])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('createdBy'))
            ->defaultSort('position')
            ->columns([
                TextColumn::make('name')
                    ->label(__('automation.rules.name'))
                    ->searchable()
                    ->description(fn (AutomationRule $record): ?string => app(AutomationRules::class)->authorLacksRights($record) ? __('automation.rules.no_rights') : null),
                TextColumn::make('trigger')->label(__('automation.rules.trigger'))->formatStateUsing(fn (AutomationTrigger $state): string => __('automation.triggers.'.$state->value)),
                TextColumn::make('state')
                    ->label(__('automation.rules.state'))
                    ->badge()
                    ->state(fn (AutomationRule $record): string => self::stateLabel($record))
                    ->color(fn (AutomationRule $record): string => $record->disabled_reason !== null ? 'danger' : (! $record->is_active ? 'gray' : ($record->paused_until?->gt(now()) ? 'warning' : 'success'))),
                TextColumn::make('warnings')
                    ->label(__('automation.rules.warnings'))
                    ->state(fn (AutomationRule $record): string => implode(', ', app(AutomationRules::class)->warnings($record)))
                    ->color('warning')
                    ->placeholder('—')
                    ->wrap(),
                TextColumn::make('fired_count')->label(__('automation.rules.fired')),
                TextColumn::make('last_fired_at')->label(__('automation.rules.last_fired'))->dateTime()->placeholder(__('automation.rules.never')),
            ])
            ->recordActions([
                self::toggleAction(),
                self::checkAction(),
                EditAction::make(),
            ]);
    }

    public static function toggleAction(): Action
    {
        return Action::make('toggle')
            ->label(fn (AutomationRule $record): string => __($record->is_active ? 'automation.rules.deactivate' : 'automation.rules.activate'))
            ->icon(fn (AutomationRule $record): Heroicon => $record->is_active ? Heroicon::OutlinedPause : Heroicon::OutlinedPlay)
            ->authorize(fn (AutomationRule $record): bool => Gate::allows('update', $record))
            ->action(function (AutomationRule $record): void {
                self::guarded(fn () => app(AutomationRules::class)->setActive(self::actor(), $record, ! $record->is_active));
                $record->refresh();
            });
    }

    /** AR-07 «Проверить на заказе №»: shows what would happen and does nothing. */
    public static function checkAction(): Action
    {
        return Action::make('check')
            ->label(__('automation.rules.check'))
            ->icon(Heroicon::OutlinedMagnifyingGlass)
            ->color('gray')
            ->authorize(fn (AutomationRule $record): bool => Gate::allows('view', $record))
            ->visible(fn (AutomationRule $record): bool => in_array($record->trigger, [AutomationTrigger::OrderCreated, AutomationTrigger::OrderStatusChanged, AutomationTrigger::OrderTotalReached], true)
                && app(PermissionService::class)->allowsCurrent('orders.view'))
            ->schema([TextInput::make('number')->label(__('automation.rules.check_number'))->helperText(__('automation.hints.number'))->required()->maxLength(32)])
            ->action(function (AutomationRule $record, array $data): void {
                $order = Order::query()->where('number', trim((string) $data['number']))->first();

                if ($order === null) {
                    Notification::make()->danger()->title(__('automation.rules.check_not_found'))->send();

                    return;
                }

                $result = app(RuleRunner::class)->preview($record, $order);
                $title = $result['matched']
                    ? __('automation.rules.check_matched', ['actions' => implode('; ', $result['actions'])])
                    : __('automation.rules.check_failed', ['conditions' => implode(', ', array_map(self::conditionLabel(...), $result['failed']))]);

                Notification::make()->{$result['matched'] ? 'success' : 'warning'}()->title($title)->persistent()->send();
            });
    }

    public static function conditionLabel(string $key): string
    {
        return trans()->has('automation.fields.'.$key) ? __('automation.fields.'.$key) : __('automation.reasons.'.$key);
    }

    public static function stateLabel(AutomationRule $record): string
    {
        return match (true) {
            $record->disabled_reason !== null => __('automation.rules.states.disabled', ['reason' => __('automation.rules.disable_reasons.'.$record->disabled_reason->value)]),
            ! $record->is_active => __('automation.rules.states.off'),
            $record->paused_until !== null && $record->paused_until->gt(now()) => __('automation.rules.states.paused', ['time' => $record->paused_until->format('H:i')]),
            default => __('automation.rules.states.on'),
        };
    }

    /**
     * A refusal of the service becomes a notification.
     */
    public static function guarded(callable $work): void
    {
        try {
            $work();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
        }
    }

    public static function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAutomationRules::route('/'),
            'create' => CreateAutomationRule::route('/create'),
            'edit' => EditAutomationRule::route('/{record}/edit'),
        ];
    }

    private static function trigger(mixed $value): ?AutomationTrigger
    {
        return $value instanceof AutomationTrigger ? $value : AutomationTrigger::tryFrom((string) $value);
    }

    /**
     * @return array<string, string>
     */
    private static function triggerOptions(?AutomationRule $record): array
    {
        $options = [];

        foreach (AutomationTrigger::cases() as $trigger) {
            if ($trigger !== AutomationTrigger::LowStock || $record?->trigger === $trigger || app(AutomationRules::class)->lowStockAvailable()) {
                $options[$trigger->value] = __('automation.triggers.'.$trigger->value);
            }
        }

        return $options;
    }

    private static function when(string $key): \Closure
    {
        return fn (Get $get): bool => ($trigger = self::trigger($get('trigger'))) !== null && in_array($key, RuleConditions::keys($trigger), true);
    }

    /**
     * @return array<int, Field>
     */
    private static function conditionFields(): array
    {
        $multi = fn (string $key, \Closure $options): Select => Select::make('conditions.'.$key)
            ->label(__('automation.fields.'.$key))
            ->multiple()
            ->options($options)
            ->helperText(match ($key) {
                'statuses' => __('automation.hints.statuses'),
                'types' => __('automation.hints.types'),
                'channels' => __('automation.hints.channels'),
                'group_ids' => __('automation.hints.group_ids'),
                'delivery_methods' => __('automation.hints.delivery_methods'),
                'payment_methods' => __('automation.hints.payment_methods'),
                'category_ids' => __('automation.hints.category_ids'),
                default => null,
            })
            ->visible(self::when($key));

        return [
            $multi('statuses', fn (): array => OrderStatus::options())->required(),
            $multi('types', fn (): array => OrderType::options()),
            $multi('channels', fn (): array => OrderChannel::options(true)),
            $multi('group_ids', fn (): array => CustomerGroup::query()->ordered()->pluck('name', 'id')->all()),
            TextInput::make('conditions.total_from')->label(__('automation.fields.total_from'))->helperText(__('automation.hints.total_from'))->maxLength(12)->visible(self::when('total_from'))
                ->required(fn (Get $get): bool => self::trigger($get('trigger')) === AutomationTrigger::OrderTotalReached),
            TextInput::make('conditions.total_to')->label(__('automation.fields.total_to'))->helperText(__('automation.hints.total_to'))->maxLength(12)->visible(self::when('total_to')),
            $multi('delivery_methods', fn (): array => self::methodNames(app(SalesSettings::class)->delivery_methods)),
            $multi('payment_methods', fn (): array => self::methodNames(app(SalesSettings::class)->payment_methods)),
            Select::make('conditions.has_company')
                ->label(__('automation.fields.has_company'))->helperText(__('automation.hints.has_company'))
                ->options(['yes' => __('automation.fields.has_company_yes'), 'no' => __('automation.fields.has_company_no')])
                ->dehydrateStateUsing(fn (mixed $state): ?bool => blank($state) ? null : $state === 'yes')
                ->visible(self::when('has_company')),
            $multi('category_ids', fn (): array => app(CategoryTree::class)->indentedOptions()),
            Toggle::make('conditions.only_zero')->label(__('automation.fields.only_zero'))->helperText(__('automation.hints.only_zero'))->visible(self::when('only_zero')),
            Select::make('conditions.stage')
                ->label(__('automation.fields.stage'))->helperText(__('automation.hints.stage'))
                ->options(['approved' => __('automation.fields.stages.approved'), 'submitted' => __('automation.fields.stages.submitted')])
                ->default(RuleConditions::STAGE_APPROVED)
                ->live()
                ->visible(self::when('stage')),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $methods
     * @return array<string, string>
     */
    private static function methodNames(array $methods): array
    {
        $names = [];

        foreach ($methods as $method) {
            if (is_array($method) && filled($method['name'] ?? null)) {
                $names[(string) $method['name']] = (string) $method['name'];
            }
        }

        return $names;
    }

    /**
     * @return array<int, Field>
     */
    private static function actionFields(): array
    {
        $is = fn (AutomationAction ...$types): \Closure => fn (Get $get): bool => in_array((string) $get('type'), array_map(fn (AutomationAction $type): string => $type->value, $types), true);
        $staff = fn (): array => User::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
        $notify = [AutomationAction::NotifyTelegram, AutomationAction::NotifyEmail];

        return [
            Select::make('type')
                ->label(__('automation.fields.type'))->helperText(__('automation.hints.type'))
                ->options(fn (Get $get, ?AutomationRule $record): array => self::actionOptions(self::trigger($get('../../trigger')), $record))
                ->live()
                ->required(),
            Select::make('to')
                ->label(__('automation.fields.to'))->helperText(__('automation.hints.to'))
                ->options(fn (Get $get): array => (string) $get('type') === AutomationAction::NotifyTelegram->value
                    ? ['chat' => __('automation.fields.to_chat'), 'staff' => __('automation.fields.to_staff')]
                    : ['shop' => __('automation.fields.to_shop'), 'staff' => __('automation.fields.to_staff')])
                ->live()
                ->required()
                ->visible($is(...$notify)),
            Select::make('user_id')
                ->label(__('automation.fields.staff'))
                ->helperText(fn (Get $get): string => (string) $get('type') === AutomationAction::AssignManager->value ? __('automation.hints.user_id_assign') : __('automation.hints.user_id'))
                ->options($staff)
                ->required()
                ->visible(fn (Get $get): bool => ((string) $get('type') === AutomationAction::NotifyTelegram->value && $get('to') === 'staff')
                    || ((string) $get('type') === AutomationAction::AssignManager->value && $get('mode') === 'user')),
            Select::make('mode')
                ->label(__('automation.fields.mode'))->helperText(__('automation.hints.mode'))
                ->options(['user' => __('automation.fields.mode_user'), 'round_robin' => __('automation.fields.mode_round_robin')])
                ->default('user')
                ->selectablePlaceholder(false)
                ->live()
                ->visible($is(AutomationAction::AssignManager)),
            Select::make('user_ids')
                ->label(__('automation.fields.staff_list'))->helperText(__('automation.hints.user_ids'))
                ->multiple()
                ->options($staff)
                ->required()
                ->visible(fn (Get $get): bool => ((string) $get('type') === AutomationAction::NotifyEmail->value && $get('to') === 'staff')
                    || ((string) $get('type') === AutomationAction::AssignManager->value && $get('mode') === 'round_robin')),
            Toggle::make('replace')->label(__('automation.fields.replace'))->helperText(__('automation.hints.replace'))->default(false)->visible($is(AutomationAction::AssignManager)),
            Select::make('tag_id')
                ->label(__('automation.fields.tag'))->helperText(__('automation.hints.tag_id'))
                ->options(fn (Get $get): array => self::tagOptions(self::trigger($get('../../trigger'))))
                ->required()
                ->visible($is(AutomationAction::AddTag)),
            Select::make('endpoint_id')
                ->label(__('automation.fields.endpoint'))->helperText(__('automation.hints.endpoint_id'))
                ->options(fn (): array => WebhookEndpoint::query()->orderBy('id')->pluck('name', 'id')->all())
                ->required()
                ->visible($is(AutomationAction::SendWebhook)),
            Textarea::make('text')
                ->label(__('automation.fields.text'))
                ->helperText(__('automation.hints.text'))
                ->maxLength(AutomationRules::MAX_TEXT)
                ->rows(2)
                ->visible($is(...$notify)),
        ];
    }

    /**
     * A rule that already tags keeps the action while tags are off, so that it can still be edited (AR-04).
     *
     * @return array<string, string>
     */
    private static function actionOptions(?AutomationTrigger $trigger, ?AutomationRule $record): array
    {
        $options = [];
        $tagging = app(TagFeatures::class)->enabled()
            || in_array(AutomationAction::AddTag->value, array_column($record->actions ?? [], 'type'), true);

        foreach (AutomationAction::cases() as $action) {
            $available = match ($action) {
                AutomationAction::AddTag => $trigger !== AutomationTrigger::LowStock && $tagging,
                AutomationAction::AssignManager => ! in_array($trigger, [AutomationTrigger::LowStock, AutomationTrigger::WholesaleCustomer], true),
                AutomationAction::SendWebhook => $trigger !== AutomationTrigger::WholesaleCustomer,
                default => true,
            };

            if ($available) {
                $options[$action->value] = __('automation.actions.'.$action->value);
            }
        }

        return $options;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function tagOptions(?AutomationTrigger $trigger): array
    {
        $options = [];
        $kinds = match ($trigger) {
            AutomationTrigger::WholesaleCustomer => [TagKind::Customer],
            AutomationTrigger::LowStock, null => [],
            default => [TagKind::Order, TagKind::Customer],
        };

        foreach ($kinds as $kind) {
            $options[__('automation.tags.kinds.'.$kind->value)] = app(Tags::class)->options($kind);
        }

        return $options;
    }

    /**
     * The stored rule as the form shows it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function toForm(array $data): array
    {
        $company = $data['conditions']['has_company'] ?? null;

        if ($company !== null) {
            $data['conditions']['has_company'] = $company ? 'yes' : 'no';
        }

        return $data;
    }
}
