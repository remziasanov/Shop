<?php

declare(strict_types=1);

use App\Filament\Resources\MenuItems\Pages\ListMenuItems;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\MenuItem;
use App\Models\Page;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;

/*
 * HN-14, NF-190, D-436: every action with an irreversible result says in its window what disappears or changes and what
 * stays. The list below is the definition of «irreversible actions»; a new delete action has to be added to it (or to
 * the exceptions with a reason), which forces somebody to write its text.
 */

/** File (under app/Filament) => the places where the irreversible actions of that file are declared. */
const IRREVERSIBLE = [
    'Pages/EditMailTemplate.php' => ["Action::make('revert')", "Action::make('resetStandard')"],
    'Pages/MySecurity.php' => ["Action::make('endSessions')"],
    'Pages/MyTelegram.php' => ["Action::make('disconnect')"],
    'Pages/Settings/ManageTelegramSettings.php' => ["Action::make('disconnectBot')"],
    'Pages/Settings/Sections/Delivery/CarriersTab.php' => ["Action::make('forget_'"],
    'Pages/Settings/Sections/Marketing/IndexNowTab.php' => ["Action::make('newIndexNowKey')"],
    'Pages/Settings/Sections/OrderDesk/ReportsTab.php' => ["Action::make('backfillCosts')"],
    'Resources/Api/ApiTokens/ApiTokenResource.php' => ["Action::make('revoke')"],
    'Resources/Attributes/AttributeResource.php' => ['DeleteAction::make('],
    'Resources/Attributes/RelationManagers/ValuesRelationManager.php' => ["Action::make('merge')", "Action::make('delete')"],
    'Resources/Automation/AutomationRules/Pages/EditAutomationRule.php' => ['DeleteAction::make('],
    'Resources/Blog/BlogPosts/BlogPostResource.php' => ["BulkAction::make('delete')", 'DeleteAction::make('],
    'Resources/Blog/BlogRubrics/BlogRubricResource.php' => ['DeleteAction::make('],
    'Resources/Blog/BlogRubrics/Pages/EditBlogRubric.php' => ['DeleteAction::make('],
    'Resources/Categories/CategoryResource.php' => ['DeleteAction::make(', "BulkAction::make('delete')"],
    'Resources/Categories/Support/CategoryFiltersTab.php' => ["Action::make('reset_filter_set')"],
    'Resources/Collections/Pages/EditCollection.php' => ['DeleteAction::make('],
    'Resources/Collections/Tables/CollectionsTable.php' => ['DeleteAction::make('],
    'Resources/Companies/RelationManagers/MembersRelationManager.php' => ["Action::make('remove')"],
    'Resources/CustomerGroups/CustomerGroupResource.php' => ['DeleteAction::make('],
    'Resources/CustomerSegments/Support/SegmentActions.php' => ["Action::make('delete')"],
    'Resources/Customers/Pages/ViewCustomer.php' => ["Action::make('anonymize')", "Action::make('revoke_consent')"],
    'Resources/Customers/RelationManagers/LoyaltyRelationManager.php' => ["Action::make('adjust')"],
    'Resources/Customers/Tables/CustomersTable.php' => ["BulkAction::make('change_group')"],
    'Resources/DeliveryZones/Actions/ZoneActions.php' => ['DeleteAction::make('],
    'Resources/DiscountRules/Tables/DiscountRulesTable.php' => ["Action::make('archive')", "Action::make('delete')"],
    'Resources/Exchange/ExchangeSources/Pages/EditExchangeSource.php' => ['DeleteAction::make('],
    'Resources/Exports/ExportResource.php' => ["Action::make('delete_file')"],
    'Resources/GiftCertificates/Support/CertificateActions.php' => ["Action::make('send')", "Action::make('adjust')", 'Action::make($name)'],
    'Resources/Imports/ImportResource.php' => ['DeleteAction::make('],
    'Resources/Imports/Pages/ViewImport.php' => ["Action::make('run_anyway')", "Action::make('reject')"],
    'Resources/Mailings/Support/MailingActions.php' => ["Action::make('start')", "Action::make('delete')", 'return $confirm ?'],
    'Resources/MenuItems/MenuItemResource.php' => ['DeleteAction::make(', 'DeleteBulkAction::make('],
    'Resources/MenuItems/Pages/EditMenuItem.php' => ['DeleteAction::make('],
    'Resources/OptionTypes/OptionTypeResource.php' => ['DeleteAction::make('],
    'Resources/OptionTypes/RelationManagers/ValuesRelationManager.php' => ["Action::make('merge')", "Action::make('delete')"],
    'Resources/OrderReturns/Actions/ReturnActions.php' => ["Action::make('post')", "Action::make('cancelReturn')", "Action::make('deleteReturn')"],
    'Resources/Orders/Concerns/ShipmentActions.php' => ["\$this->shipmentStep('shipment_cancel'", "\$this->shipmentStep('shipment_remove'"],
    'Resources/Orders/Pages/ViewOrder.php' => ['DeleteAction::make(', "Action::make('change_status')", "Action::make('void_payment')", "Action::make('detach_certificate')", "Action::make('mark_paid')"],
    'Resources/Orders/Tables/OrdersTable.php' => ['DeleteBulkAction::make('],
    'Resources/Pages/PageResource.php' => ['DeleteAction::make(', 'DeleteBulkAction::make('],
    'Resources/Pages/Pages/EditPage.php' => ['DeleteAction::make('],
    'Resources/PriceLists/PriceListAssignment.php' => ["BulkAction::make('assign_price_list')"],
    'Resources/PriceLists/PriceListResource.php' => ['DeleteAction::make('],
    'Resources/PriceLists/RelationManagers/ItemsRelationManager.php' => ["Action::make('remove')"],
    'Resources/PriceRules/PriceRuleResource.php' => ['DeleteAction::make('],
    'Resources/Products/Pages/EditProduct.php' => ['DeleteAction::make(', 'ForceDeleteAction::make('],
    'Resources/Products/RelationManagers/ProductImagesRelationManager.php' => ['DeleteAction::make(', 'DeleteBulkAction::make('],
    'Resources/Products/RelationManagers/VariantsRelationManager.php' => ["Action::make('delete_variant')"],
    'Resources/Products/Support/BulkPriceChangeAction.php' => ['$this
            ->label'],
    'Resources/Products/Support/BundleDiscountBulkAction.php' => ['$this
            ->label'],
    'Resources/Products/Support/GroupPriceBulkAction.php' => ['$this
            ->label'],
    'Resources/Products/Support/RemoveAttributeBulkAction.php' => ['$this
            ->label'],
    'Resources/Products/Support/SetAttributeBulkAction.php' => ['$this
            ->label'],
    'Resources/Products/Support/SetMeasuresBulkAction.php' => ['$this->label'],
    'Resources/Products/Support/VariantSwitchActions.php' => ["Action::make('disable_variants')"],
    'Resources/Products/Tables/ProductsTable.php' => ['DeleteBulkAction::make(', 'ForceDeleteBulkAction::make(', 'BulkAction::make($name)'],
    'Resources/PromoCodes/Pages/EditPromoCode.php' => ['DeleteAction::make('],
    'Resources/PromoCodes/Tables/PromoCodesTable.php' => ['DeleteAction::make('],
    'Resources/PromoLinks/Pages/EditPromoLink.php' => ['DeleteAction::make('],
    'Resources/PromoLinks/Tables/PromoLinksTable.php' => ['DeleteAction::make('],
    'Resources/Referrals/ReferralResource.php' => ["Action::make('approve')", "Action::make('reject')"],
    'Resources/Reviews/Actions/ReviewActions.php' => ["Action::make('remove_reply')", "Action::make('delete_photo')", "Action::make('delete_review')"],
    'Resources/Roles/Pages/EditRole.php' => ['DeleteAction::make('],
    'Resources/Roles/RoleResource.php' => ['DeleteAction::make('],
    'Resources/SearchMisses/Pages/ListSearchMisses.php' => ["Action::make('clear')"],
    'Resources/SearchMisses/SearchMissResource.php' => ['DeleteAction::make(', 'DeleteBulkAction::make('],
    'Resources/SearchSynonyms/SearchSynonymResource.php' => ['DeleteAction::make(', 'DeleteBulkAction::make('],
    'Resources/StaffSignIns/Pages/ListStaffSignIns.php' => ["Action::make('trimAddresses')"],
    'Resources/StockMovements/Actions/AdjustStockAction.php' => ['Action::make($name)'],
    'Resources/StockReceipts/Actions/ReceiptActions.php' => ["Action::make('post')", "Action::make('cancelReceipt')", "Action::make('deleteReceipt')"],
    'Resources/StockReceipts/RelationManagers/ReceiptItemsRelationManager.php' => ["Action::make('removeLine')", "BulkAction::make('removeLines')"],
    'Resources/StockSubscriptions/StockSubscriptionResource.php' => ['DeleteAction::make(', 'DeleteBulkAction::make(', "Action::make('delete_recipient')"],
    'Resources/Stocktakes/Pages/CountStocktake.php' => ["Action::make('refresh')"],
    'Resources/Stocktakes/Pages/StocktakeDiscrepancies.php' => ["Action::make('refresh')"],
    'Resources/Stocktakes/Pages/ViewStocktake.php' => ["Action::make('refresh_uncounted')", "Action::make('refresh_changed')", "Action::make('post')", "Action::make('delete')"],
    'Resources/Tags/TagResource.php' => ['DeleteAction::make('],
    'Resources/Users/Pages/EditUser.php' => ['DeleteAction::make('],
    'Resources/Users/UserResource.php' => ['DeleteAction::make(', "Action::make('unlink_telegram')"],
    'Resources/Webhooks/WebhookEndpoints/Pages/EditWebhookEndpoint.php' => ['DeleteAction::make(', "Action::make('rotate')"],
    'Resources/WholesaleApplications/Actions/WholesaleDecisionActions.php' => ["Action::make('reject')"],
    'Support/TwoFactorActions.php' => ["Action::make('regenerateRecoveryCodes')", "Action::make('replaceAppAuthentication')"],
    'Support/UserSecurityActions.php' => ["Action::make('resetTwoFactor')", "Action::make('endSessions')"],
];

/** Delete actions that need no text, with the reason. None so far. */
const DELETE_EXCEPTIONS = [];

/**
 * The declaration of an action that starts at `$offset`: up to the first comma or semicolon at the depth of the start,
 * or the bracket that closes the surrounding list.
 */
function chainAt(string $source, int $offset): string
{
    $depth = 0;

    for ($i = $offset, $n = strlen($source); $i < $n; $i++) {
        $char = $source[$i];

        if ($char === "'" || $char === '"') {
            for ($i++; $i < $n && $source[$i] !== $char; $i++) {
                $i += $source[$i] === '\\' ? 1 : 0;
            }
        } elseif (substr($source, $i, 2) === '//') {
            $i = (int) strpos($source, "\n", $i);
        } elseif (str_contains('([{', $char)) {
            $depth++;
        } elseif (str_contains(')]}', $char)) {
            if ($depth === 0) {
                break;
            }

            $depth--;
        } elseif (($char === ',' || $char === ';') && $depth === 0) {
            break;
        }
    }

    return substr($source, $offset, $i - $offset);
}

/** @return list<string> the declarations that start with the marker */
function declarations(string $file, string $marker): array
{
    $source = (string) file_get_contents(app_path('Filament/'.$file));
    // A marker that names a class is not matched inside a longer class name (DeleteAction in ForceDeleteAction).
    preg_match_all('/(?<![A-Za-z])'.preg_quote($marker, '/').'/', $source, $found, PREG_OFFSET_CAPTURE);

    return array_map(fn (array $match): string => chainAt($source, $match[1]), $found[0]);
}

it('gives every irreversible action its own text', function (): void {
    foreach (IRREVERSIBLE as $file => $markers) {
        foreach ($markers as $marker) {
            $chains = declarations($file, $marker);

            expect($chains)->not->toBeEmpty("{$file}: «{$marker}» is not declared any more, update the list");

            foreach ($chains as $chain) {
                expect(str_contains($chain, '->modalDescription('))->toBeTrue("{$file}: {$marker} has no modalDescription")
                    ->and(str_contains($chain, 'Вы уверены'))->toBeFalse("{$file}: {$marker}")
                    ->and(preg_match('/->modalDescription\(\s*__\(\'filament-actions::/', $chain))->toBe(0, "{$file}: {$marker}");
            }
        }
    }
});

it('knows every delete action of the panel', function (): void {
    $pattern = '/(?<![A-Za-z])((?:ForceDelete|Delete|Detach|Dissociate)(?:Bulk)?Action)::make\(/';
    $unknown = [];

    foreach (Finder::create()->files()->in(app_path('Filament'))->name('*.php') as $file) {
        preg_match_all($pattern, $file->getContents(), $found);

        foreach (array_unique($found[1]) as $class) {
            $name = str_replace('\\', '/', $file->getRelativePathname());

            if (! in_array($class.'::make(', IRREVERSIBLE[$name] ?? [], true) && ! isset(DELETE_EXCEPTIONS[$name.' '.$class])) {
                $unknown[] = "{$name} {$class}";
            }
        }
    }

    expect($unknown)->toBe([]);
});

it('uses every text of help_actions and has every used one', function (): void {
    $defined = array_keys(Arr::dot(require lang_path('ru/help_actions.php')));
    $used = [];

    foreach (Finder::create()->files()->in(app_path('Filament'))->name('*.php') as $file) {
        $source = $file->getContents();
        preg_match_all("/help_actions\.([a-z_]+\.[a-z_]+)/", $source, $found);
        array_push($used, ...array_filter($found[1], fn (string $key): bool => ! str_ends_with($key, '_')));

        // «move», «set_mode» and friends are built from the action name.
        if (str_contains($source, "help_actions.products.bulk_'.")) {
            array_push($used, ...array_map(fn (string $name): string => 'products.bulk_'.$name, ['move', 'set_mode', 'set_age', 'set_flags']));
        }
    }

    expect(array_values(array_diff($defined, $used)))->toBe([])
        ->and(array_values(array_diff($used, $defined)))->toBe([]);
});

it('shows the text of a delete action in its window', function (string $pageClass, Closure $record, string $action, string $key): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test($pageClass, ['record' => $record()->getKey()])
        ->mountAction($action)
        ->assertMountedActionModalSee(__($key));
})->with([
    'product' => [EditProduct::class, fn () => Product::factory()->create(), 'delete', 'help_actions.products.delete'],
    'page' => [EditPage::class, fn () => Page::factory()->create(), 'delete', 'help_actions.content.page_delete'],
]);

it('shows the text of a table delete action in its window', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $item = MenuItem::factory()->create();

    Livewire::test(ListMenuItems::class)
        ->mountAction(TestAction::make('delete')->table($item))
        ->assertMountedActionModalSee(__('help_actions.content.menu_delete'));

    Livewire::test(ListUsers::class)
        ->mountAction(TestAction::make('delete')->table(User::factory()->manager()->create()))
        ->assertMountedActionModalSee(__('help_actions.users.delete'));
});
