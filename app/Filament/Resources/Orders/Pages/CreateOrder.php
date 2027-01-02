<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\CompanyPointsMode;
use App\Enums\ConsentSource;
use App\Enums\DeliveryKind;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Exceptions\SalesException;
use App\Filament\Resources\Orders\Concerns\ChoosesBundleVariants;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Support\DestinationFields;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\GiftCertificate;
use App\Models\Order;
use App\Models\Page as ContentPage;
use App\Models\Product;
use App\Models\User;
use App\Services\Age\AgeGate;
use App\Services\B2b\Credit\CreditService;
use App\Services\Bundles\BundleChoice;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Certificates\CertificatePayments;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\Companies\Membership;
use App\Services\Delivery\DeliveryPricing;
use App\Services\Discounts\AutoDiscounts;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\Orders\EditItem;
use App\Services\Orders\EditPlan;
use App\Services\Orders\EditPreviewPresenter;
use App\Services\Orders\ManualOrderCustomerSearch;
use App\Services\Orders\ManualOrderData;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderItemSearch;
use App\Services\Orders\PaymentLedger;
use App\Services\Sales\CheckoutMethods;
use App\Services\Sales\DeliveryOption;
use App\Services\Users\PermissionService;
use App\Settings\B2bSettings;
use App\Settings\LegalSettings;
use App\Settings\OrderDeskSettings;
use App\Settings\ReviewSettings;
use App\Support\Money;
use App\Support\QtyLimit;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

/**
 * «Создать заказ» (DO-01…DO-11): the buyer, the positions, the promo code, delivery, the consent and a preview before
 * saving. The page only collects data; {@see OrderEditor} checks everything again and creates the order.
 *
 * @property-read Schema $form
 */
class CreateOrder extends Page
{
    use ChoosesBundleVariants;

    protected static string $resource = OrderResource::class;

    protected string $view = 'filament.orders.create';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** DO-10: the UUID of the future order, issued when the page opens. */
    #[Locked]
    public string $uuid = '';

    /** @var array<string, mixed> the formatted preview shown in the confirmation modal */
    public array $preview = [];

    public static function canAccess(array $parameters = []): bool
    {
        return Gate::allows('create', Order::class);
    }

    public function mount(): void
    {
        $this->authorizeCreate();
        $desk = app(OrderDeskSettings::class);
        $this->uuid = (string) Str::uuid();

        $this->form->fill([
            'buyer_mode' => $this->canSearchCustomers() ? 'existing' : 'new',
            'customer_id' => null,
            'company_id' => null,
            'address_id' => null,
            'group_id' => null,
            'customer_name' => '',
            'customer_phone' => '',
            'customer_email' => null,
            'add_product' => null,
            'items' => [],
            'promo_code' => null,
            'manual_discount' => '0.00',
            'apply_discounts' => true,
            'delivery_method' => null,
            'delivery_price' => null,
            'delivery_region' => null,
            'delivery_city' => null,
            'delivery_postal' => null,
            'delivery_address' => null,
            'payment_method' => null,
            'payment_received' => false,
            'payment_amount' => null,
            'desired_date' => null,
            'source' => $desk->manual_order_sources[0] ?? null,
            'customer_comment' => null,
            'manager_comment' => null,
            'consent' => false,
            'consent_source' => null,
            'age_confirmed' => false,
            'review_request' => false,
            'notify' => $desk->manual_notify_customer,
        ]);
    }

    public function getTitle(): string
    {
        return __('order_desk.manual.title');
    }

    public function getBreadcrumb(): string
    {
        return __('order_desk.manual.title');
    }

