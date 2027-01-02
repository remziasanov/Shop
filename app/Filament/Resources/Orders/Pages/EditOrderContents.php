<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\DeliveryKind;
use App\Enums\OrderType;
use App\Enums\QuoteMode;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\SalesException;
use App\Filament\Resources\Orders\Concerns\ChoosesBundleVariants;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Support\DestinationFields;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\B2b\Credit\CreditService;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleChoice;
use App\Services\Certificates\CertificatePayments;
use App\Services\Delivery\CheckoutQuotes;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\DeliveryPricing;
use App\Services\Delivery\ParcelEstimator;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\Orders\EditData;
use App\Services\Orders\EditItem;
use App\Services\Orders\EditorBundles;
use App\Services\Orders\EditPlan;
use App\Services\Orders\EditPreviewPresenter;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderItemSearch;
use App\Services\Orders\OrderService;
use App\Services\Sales\CheckoutMethods;
use App\Services\Sales\DeliveryOption;
use App\Services\Sales\PaymentOption;
use App\Services\Users\PermissionService;
use App\Settings\NotificationSettings;
use App\Settings\SalesSettings;
use App\Support\Money;
use App\Support\QtyLimit;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

/**
 * The order contents editor (OE-02, 24.3) and, for an inquiry, «Создать заказ из заявки» (OE-12): one form with the
 * positions, the delivery and the discount, the contacts and the «Уведомить покупателя» checkbox. «Предпросмотр и
 * сохранить» opens the was/will table; the confirmation saves through {@see OrderEditor} (the server re-checks the
 * version, the status, the permissions and the stock). The version the form was opened with is kept in a locked
 * property (OE-08).
 *
 * @property-read Schema $form
 */
class EditOrderContents extends Page
{
    use ChoosesBundleVariants;
    use InteractsWithRecord;

    protected static string $resource = OrderResource::class;

    protected string $view = 'filament.orders.edit-contents';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The version of the order when the form was opened (hidden state of OE-08). */
    #[Locked]
    public int $version = 1;

    /**
     * The formatted preview shown in the confirmation modal.
     *
     * @var array<string, mixed>
     */
    public array $preview = [];

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $user = $this->actor();
        abort_unless($user !== null, 403);

        if ($this->isInquiry()) {
            abort_unless(Gate::allows('createFromInquiry', $this->order()), 403);
        } else {
            abort_unless(Gate::allows('editItems', $this->order()), 403);
        }

        if (! $this->isInquiry() && ! OrderEditor::isEditable($this->order())) {
            Notification::make()->warning()->title((string) OrderEditor::blockReason($this->order()))->send();
            $this->redirect(OrderResource::getUrl('view', ['record' => $this->order()]));

            return;
        }