    /** GC-18: the certificate of the typed code; the code itself is not kept. Re-checked on the server at the save. */
    #[Locked]
    public ?int $certificateId = null;

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                $this->buyerSection(),
                $this->itemsSection(),
                $this->deliverySection(),
                $this->commentsSection(),
                $this->consentSection(),
            ]);
    }

    private function buyerSection(): Section
    {
        return Section::make(__('order_desk.manual.sections.buyer'))
            ->columns(['default' => 1, 'md' => 3])
            ->schema([
                Radio::make('buyer_mode')
                    ->hiddenLabel()
                    ->options([
                        'existing' => __('order_desk.manual.buyer.existing'),
                        'new' => __('order_desk.manual.buyer.new'),
                    ])
                    ->inline()
                    ->live()
                    ->visible(fn (): bool => $this->canSearchCustomers())
                    ->afterStateUpdated(fn () => $this->clearCustomer())
                    ->columnSpanFull(),
                Select::make('customer_id')
                    ->label(__('order_desk.manual.fields.customer'))->helperText(__('order_desk.hints.customer'))
                    ->placeholder(__('order_desk.manual.fields.customer_placeholder'))
                    ->searchable()
                    ->live()
                    ->visible(fn (Get $get): bool => $this->canSearchCustomers() && $get('buyer_mode') === 'existing')
                    ->getSearchResultsUsing(fn (string $search): array => $this->canSearchCustomers() ? app(ManualOrderCustomerSearch::class)->options($search) : [])
                    ->getOptionLabelUsing(function (mixed $value): ?string {
                        $customer = $this->customer($value);

                        return $customer === null ? null : app(ManualOrderCustomerSearch::class)->label($customer);
                    })
                    ->afterStateUpdated(fn (mixed $state) => $this->fillCustomer($state))
                    ->columnSpanFull(),
                Text::make(fn (Get $get): string => $this->customerFacts($get('customer_id')))
                    ->visible(fn (Get $get): bool => $this->customer($get('customer_id')) !== null)
                    ->columnSpanFull(),
                // CO-05: a member may be buying for one of their companies.
                Select::make('company_id')
                    ->label(__('order_desk.manual.fields.company'))->helperText(__('order_desk.hints.company'))
                    ->placeholder(__('b2b.companies.buying_self'))
                    ->options(fn (Get $get): array => $this->companyOptions($get('buyer_mode'), $get('customer_id')))
                    ->live()
                    ->native(false)
                    ->visible(fn (Get $get): bool => $this->companyOptions($get('buyer_mode'), $get('customer_id')) !== [])
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        // The terms belong to the payer: the choice of the method is made again.
                        if ($get('payment_method') === CreditService::KEY) {
                            $set('payment_method', null);
                        }
                    })
                    ->columnSpanFull(),
                Select::make('group_id')
                    ->label(__('order_desk.manual.fields.group'))->helperText(__('order_desk.hints.group'))
                    ->placeholder(__('order_desk.manual.fields.group_guest'))
                    ->options(fn (): array => CustomerGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                    ->live()
                    ->visible(fn (Get $get): bool => $this->canEditPrices() && $get('buyer_mode') !== 'existing')
                    ->columnSpanFull(),
                TextInput::make('customer_name')->label(__('admin_orders.view.name'))->required()->maxLength(255),
                TextInput::make('customer_phone')->label(__('admin_orders.view.phone'))->helperText(__('order_edit.hints.phone'))->required()->maxLength(32),
                TextInput::make('customer_email')->label(__('admin_orders.view.email'))->helperText(__('order_edit.hints.email'))->email()->maxLength(255),
            ]);
    }

    private function itemsSection(): Section
    {
        $canPrices = $this->canEditPrices();

        return Section::make(__('order_edit.page.items'))
            ->schema([
                Select::make('add_product')
                    ->label(__('order_edit.page.add_product'))->helperText(__('order_edit.hints.add_product'))
                    ->placeholder(__('order_edit.page.add_product_placeholder'))
                    ->searchable()
                    ->live()
                    ->dehydrated(false)
                    ->getSearchResultsUsing(fn (string $search): array => app(OrderItemSearch::class)->options($search))
                    ->getOptionLabelUsing(fn (): ?string => null)
                    ->afterStateUpdated(fn (?string $state) => $this->addProduct($state)),
                Repeater::make('items')
                    ->hiddenLabel()
                    ->table([
                        TableColumn::make(__('order_edit.page.col_item')),
                        TableColumn::make(__('order_edit.page.col_qty'))->width('8rem'),
                        TableColumn::make(__('order_edit.page.col_price'))->width('14rem'),
                    ])
                    ->addable(false)
                    ->reorderable(false)
                    ->defaultItems(0)
                    ->minItems(1)
                    ->schema([
                        Hidden::make('product_id'),
                        Hidden::make('variant_id'),
                        Hidden::make('name'),
                        Hidden::make('sku'),
                        Hidden::make('parts'),
                        // BN-67: only rows with a choice carry it.
                        Hidden::make('choice')->visible(fn (Get $get): bool => filled($get('choice'))),
                        Text::make(fn (Get $get): string => trim((string) $get('name')).' · '.$get('sku')
                            .(filled($get('parts')) ? ' — '.__('bundles.admin.composition', ['parts' => $get('parts')]) : '').(filled($get('choice')) ? ' · '.__('bundles.choice.admin.row_hint') : '')),
                        TextInput::make('qty')
                            ->hiddenLabel()
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(QtyLimit::MAX)
                            ->required()
                            ->live(onBlur: true),
                        TextInput::make('price')
                            ->hiddenLabel()
                            ->numeric()
                            ->minValue(0)
                            ->step('0.01')
                            ->readOnly(! $canPrices)
                            ->live(onBlur: true)
                            ->placeholder(fn (Get $get): string => $this->listPriceText($get('product_id'), $get('variant_id'), $get('qty'))),
                    ]),
                Text::make(__('order_desk.manual.hints.price_empty')),
                // DS-20.
                Toggle::make('apply_discounts')
                    ->label(__('order_desk.manual.fields.apply_discounts'))->helperText(__('order_desk.hints.apply_discounts'))
                    ->visible(fn (): bool => app(AutoDiscounts::class)->enabled()),
                TextInput::make('promo_code')
                    ->label(__('order_desk.manual.fields.promo_code'))->helperText(__('order_desk.hints.promo_code'))
                    ->maxLength(64),
                TextInput::make('manual_discount')
                    ->label(__('order_edit.fields.manual_discount'))->helperText($canPrices ? __('order_edit.hints.manual_discount') : __('order_edit.hints.manual_discount_forbidden'))
                    ->numeric()
                    ->minValue(0)
                    ->step('0.01')
                    ->suffix('₽')
                    ->readOnly(! $canPrices),
                // LP-17: the points of the chosen customer.
                TextInput::make('points')
                    ->label(__('loyalty.order.staff_field'))
                    ->helperText(fn (Get $get): string => __('loyalty.hints.order_points', ['count' => app(LoyaltyPayments::class)->view((int) $get('customer_id'))['balance']]))
                    ->numeric()->integer()->minValue(0)
                    ->visible(fn (Get $get): bool => $this->maySpendPoints($get('buyer_mode'), $get('customer_id'), $get('company_id'))),
                Text::make(fn (): string => $this->certificateText())
                    ->visible(fn (): bool => $this->certificateId !== null && $this->mayUseCertificates()),
                Actions::make([$this->addCertificateAction(), $this->removeCertificateAction()])
                    ->visible(fn (): bool => $this->mayUseCertificates()),
            ]);
    }

    private function deliverySection(): Section
    {
        $methods = app(CheckoutMethods::class);

        return Section::make(__('order_edit.page.delivery'))
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                Select::make('delivery_method')
                    ->label(__('admin_orders.view.delivery_method'))->helperText(__('order_desk.hints.delivery_method'))
                    ->options(fn (): array => collect($methods->allDeliveries())->mapWithKeys(fn ($option): array => [$option->key => $option->name])->all())
                    ->required(fn (): bool => $methods->allDeliveries() !== [])
                    ->live()
                    ->native(false),
                ...DestinationFields::make(fn (Get $get): bool => collect($methods->allDeliveries())->contains(fn (DeliveryOption $option): bool => $option->key === $get('delivery_method') && $option->kind !== DeliveryKind::Fixed)),
                DestinationFields::pickup(fn (mixed $key): ?DeliveryOption => collect($methods->allDeliveries())->firstWhere('key', $key)),
                TextInput::make('delivery_price')
                    ->label(__('order_edit.fields.delivery_price'))
                    ->helperText(__('order_desk.manual.hints.delivery_price'))
                    ->numeric()
                    ->minValue(0)
                    ->step('0.01')
                    ->suffix('₽')
                    ->placeholder(fn (Get $get): string => $this->deliveryRuleText($get)),
                Select::make('address_id')
                    ->label(__('order_desk.manual.fields.saved_address'))->helperText(__('order_desk.hints.saved_address'))
                    ->options(fn (Get $get): array => $this->customer($get('customer_id'))?->addresses->mapWithKeys(fn ($address): array => [$address->id => $address->label.': '.$address->address])->all() ?? [])
                    ->live()
                    ->dehydrated(false)
                    ->visible(fn (Get $get): bool => ($this->customer($get('customer_id'))?->addresses->count() ?? 0) > 0)
                    ->afterStateUpdated(fn (mixed $state, Get $get, Set $set) => $set('delivery_address', $this->customer($get('customer_id'))?->addresses->firstWhere('id', (int) $state)?->address))
                    ->columnSpanFull(),
                Textarea::make('delivery_address')
                    ->label(__('admin_orders.view.delivery_address'))->helperText(__('order_desk.hints.delivery_address'))
                    ->rows(2)
                    ->maxLength(2000)
                    ->columnSpanFull(),
                Select::make('payment_method')
                    ->label(__('admin_orders.view.payment_method'))->helperText(__('order_desk.hints.payment_method'))
                    ->options(fn (Get $get): array => collect($methods->allPayments())->mapWithKeys(fn ($option): array => [$option->key => $option->name])->all()
                        + $this->creditOption($get('buyer_mode'), $get('customer_id'), $get('company_id')))
                    ->live()
                    ->native(false),
                // CR-08: a sum above the limit needs the right and a reason.
                TextInput::make('credit_reason')
                    ->label(__('b2b.credit.override_reason'))->helperText(__('admin_orders.hints.credit_reason'))
                    ->maxLength(500)
                    ->visible(fn (Get $get): bool => $get('payment_method') === CreditService::KEY && app(PermissionService::class)->allowsCurrent('credit.override')),
                Toggle::make('payment_received')
                    ->label(__('payments.fields.received'))->helperText(__('order_desk.hints.payment_received'))
                    ->live()
                    ->visible(fn (): bool => app(PaymentLedger::class)->mayManage($this->actor())),
                TextInput::make('payment_amount')
                    ->label(__('payments.fields.amount'))
                    ->helperText(__('payments.hints.received_amount'))
                    ->numeric()
                    ->minValue(0.01)
                    ->step('0.01')
                    ->suffix('₽')
                    ->visible(fn (Get $get): bool => (bool) $get('payment_received') && app(PaymentLedger::class)->mayManage($this->actor())),
                DatePicker::make('desired_date')
                    ->label(__('admin_orders.view.desired_date'))->helperText(__('order_desk.hints.desired_date'))
                    ->minDate(now()->startOfDay()),
            ]);
    }

    private function commentsSection(): Section
    {
        return Section::make(__('admin_orders.view.section_comments'))
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                Select::make('source')
                    ->label(__('order_desk.manual.fields.source'))->helperText(__('order_desk.hints.source'))
                    ->options(fn (): array => array_combine(app(OrderDeskSettings::class)->manual_order_sources, app(OrderDeskSettings::class)->manual_order_sources))
                    ->native(false),
                Toggle::make('notify')->label(__('order_edit.page.notify'))->helperText(__('order_desk.hints.notify')),
                Textarea::make('customer_comment')->label(__('admin_orders.view.customer_comment'))->helperText(__('order_edit.hints.customer_comment'))->rows(2)->maxLength(5000),
                Textarea::make('manager_comment')->label(__('admin_orders.view.manager_comment'))->helperText(__('order_edit.hints.manager_comment'))->rows(2)->maxLength(5000),
            ]);
    }

    private function consentSection(): Section
    {
        return Section::make(__('order_desk.manual.sections.consent'))
            ->schema([
                Text::make(fn (): HtmlString => $this->consentText()),
                Checkbox::make('consent')
                    ->label(__('order_desk.manual.fields.consent'))->helperText(__('order_desk.hints.consent'))
                    ->accepted()
                    ->validationMessages(['accepted' => __('order_desk.manual.errors.consent_required')]),
                Select::make('consent_source')
                    ->label(__('order_desk.manual.fields.consent_source'))->helperText(__('order_desk.hints.consent_source'))
                    ->options(ConsentSource::staffOptions())
                    ->required()
                    ->native(false),
                Checkbox::make('age_confirmed')
                    ->label(fn (Get $get): string => __('order_desk.manual.fields.age_confirmed', ['age' => $this->ageLevel($get('items')) ?? '']))->helperText(__('order_desk.hints.age_confirmed'))
                    ->visible(fn (Get $get): bool => $this->ageLevel($get('items')) !== null),
                // RV-27: unticked by default, only while the reminders are on.
                Checkbox::make('review_request')
                    ->label(__('order_desk.manual.fields.review_request'))->helperText(__('order_desk.hints.review_request'))
                    ->visible(fn (): bool => app(ReviewSettings::class)->enabled && app(ReviewSettings::class)->requests_enabled),
            ]);
    }

    /**
     * DO-07: the text the staff member reads to the customer, the setting or the default with a link to the policy.
     */
    private function consentText(): HtmlString
    {
        $custom = app(OrderDeskSettings::class)->manual_consent_text;
        $html = nl2br(e($custom ?? __('order_desk.manual.consent_default')));
        $pageId = app(LegalSettings::class)->privacy_page_id;
        $slug = $pageId === null ? null : ContentPage::query()->active()->whereKey($pageId)->value('slug');

        if ($custom === null && $slug !== null) {
            $html .= ' <a class="underline" target="_blank" rel="noopener" href="'.e(route('page.show', $slug)).'">'.e(__('order_desk.manual.policy_link')).'</a>';
        }

        return new HtmlString($html);
    }

    /**
     * «Добавить товар»: a new row, or +1 on the row of the same unit.
     */
    public function addProduct(?string $key): void
    {
        $this->authorizeCreate();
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
        $this->authorizeCreate();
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
                $this->data['items'][$rowKey]['qty'] = min(QtyLimit::MAX, (int) $row['qty'] + 1);

                return;
            }
        }

        $info = app(OrderEditor::class)->describeUnit($productId, $variantId, $choice);

        if ($info === null) {
            return;
        }

        $this->data['items'][(string) Str::uuid()] = [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'name' => $info['name'],
            'sku' => $info['sku'],
            'parts' => $info['parts'],
            'qty' => 1,
            'price' => null,
            ...($line === '' ? [] : ['choice' => $line]),
        ];
    }

    /**
     * Validates the form, builds the plan on the server and opens the confirmation (DO-09).
     */
    public function openPreview(): void
    {
        $this->authorizeCreate();
        $data = $this->orderData($this->form->getState());

        if ($data === null) {
            return;
        }

        try {
            $plan = app(OrderEditor::class)->previewManual($data, $this->actor());
        } catch (SalesException|AuthorizationException $e) {
            $this->fail(__('order_edit.errors.preview_failed'), $e->getMessage());

            return;
        }

        $this->preview = $this->present($plan);
        $this->mountAction('confirmSave');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(EditPlan $plan): array
    {
        return app(EditPreviewPresenter::class)->present($plan, OrderType::Order, creating: true);
    }

    public function confirmSaveAction(): Action
    {
        return Action::make('confirmSave')
            ->label(__('order_desk.manual.save'))
            ->modalHeading(__('order_desk.manual.preview_heading'))
            ->modalContent(fn (): View => view('filament.orders.edit-preview', ['preview' => $this->preview]))
            ->modalSubmitActionLabel(__('order_desk.manual.save'))
            ->modalCancelActionLabel(__('order_edit.preview.cancel'))
            ->modalWidth(Width::FiveExtraLarge)
            ->color('primary')
            ->action(fn () => $this->save());
    }

    /**
     * Creates the order. A broken rule or a shortage keeps the form as it is.
     */
    public function save(): void
    {
        $this->authorizeCreate();
        $data = $this->orderData($this->form->getState());

        if ($data === null) {
            return;
        }

        try {
            $order = app(OrderEditor::class)->createManual($data, $this->actor());
        } catch (SalesException|AuthorizationException $e) {
            $this->fail(__('order_desk.manual.save_failed'), $e->getMessage());

            return;
        }

        // A repeated save of the same page gives back the order it made before: say so, nothing new was stored.
        $order->wasRecentlyCreated
            ? Notification::make()->success()->title(__('order_edit.page.order_created', ['number' => $order->number]))->send()
            : Notification::make()->warning()->title(__('order_desk.manual.already_created', ['number' => $order->number]))->send();

        $this->redirect(OrderResource::getUrl('view', ['record' => $order]));
    }

    private function mayUseCertificates(): bool
    {
        return app(CertificateFeatures::class)->enabled() && app(PermissionService::class)->allowsCurrent('gift_certificates.redeem');
    }

    private function maySpendPoints(mixed $buyerMode, mixed $customerId, mixed $companyId): bool
    {
        return $buyerMode === 'existing' && is_numeric($customerId) && app(LoyaltyFeatures::class)->enabled()
            && (! is_numeric($companyId) || app(B2bSettings::class)->company_points !== CompanyPointsMode::None)
            && app(PermissionService::class)->allowsCurrent('loyalty.spend');
    }

    /**
     * CR-08: «Оплата с отсрочкой» for a found buyer with active terms.
     *
     * @return array<string, string>
     */
    private function creditOption(mixed $buyerMode, mixed $customerId, mixed $companyId): array
    {
        $credit = app(CreditService::class);

        if ($buyerMode !== 'existing' || ! is_numeric($customerId) || ! $credit->enabled() || ! $this->canSearchCustomers()) {
            return [];
        }

        $account = $credit->accountForBuyer(is_numeric($companyId) ? (int) $companyId : null, (int) $customerId);

        return $account === null ? [] : [CreditService::KEY => CreditService::methodName($account->term_days)];
    }

    private function certificateText(): string
    {
        $certificate = GiftCertificate::query()->listed()->find($this->certificateId);

        return $certificate === null ? '' : __('certificates.order.manual_applied', [
            'code' => $certificate->maskedCode(),
            'balance' => Money::format(Money::fromRubles($certificate->balance)),
        ]);
    }

    /** GC-18: the code is typed in a modal of its own, so that it is not part of the form of the order. */
    private function addCertificateAction(): Action
    {
        return Action::make('addCertificate')
            ->label(__('certificates.order.manual_add'))
            ->color('gray')
            ->visible(fn (): bool => $this->certificateId === null)
            ->modalHeading(__('certificates.order.manual_field'))
            ->schema([TextInput::make('code')->label(__('certificates.find.label'))->helperText(__('order_desk.hints.certificate_code'))->required()->maxLength(100)->autocomplete(false)])
            ->action(function (array $data): void {
                $order = new Order;
                $order->type = OrderType::Order;
                $order->status = OrderStatus::New;
                $existing = ($this->data['buyer_mode'] ?? 'new') === 'existing' && $this->canSearchCustomers();
                $order->customer_id = $existing && filled($this->data['customer_id'] ?? null) ? (int) $this->data['customer_id'] : null;

                try {
                    $this->certificateId = app(CertificatePayments::class)->lookup($this->actor(), $order, (string) ($data['code'] ?? ''), (string) request()->ip())->certificate->id;
                } catch (SalesException|AuthorizationException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                }
            });
    }

    private function removeCertificateAction(): Action
    {
        return Action::make('removeCertificate')
            ->label(__('certificates.order.manual_remove'))
            ->color('gray')
            ->visible(fn (): bool => $this->certificateId !== null)
            ->action(fn () => $this->certificateId = null);
    }

    private function fail(string $title, string $body): void
    {
        Notification::make()->danger()->persistent()->title($title)->body($body)->send();
    }

    /**
     * The form state as {@see ManualOrderData}; null (with a notification) when an amount cannot be read.
     *
     * @param  array<string, mixed>  $state
     */
    private function orderData(array $state): ?ManualOrderData
    {
        $canPrices = $this->canEditPrices();
        $existing = ($state['buyer_mode'] ?? 'new') === 'existing' && $this->canSearchCustomers();

        try {
            $items = [];

            foreach ($state['items'] ?? [] as $row) {
                $price = $canPrices && filled($row['price'] ?? null) ? Money::fromRubles((string) $row['price']) : null;
                $variant = ($row['variant_id'] ?? null) === null || $row['variant_id'] === '' ? null : (int) $row['variant_id'];
                $items[] = new EditItem(null, (int) $row['product_id'], $variant, (int) $row['qty'], $price, choice: BundleChoice::parse((string) ($row['choice'] ?? '')));
            }

            $deliveryPrice = filled($state['delivery_price'] ?? null) ? Money::fromRubles((string) $state['delivery_price']) : null;
            $discount = $canPrices && filled($state['manual_discount'] ?? null) ? Money::fromRubles((string) $state['manual_discount']) : 0;
            $paymentAmount = filled($state['payment_amount'] ?? null) ? Money::fromRubles((string) $state['payment_amount']) : null;
        } catch (InvalidArgumentException) {
            $this->fail(__('order_desk.manual.save_failed'), __('order_edit.errors.amount_invalid'));

            return null;
        }

        $customerId = $existing && filled($state['customer_id'] ?? null) ? (int) $state['customer_id'] : null;
        $companyId = $customerId !== null && filled($state['company_id'] ?? null) ? (int) $state['company_id'] : null;

        if ($existing && $customerId === null) {
            $this->fail(__('order_desk.manual.save_failed'), __('order_desk.manual.errors.customer_missing'));

            return null;
        }

        return new ManualOrderData(
            uuid: $this->uuid,
            items: $items,
            customerName: (string) ($state['customer_name'] ?? ''),
            customerPhone: (string) ($state['customer_phone'] ?? ''),
            customerEmail: $state['customer_email'] ?? null,
            customerId: $customerId,
            groupId: ! $existing && filled($state['group_id'] ?? null) ? (int) $state['group_id'] : null,
            deliveryMethod: $state['delivery_method'] ?? null,
            deliveryAddress: $state['delivery_address'] ?? null,
            deliveryPrice: $deliveryPrice,
            paymentMethod: $state['payment_method'] ?? null,
            desiredDate: filled($state['desired_date'] ?? null) ? CarbonImmutable::parse((string) $state['desired_date']) : null,
            manualDiscount: $discount,
            promoCode: $state['promo_code'] ?? null,
            source: $state['source'] ?? null,
            customerComment: $state['customer_comment'] ?? null,
            managerComment: $state['manager_comment'] ?? null,
            consent: (bool) ($state['consent'] ?? false),
            consentSource: ConsentSource::tryFrom((string) ($state['consent_source'] ?? '')),
            ageConfirmed: (bool) ($state['age_confirmed'] ?? false),
            notifyCustomer: (bool) ($state['notify'] ?? false),
            paymentReceived: (bool) ($state['payment_received'] ?? false),
            paymentAmount: $paymentAmount,
            applyDiscounts: (bool) ($state['apply_discounts'] ?? true),
            reviewRequest: (bool) ($state['review_request'] ?? false),
            destination: DestinationFields::destination($state),
            pickupPointId: is_numeric($state['delivery_pickup'] ?? null) ? (int) $state['delivery_pickup'] : null,
            certificateId: $this->certificateId,
            creditReason: filled($state['credit_reason'] ?? null) ? (string) $state['credit_reason'] : null,
            points: $this->maySpendPoints($state['buyer_mode'] ?? null, $customerId, $companyId) && is_numeric($state['points'] ?? null) ? max(0, (int) $state['points']) : 0,
            companyId: $companyId,
        );
    }

    private function fillCustomer(mixed $id): void
    {
        $customer = $this->customer($id);
        $this->data['address_id'] = null;
        $this->data['company_id'] = null;

        if ($customer === null) {
            return;
        }

        // As at a checkout: the company the customer buys for now is chosen.
        $this->data['company_id'] = app(CompanyAccess::class)->acting($customer)?->companyId;

        $this->data['customer_name'] = $customer->name;
        $this->data['customer_phone'] = (string) $customer->phone;
        $this->data['customer_email'] = $customer->email;
    }

    private function clearCustomer(): void
    {
        $this->data['customer_id'] = null;
        $this->data['company_id'] = null;
        $this->data['address_id'] = null;
        $this->data['group_id'] = null;
    }

    private function customer(mixed $id): ?Customer
    {
        if (! filled($id) || ! $this->canSearchCustomers()) {
            return null;
        }

        return app(ManualOrderCustomerSearch::class)->find((int) $id);
    }

    /**
     * CO-05: the companies the found customer may place orders for; empty while companies are off.
     *
     * @return array<int, string>
     */
    private function companyOptions(mixed $buyerMode, mixed $customerId): array
    {
        $customer = $buyerMode === 'existing' ? $this->customer($customerId) : null;
        $access = app(CompanyAccess::class);

        if ($customer === null || ! $access->participates($customer)) {
            return [];
        }

        return array_map(fn (Membership $membership): string => $membership->name, $access->orderable($customer));
    }

    private function customerFacts(mixed $id): string
    {
        $customer = $this->customer($id);

        if ($customer === null) {
            return '';
        }

        $facts = [__('order_desk.manual.buyer.group', ['name' => $customer->effectiveGroup()->name])];

        if ($customer->company !== null) {
            $facts[] = __('order_desk.manual.buyer.payer', ['name' => $customer->company->name]);
        }

        return implode(' · ', $facts);
    }

    /**
     * The group whose price list the placeholders show (display only, the server prices on save).
     */
    private function displayGroupId(): ?int
    {
        $data = $this->data ?? [];
        $customer = ($data['buyer_mode'] ?? '') === 'existing' ? $this->customer($data['customer_id'] ?? null) : null;

        if ($customer !== null) {
            $company = $this->chosenCompany($customer);

            return $company === null ? $customer->effectiveGroup()->id : app(CompanyAccess::class)->group($customer, $company)->id;
        }

        return $this->canEditPrices() && filled($data['group_id'] ?? null) ? (int) $data['group_id'] : null;
    }

    private function chosenCompany(Customer $customer): ?Membership
    {
        $id = $this->data['company_id'] ?? null;
        $access = app(CompanyAccess::class);

        return is_numeric($id) && $access->participates($customer) ? ($access->orderable($customer)[(int) $id] ?? null) : null;
    }

    private function listPriceValue(mixed $productId, mixed $variantId, mixed $qty): ?int
    {
        if (! filled($productId)) {
            return null;
        }

        $draft = new Order;
        $draft->customer_group_id = $this->displayGroupId();
        $customer = ($this->data['buyer_mode'] ?? '') === 'existing' ? $this->customer($this->data['customer_id'] ?? null) : null;
        $company = $customer === null ? null : $this->chosenCompany($customer);

        if ($company !== null) {
            // The price list of the company in the placeholders.
            $draft->customer_id = $customer->id;
            $draft->customer_company_id = $company->companyId;
        }

        return app(OrderEditor::class)->listPrice($draft, (int) $productId, filled($variantId) ? (int) $variantId : null, max(1, (int) $qty));
    }

    private function listPriceText(mixed $productId, mixed $variantId, mixed $qty): string
    {
        $price = $this->listPriceValue($productId, $variantId, $qty);

        return $price === null ? '' : __('order_desk.manual.hints.list_price', ['price' => Money::format($price)]);
    }

    private function deliveryRuleText(Get $get): string
    {
        $method = app(CheckoutMethods::class)->allDeliveries();
        $sum = 0;

        foreach ((array) $get('items') as $row) {
            $typed = $row['price'] ?? null;

            try {
                $price = filled($typed) ? Money::fromRubles((string) $typed) : $this->listPriceValue($row['product_id'] ?? null, $row['variant_id'] ?? null, $row['qty'] ?? 1);
            } catch (InvalidArgumentException) {
                $price = 0;
            }

            $sum += (int) ($row['qty'] ?? 0) * (int) $price;
        }

        foreach ($method as $option) {
            if ($option->key === $get('delivery_method')) {
                // A zones method is priced on save, for the address and the weight.
                return $option->kind === DeliveryKind::Fixed ? Money::format(app(DeliveryPricing::class)->price($option, null, null, $sum)->price) : '';
            }
        }

        return '';
    }

    private function ageLevel(mixed $items): ?int
    {
        $ids = array_values(array_filter(array_map(fn (mixed $row): int => (int) ($row['product_id'] ?? 0), (array) $items)));

        if ($ids === []) {
            return null;
        }

        return app(AgeGate::class)->requiredForProducts(Product::query()->whereIn('id', $ids)->get())?->minAge();
    }

    private function canSearchCustomers(): bool
    {
        return app(PermissionService::class)->allows($this->actor(), 'customers.view');
    }

    private function canEditPrices(): bool
    {
        return app(OrderEditor::class)->mayEditPrices($this->actor());
    }

    private function authorizeCreate(): void
    {
        abort_unless(Gate::allows('create', Order::class), 403);
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