        $this->version = (int) $this->order()->version;
        $this->form->fill($this->initialState());
    }

    public function getTitle(): string
    {
        return $this->isInquiry()
            ? __('order_edit.page.inquiry_title', ['number' => $this->order()->number])
            : __('order_edit.page.title', ['number' => $this->order()->number]);
    }

    public function getBreadcrumb(): string
    {
        return $this->isInquiry() ? __('order_edit.page.inquiry_breadcrumb') : __('order_edit.page.breadcrumb');
    }

    public function order(): Order
    {
        /** @var Order $order */
        $order = $this->record;

        return $order;
    }

    public function isInquiry(): bool
    {
        return $this->order()->type === OrderType::Inquiry;
    }

    public function canEditPrices(): bool
    {
        $user = $this->actor();

        return $user !== null && app(OrderEditor::class)->mayEditPrices($user);
    }

    /**
     * @return array<string, mixed>
     */
    private function initialState(): array
    {
        $order = $this->order();
        $editor = app(OrderEditor::class);
        $rows = [];
        $items = $order->items()->get();
        $bundles = $items->filter(fn (OrderItem $item): bool => $item->is_bundle);

        if ($bundles->isNotEmpty()) {
            EloquentCollection::make($bundles->values()->all())->load('components');
        }

        foreach ($items as $item) {
            $price = $item->price;

            if ($this->isInquiry() && $item->product_id !== null) {
                // OE-12: the prices of a new order come from the price list for the group of the inquiry.
                $listed = $editor->listPrice($order, $item->product_id, $item->variant_id, $item->qty);
                $price = $listed === null ? null : Money::toRubles($listed);
            }

            $rows[(string) Str::uuid()] = [
                'item_id' => $this->isInquiry() ? null : $item->id,
                'product_id' => $item->product_id,
                'variant_id' => $item->variant_id,
                'name' => $item->displayName(),
                'sku' => $item->sku,
                'unit' => $item->unit,
                // BN-37: the composition of a bundle line from its snapshot; an inquiry takes the current one.
                'parts' => match (true) {
                    $item->is_bundle => implode(', ', $order->partLines($item)),
                    $this->isInquiry() && $item->product_id !== null => $editor->describeUnit($item->product_id, $item->variant_id, BundleChoice::parse($item->bundle_choice))['parts'] ?? null,
                    default => null,
                },
                'qty' => $item->qty,
                'price' => $price ?? '0.00',
                'stored_price' => $this->isInquiry() ? null : $price,
                'list_price' => $this->isInquiry() && $price !== null ? Money::toRubles(Money::fromRubles((string) $price)) : null,
                'price_touched' => false,
                'recalc' => false,
                'recalc_price' => null,
                ...($item->bundle_choice === null ? [] : ['choice' => $item->bundle_choice]),
            ];
        }

        $notifications = app(NotificationSettings::class);
        $delivery = app(DeliveryFeatures::class)->addressPriced() ? $order->delivery : null;

        return [
            'delivery_region' => $delivery?->region_code,
            'delivery_city' => $delivery?->city,
            'delivery_postal' => $delivery?->postal_code,
            'delivery_pickup' => $delivery?->pickup_point_id,
            'add_product' => null,
            'items' => $rows,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'customer_email' => $order->customer_email,
            'delivery_method' => $order->delivery_method,
            'delivery_address' => $order->delivery_address,
            'delivery_price' => Money::toRubles(Money::fromRubles($order->delivery_price)),
            'manual_discount' => Money::toRubles(Money::fromRubles((string) $order->manual_discount)),
            'auto_discounts' => ! $order->auto_discount_disabled,
            // LP-17: left out of the state of an order that takes no points.
            ...($this->maySpendPoints() ? ['points' => LoyaltyPayments::points($order)] : []),
            'customer_comment' => $order->customer_comment,
            'manager_comment' => $order->manager_comment,
            'notify' => $this->isInquiry() ? $notifications->notify_customer_new : $notifications->notify_customer_order_changed,
        ];
    }

    public function form(Schema $schema): Schema
    {
        $canPrices = $this->canEditPrices();
        $showDelivery = $this->order()->type !== OrderType::Reservation;
        $hasRules = ! $this->isInquiry() && app(OrderEditor::class)->mayHaveDiscounts($this->order()) && $this->order()->discounts()->exists();

        return $schema
            ->statePath('data')
            ->components([
                Section::make(__('order_edit.page.items'))
                    ->schema([
                        Select::make('add_product')
                            ->label(__('order_edit.page.add_product'))->helperText(__('order_edit.hints.add_product'))
                            ->placeholder(__('order_edit.page.add_product_placeholder'))
                            ->searchable()
                            ->live()
                            ->dehydrated(false)
                            ->getSearchResultsUsing(fn (string $search): array => app(OrderItemSearch::class)->options($search))
                            ->getOptionLabelUsing(function (?string $value): ?string {
                                $parsed = OrderItemSearch::parse((string) $value);

                                return $parsed === null ? null : app(OrderEditor::class)->describeUnit($parsed[0], $parsed[1])['name'] ?? null;
                            })
                            ->afterStateUpdated(fn (?string $state) => $this->addProduct($state)),
                        Repeater::make('items')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make(__('order_edit.page.col_item')),
                                TableColumn::make(__('order_edit.page.col_qty'))->width('8rem'),
                                TableColumn::make(__('order_edit.page.col_price'))->width('11rem'),
                                TableColumn::make(__('order_edit.page.col_sum'))->width('9rem')->alignEnd(),
                            ])
                            ->addable(false)
                            ->reorderable(false)
                            ->minItems(1)
                            ->schema([
                                Hidden::make('item_id'),
                                Hidden::make('product_id'),
                                Hidden::make('variant_id'),
                                Hidden::make('name'),
                                Hidden::make('sku'),
                                Hidden::make('unit'),
                                Hidden::make('parts'),
                                // BN-67: only rows with a choice carry it.
                                Hidden::make('choice')->visible(fn (Get $get): bool => filled($get('choice'))),
                                Hidden::make('stored_price'),
                                Hidden::make('list_price'),
                                Hidden::make('price_touched'),
                                Hidden::make('recalc'),
                                Hidden::make('recalc_price'),
                                Text::make(fn (Get $get): string => trim((string) $get('name')).' · '.$get('sku')
                                    .(filled($get('parts')) ? ' — '.__('bundles.admin.composition', ['parts' => $get('parts')]) : '').(filled($get('choice')) ? ' · '.__('bundles.choice.admin.row_hint') : '')),
                                TextInput::make('qty')
                                    ->hiddenLabel()
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(QtyLimit::MAX)
                                    ->required()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Get $get, Set $set) => $this->repriceUntouchedRow($get, $set)),
                                TextInput::make('price')
                                    ->hiddenLabel()
                                    ->numeric()
                                    ->minValue(0)
                                    ->step('0.01')
                                    ->required()
                                    ->readOnly(! $canPrices)
                                    ->live(onBlur: true)
                                    // TD-21: a price typed in by the manager is never re-priced by tier afterwards, even when it equals the list price.
                                    ->afterStateUpdated(fn (Set $set) => $set('price_touched', true))
                                    ->hint(fn (Get $get): ?string => $get('recalc') && $get('stored_price') !== null
                                        ? __('order_edit.page.was_price', ['price' => Money::format(Money::fromRubles((string) $get('stored_price')))])
                                        : null)
                                    ->hintColor('warning'),
                                Text::make(fn (Get $get): string => Money::format($this->rowSum($get('qty'), $get('price'))))->weight('bold'),
                            ]),
                        Actions::make([
                            Action::make('recalculate')
                                ->label(__('order_edit.page.recalculate'))
                                ->icon(Heroicon::OutlinedArrowPath)
                                ->color('gray')
                                ->visible($canPrices && ! $this->isInquiry())
                                ->action(fn () => $this->recalculatePrices()),
                        ]),
                        Text::make(fn (Get $get): string => __('order_edit.page.items_total', ['sum' => Money::format($this->itemsSum($get('items')))]))->weight('bold'),
                    ]),

                Section::make(__('order_edit.page.delivery'))
                    ->visible($showDelivery)
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        Select::make('delivery_method')
                            ->label(__('admin_orders.view.delivery_method'))->helperText(__('order_edit.hints.delivery_method'))
                            ->options(fn (): array => $this->deliveryOptions())
                            ->native(false)
                            ->live()
                            ->placeholder('—'),
                        ...DestinationFields::make(fn (Get $get): bool => $this->destinationOption($get('delivery_method')) !== null),
                        DestinationFields::pickup(fn (mixed $name): ?DeliveryOption => $this->destinationOption($name)),
                        TextInput::make('delivery_price')
                            ->label(__('order_edit.fields.delivery_price'))->helperText(__('order_edit.hints.delivery_price'))
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->required()
                            ->suffix('₽')
                            ->hintAction($this->calculateDeliveryAction()),
                        Toggle::make('delivery_confirm')
                            ->label(__('delivery.editor.confirm'))
                            ->helperText(__('delivery.hints.delivery_confirm'))
                            ->visible(fn (): bool => $this->unconfirmedDelivery())
                            ->columnSpanFull(),
                        Textarea::make('delivery_address')
                            ->label(__('admin_orders.view.delivery_address'))->helperText(__('order_edit.hints.delivery_address'))
                            ->rows(2)
                            ->maxLength(2000)
                            ->columnSpanFull(),
                    ]),

                Section::make(__('order_edit.page.discount'))
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        TextInput::make('manual_discount')
                            ->label(__('order_edit.fields.manual_discount'))
                            ->helperText($canPrices ? __('order_edit.hints.manual_discount') : __('order_edit.hints.manual_discount_forbidden'))
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->required()
                            ->suffix('₽')
                            ->readOnly(! $canPrices),
                        // DS-19: only the rules that are already on the order.
                        Toggle::make('auto_discounts')
                            ->label(__('order_edit.page.auto_discounts'))
                            ->helperText(__('order_edit.hints.auto_discounts'))
                            ->visible($hasRules)
                            ->disabled(! $canPrices),
                        // GC-20: offered only for an order with a usable certificate and to who may debit it; off by default.
                        Toggle::make('redeem_certificate')
                            ->label(fn (): string => __('certificates.order.top_up', ['amount' => Money::format(Money::fromRubles($this->order()->giftCertificate->balance ?? '0'))]))->helperText(__('order_edit.hints.redeem_certificate'))
                            ->visible(fn (): bool => $this->mayTopUpCertificate()),
                        // CR-08: into or out of deferred payment, only while the function is on.
                        Select::make('payment_method')
                            ->label(__('admin_orders.view.payment_method'))->helperText(__('order_edit.hints.payment_method'))
                            ->placeholder(fn (): string => (string) ($this->order()->payment_method ?? '—'))
                            ->options(fn (): array => $this->creditMethodOptions())
                            ->native(false)
                            ->visible(fn (): bool => $this->creditMethodOptions() !== []),
                        TextInput::make('credit_reason')
                            ->label(__('b2b.credit.override_reason'))->helperText(__('admin_orders.hints.credit_reason'))
                            ->maxLength(500)
                            ->visible(fn (): bool => app(PermissionService::class)->allowsCurrent('credit.override') && $this->creditMethodOptions() !== []),
                        // LP-17: «Списать баллы покупателя»; a smaller number gives points back.
                        TextInput::make('points')
                            ->label(__('loyalty.order.staff_field'))
                            ->helperText(fn (): string => __('loyalty.hints.order_points', ['count' => app(LoyaltyPayments::class)->view((int) $this->order()->customer_id)['balance']]))
                            ->numeric()->integer()->minValue(0)
                            ->visible(fn (): bool => $this->maySpendPoints()),
                    ]),

                Section::make(__('order_edit.page.contacts'))
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextInput::make('customer_name')->label(__('admin_orders.view.name'))->required()->maxLength(255),
                        TextInput::make('customer_phone')->label(__('admin_orders.view.phone'))->helperText(__('order_edit.hints.phone'))->required()->maxLength(32),
                        TextInput::make('customer_email')->label(__('admin_orders.view.email'))->helperText(__('order_edit.hints.email'))->email()->maxLength(255),
                        Textarea::make('customer_comment')->label(__('admin_orders.view.customer_comment'))->helperText(__('order_edit.hints.customer_comment'))->rows(2)->maxLength(5000),
                        Textarea::make('manager_comment')->label(__('admin_orders.view.manager_comment'))->helperText(__('order_edit.hints.manager_comment'))->rows(2)->maxLength(5000),
                        Toggle::make('notify')
                            ->label(__('order_edit.page.notify'))
                            ->helperText(fn (Get $get): string => match (true) {
                                filled($get('customer_email')) && $this->isInquiry() => __('order_edit.hints.notify_inquiry'),
                                filled($get('customer_email')) => __('order_edit.hints.notify_changed'),
                                $this->isInquiry() => __('order_edit.hints.notify'),
                                default => __('order_edit.hints.notify_no_email'),
                            }),
                    ]),
            ]);
    }

    /** @var array<array-key, string>|null */
    private ?array $creditOptions = null;

    /**
     * CR-08: the methods the editor may switch to: deferred payment for a buyer with terms, or back from it. Empty when
     * there is nothing to switch.
     *
     * @return array<array-key, string>
     */
    private function creditMethodOptions(): array
    {
        if ($this->creditOptions !== null) {
            return $this->creditOptions;
        }

        $order = $this->order();
        $credit = app(CreditService::class);

        if ($this->isInquiry() || ! CreditService::isCreditType($order) || ! $credit->enabled()) {
            return $this->creditOptions = [];
        }

        if ($order->credit_account_id !== null) {
            return $this->creditOptions = collect(app(CheckoutMethods::class)->allPayments())->mapWithKeys(fn (PaymentOption $option): array => [$option->key => $option->name])->all();
        }

        $account = $credit->accountForOrder($order);

        return $this->creditOptions = $account === null ? [] : [CreditService::KEY => CreditService::methodName($account->term_days)];
    }

    private function maySpendPoints(): bool
    {
        $order = $this->order();

        return ! $this->isInquiry() && $order->type === OrderType::Order && $order->customer_id !== null
            && (app(LoyaltyFeatures::class)->enabled() || LoyaltyPayments::points($order) > 0)
            && app(PermissionService::class)->allowsCurrent('loyalty.spend');
    }

    private function mayTopUpCertificate(): bool
    {
        $user = $this->actor();

        return $user !== null && ! $this->isInquiry() && $this->order()->gift_certificate_id !== null
            && app(CertificatePayments::class)->mayTopUp($this->order(), $user);
    }

    /** The chosen method when it is priced for an address: zones or a delivery service (the order stores the name). */
    private function destinationOption(mixed $name): ?DeliveryOption
    {
        foreach (app(CheckoutMethods::class)->allDeliveries() as $option) {
            if ($option->name === $name && $option->kind !== DeliveryKind::Fixed) {
                return $option;
            }
        }

        return null;
    }

    /** DL-11: a price the manager still has to set or confirm. */
    private function unconfirmedDelivery(): bool
    {
        return ! $this->isInquiry() && app(DeliveryFeatures::class)->addressPriced() && $this->order()->delivery?->price_confirmed === false;
    }

    private function mayCalculate(): bool
    {
        $user = $this->actor();

        return $user !== null && app(OrderEditor::class)->mayEdit($user);
    }

    /** «Рассчитать» (DL-13): fills the price field with the price of the tariff; nothing is saved. */
    private function calculateDeliveryAction(): Action
    {
        return Action::make('calculateDelivery')
            ->label(__('delivery.editor.calculate'))
            ->visible(fn (Get $get): bool => $this->destinationOption($get('delivery_method')) !== null && $this->mayCalculate())
            ->action(function (Get $get, Set $set): void {
                $option = $this->destinationOption($get('delivery_method'));

                if ($option === null || ! $this->mayCalculate()) {
                    return;
                }

                $lines = [];
                $products = Product::withTrashed()->findMany(array_filter(array_column((array) ($this->data['items'] ?? []), 'product_id')))->keyBy('id');
                // BN-38: a bundle without its own weight weighs what its parts weigh.
                app(BundleAvailability::class)->hydrateAll($products);
                $variants = ProductVariant::withTrashed()->findMany(array_filter(array_column((array) ($this->data['items'] ?? []), 'variant_id')))->keyBy('id');

                foreach ((array) ($this->data['items'] ?? []) as $row) {
                    $product = $products->get((int) ($row['product_id'] ?? 0));

                    // A bundle with a choice weighs what the chosen variants weigh.
                    if ($product !== null && filled($row['choice'] ?? null)) {
                        $product = app(EditorBundles::class)->chosenCard($product, BundleChoice::parse((string) $row['choice']));
                    }

                    $lines[] = ['product' => $product, 'variant' => $variants->get((int) ($row['variant_id'] ?? 0)), 'qty' => max(0, (int) ($row['qty'] ?? 0))];
                }

                $parcel = app(DeliveryFeatures::class)->dimensions() ? app(ParcelEstimator::class)->estimate($lines) : null;
                $quote = app(DeliveryPricing::class)->price($option, DestinationFields::destination((array) $this->data), $parcel, $this->itemsSum($this->data['items'] ?? []), null, QuoteMode::Staff);

                if ($quote->known() && ! $quote->isManager()) {
                    $set('delivery_price', Money::toRubles($quote->price));
                    Notification::make()->success()->title($option->kind === DeliveryKind::Carrier
                        ? __('delivery.editor.calculated_carrier', ['price' => Money::format($quote->price), 'source' => (string) $quote->source?->label()])
                        : __('delivery.editor.calculated', ['price' => Money::format($quote->price), 'zone' => (string) $quote->zoneName]))->send();

                    return;
                }

                if ($option->kind === DeliveryKind::Carrier && $quote->isManager()) {
                    Notification::make()->warning()->title(__('delivery.editor.no_answer'))->send();

                    return;
                }

                Notification::make()->warning()->title(app(CheckoutQuotes::class)->label($quote))->send();
            });
    }

    /**
     * @return array<string, string>
     */
    private function deliveryOptions(): array
    {
        $rows = array_values(app(SalesSettings::class)->delivery_methods);
        $names = [];

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));

            if ($name !== '' && ($row['is_active'] ?? false) && app(CheckoutMethods::class)->offers($row)) {
                $names[$name] = $name;
            }
        }

        $current = $this->order()->delivery_method;

        if ($current !== null && $current !== '') {
            $names[$current] = $current;
        }

        return $names;
    }

    /**
     * A new row whose price is still the auto-filled price list price follows the quantity (tiers), for display only:
     * the server resolves the final price again on save.
     */
    private function repriceUntouchedRow(Get $get, Set $set): void
    {
        $listPrice = $get('list_price');

        if ($get('item_id') !== null && $get('item_id') !== '') {
            return;
        }

        if ($listPrice === null || $listPrice === '' || $get('product_id') === null) {
            return;
        }

        if (filter_var($get('price_touched'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $listed = app(OrderEditor::class)->listPrice(
            $this->order(),
            (int) $get('product_id'),
            ($get('variant_id') ?? '') === '' ? null : (int) $get('variant_id'),
            max(1, (int) $get('qty')),
        );

        if ($listed === null) {
            return;
        }

        $set('price', Money::toRubles($listed));
        $set('list_price', Money::toRubles($listed));
    }

    /**
     * TD-22: «+1» on an existing new row refreshes the displayed tier price (display only, the server prices on save).
     *
     * @param  array<string, mixed>  $row
     */
    private function repriceNewRowData(string|int $rowKey, array $row, int $qty): void
    {
        $listPrice = $row['list_price'] ?? null;

        if (($row['item_id'] ?? null) !== null && $row['item_id'] !== '') {
            return;
        }

        if ($listPrice === null || $listPrice === '' || ($row['product_id'] ?? null) === null
            || filter_var($row['price_touched'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $listed = app(OrderEditor::class)->listPrice(
            $this->order(),
            (int) $row['product_id'],
            ($row['variant_id'] ?? '') === '' ? null : (int) $row['variant_id'],
            max(1, $qty),
        );

        if ($listed === null) {
            return;
        }

        $this->data['items'][$rowKey]['price'] = Money::toRubles($listed);
        $this->data['items'][$rowKey]['list_price'] = Money::toRubles($listed);
    }

    private function rowSum(mixed $qty, mixed $price): int
    {
        try {
            return (int) $qty * Money::fromRubles(is_scalar($price) ? (string) $price : null);
        } catch (InvalidArgumentException) {
            return 0;
        }
    }

    /**
     * @param  array<string, mixed>|null  $rows
     */
    private function itemsSum(?array $rows): int
    {
        return array_sum(array_map(fn (mixed $row): int => is_array($row) ? $this->rowSum($row['qty'] ?? 0, $row['price'] ?? 0) : 0, $rows ?? []));
    }

    /**
     * «Добавить товар»: a row with the price list price for the group of the order, or +1 on the row of the same unit.
     */
    public function addProduct(?string $key): void
    {
        $this->data['add_product'] = null;
        $parsed = $key === null ? null : OrderItemSearch::parse($key);

        if ($parsed === null) {
            return;
        }

        [$productId, $variantId] = $parsed;

        if ($variantId === null && $this->offerBundleChoice($productId)) {
            return;
        }

        $this->putUnit($productId, $variantId);
    }

    protected function addChosenBundle(int $productId, array $choice): void
    {
        $this->putUnit($productId, null, $choice);
    }

    /**
     * A new row, or +1 on the row of the same unit and the same choice.
     *
     * @param  array<int, int>  $choice
     */
    private function putUnit(int $productId, ?int $variantId, array $choice = []): void
    {
        $line = BundleChoice::canonical($choice);

        foreach ($this->data['items'] ?? [] as $rowKey => $row) {
            if ((int) ($row['product_id'] ?? 0) === $productId && ((int) ($row['variant_id'] ?? 0) ?: null) === $variantId && (string) ($row['choice'] ?? '') === $line) {
                $qty = min(QtyLimit::MAX, (int) $row['qty'] + 1);
                $this->data['items'][$rowKey]['qty'] = $qty;
                $this->repriceNewRowData($rowKey, $row, $qty);

                return;
            }
        }

        $editor = app(OrderEditor::class);
        $info = $editor->describeUnit($productId, $variantId, $choice);

        if ($info === null) {
            return;
        }

        $price = $editor->listPrice($this->order(), $productId, $variantId, 1);

        $this->data['items'][(string) Str::uuid()] = [
            'item_id' => null,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'name' => $info['name'],
            'sku' => $info['sku'],
            'unit' => $info['unit'],
            'parts' => $info['parts'],
            'qty' => 1,
            'price' => Money::toRubles($price ?? 0),
            'stored_price' => null,
            'list_price' => $price === null ? null : Money::toRubles($price),
            'price_touched' => false,
            'recalc' => false,
            'recalc_price' => null,
            ...($line === '' ? [] : ['choice' => $line]),
        ];
    }

    /**
     * «Пересчитать по прайсу» (OE-03): puts the price list price of the current quantity into every row and marks the
     * rows whose price changed.
     */
    public function recalculatePrices(): void
    {
        if (! $this->canEditPrices()) {
            return;
        }

        $editor = app(OrderEditor::class);
        $changed = 0;

        foreach ($this->data['items'] ?? [] as $rowKey => $row) {
            if (($row['product_id'] ?? null) === null) {
                continue;
            }

            $listed = $editor->listPrice($this->order(), (int) $row['product_id'], ($row['variant_id'] ?? null) === null ? null : (int) $row['variant_id'], max(1, (int) ($row['qty'] ?? 1)));

            if ($listed === null) {
                continue;
            }

            $this->data['items'][$rowKey]['price'] = Money::toRubles($listed);
            $this->data['items'][$rowKey]['recalc'] = true;
            $this->data['items'][$rowKey]['recalc_price'] = (string) $listed;

            if ($row['stored_price'] === null || Money::fromRubles((string) $row['stored_price']) !== $listed) {
                $changed++;
            }
        }

        Notification::make()->info()->title(__('order_edit.page.recalculated', ['count' => $changed]))->send();
    }

    /**
     * «Предпросмотр и сохранить»: validates the form, builds the plan on the server and opens the confirmation.
     */
    public function openPreview(): void
    {
        $user = $this->actor();

        if ($user === null) {
            return;
        }

        $data = $this->editData($this->form->getState());

        if ($data === null) {
            return;
        }

        try {
            $plan = $this->isInquiry()
                ? app(OrderEditor::class)->previewNewOrder($this->order(), $data, $user)
                : app(OrderEditor::class)->preview($this->order()->id, $data, $user);
        } catch (SalesException|AuthorizationException $e) {
            Notification::make()->danger()->title(__('order_edit.errors.preview_failed'))->body($e->getMessage())->send();

            return;
        }

        $this->preview = $this->present($plan);

        if (! $this->isInquiry() && ! $this->preview['changed']) {
            Notification::make()->info()->title(__('order_edit.preview.nothing'))->send();

            return;
        }

        $this->mountAction('confirmSave');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(EditPlan $plan): array
    {
        return app(EditPreviewPresenter::class)->present($plan, $this->isInquiry() ? OrderType::Order : $this->order()->type);
    }

    public function confirmSaveAction(): Action
    {
        return Action::make('confirmSave')
            ->label(__('order_edit.preview.save'))
            ->modalHeading(fn (): string => $this->isInquiry() ? __('order_edit.preview.inquiry_heading') : __('order_edit.preview.heading'))
            ->modalContent(fn (): View => view('filament.orders.edit-preview', ['preview' => $this->preview]))
            ->modalSubmitActionLabel(__('order_edit.preview.save'))
            ->modalCancelActionLabel(__('order_edit.preview.cancel'))
            ->modalWidth(Width::FiveExtraLarge)
            ->color('primary')
            ->action(fn () => $this->save());
    }

    /**
     * Saves the confirmed form. A conflict, a shortage or any broken rule keeps the form as it is.
     */
    public function save(): void
    {
        $user = $this->actor();
        $data = $this->editData($this->form->getState());

        if ($user === null || $data === null) {
            return;
        }

        try {
            if ($this->isInquiry()) {
                $order = app(OrderService::class)->createFromInquiry($this->order(), $this->version, $data, $user);

                Notification::make()->success()->title(__('order_edit.page.order_created', ['number' => $order->number]))->send();
                $this->redirect(OrderResource::getUrl('view', ['record' => $order]));

                return;
            }

            app(OrderEditor::class)->apply($this->order()->id, $this->version, $data, $user);
        } catch (ConcurrentEditException $e) {
            Notification::make()->danger()->persistent()->title(__('order_edit.errors.conflict_title'))->body($e->getMessage())->send();

            return;
        } catch (SalesException|AuthorizationException $e) {
            Notification::make()->danger()->persistent()->title(__('order_edit.errors.save_failed'))->body($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title(__('order_edit.page.saved'))->send();
        $this->redirect(OrderResource::getUrl('view', ['record' => $this->order()]));
    }

    /**
     * The form state as {@see EditData}; null (with a notification) when an amount cannot be read.
     *
     * @param  array<string, mixed>  $state
     */
    private function editData(array $state): ?EditData
    {
        $canPrices = $this->canEditPrices();
        $order = $this->order();

        try {
            $items = [];

            foreach ($state['items'] ?? [] as $row) {
                $price = $canPrices ? Money::fromRubles((string) ($row['price'] ?? '0')) : null;
                $recalc = $canPrices && filter_var($row['recalc'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    && (string) $price === (string) ($row['recalc_price'] ?? '');
                $itemId = ($row['item_id'] ?? null) === null || $row['item_id'] === '' ? null : (int) $row['item_id'];

                // A new row that still carries the auto-filled list price sends no price: the service resolves it for the final quantity.
                if ($itemId === null && $price !== null && ($row['list_price'] ?? null) !== null && $row['list_price'] !== ''
                    && ! filter_var($row['price_touched'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $price = null;
                }

                $items[] = new EditItem(
                    $itemId,
                    $itemId === null && ($row['product_id'] ?? null) !== null ? (int) $row['product_id'] : null,
                    $itemId === null && ($row['variant_id'] ?? null) !== null && $row['variant_id'] !== '' ? (int) $row['variant_id'] : null,
                    (int) ($row['qty'] ?? 0),
                    $recalc ? null : $price,
                    $recalc,
                    $itemId === null ? BundleChoice::parse((string) ($row['choice'] ?? '')) : [],
                );
            }

            $reservation = $order->type === OrderType::Reservation;

            return new EditData(
                $items,
                (string) ($state['customer_name'] ?? ''),
                (string) ($state['customer_phone'] ?? ''),
                $state['customer_email'] ?? null,
                $reservation ? $order->delivery_method : ($state['delivery_method'] ?? null),
                $reservation ? $order->delivery_address : ($state['delivery_address'] ?? null),
                $reservation ? Money::fromRubles($order->delivery_price) : Money::fromRubles((string) ($state['delivery_price'] ?? '0')),
                $canPrices ? Money::fromRubles((string) ($state['manual_discount'] ?? '0')) : Money::fromRubles((string) $order->manual_discount),
                $state['customer_comment'] ?? null,
                $state['manager_comment'] ?? null,
                (bool) ($state['notify'] ?? false),
                autoDiscounts: $canPrices && array_key_exists('auto_discounts', $state) ? (bool) $state['auto_discounts'] : null,
                destination: $reservation ? null : DestinationFields::destination($state),
                confirmDelivery: (bool) ($state['delivery_confirm'] ?? false),
                pickupPointId: ! $reservation && is_numeric($state['delivery_pickup'] ?? null) ? (int) $state['delivery_pickup'] : null,
                redeemCertificate: (bool) ($state['redeem_certificate'] ?? false),
                // An untouched field leaves the points to the limit (LP-17).
                paymentMethod: filled($state['payment_method'] ?? null) ? (string) $state['payment_method'] : null,
                creditReason: filled($state['credit_reason'] ?? null) ? (string) $state['credit_reason'] : null,
                points: $this->maySpendPoints() && is_numeric($state['points'] ?? null) && (int) $state['points'] !== LoyaltyPayments::points($order) ? (int) $state['points'] : null,
            );
        } catch (InvalidArgumentException) {
            Notification::make()->danger()->title(__('order_edit.errors.amount_invalid'))->send();

            return null;
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(__('order_edit.page.back'))
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => OrderResource::getUrl('view', ['record' => $this->order()])),
        ];
    }

    private function actor(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
