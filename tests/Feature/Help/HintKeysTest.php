<?php

declare(strict_types=1);

use App\Enums\MeasureSource;
use App\Enums\ProductRelationType;
use App\Filament\Resources\Products\Support\RelatedProductsEditor;
use Illuminate\Support\Arr;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * HN-16 / NF-191: a field hint text lives at `<file>.hints.<field>` (rule in D-437). The guard reads the source, so a
 * hint under an old-style key, a hint key nobody reads or a new `…_hint` key fails the build.
 */

/**
 * Calls whose argument shows no translation key: «file:field» => [reason, source that builds the text, prefix it reads].
 * This list must not grow: give the call a `hints.` key in its own argument instead.
 */
const HINT_KEYLESS_CALLS = [
    'app/Filament/Resources/Categories/CategoryResource.php:age_restriction' => [
        'AgeHint builds the line from the age in force', 'app/Services/Age/AgeHint.php', 'age_gate.hints.',
    ],
    'app/Filament/Resources/Products/Schemas/ProductForm.php:age_restriction' => [
        'AgeHint builds the line from the age in force', 'app/Services/Age/AgeHint.php', 'age_gate.hints.',
    ],
    'app/Filament/Resources/Products/Schemas/ProductForm.php:is_active' => [
        'usedInBundles() lists the bundles of the product', 'app/Filament/Resources/Products/Schemas/ProductForm.php', 'bundles.hints.',
    ],
    'app/Filament/Resources/Products/Schemas/ProductForm.php:low_stock_threshold' => [
        'thresholdHint() adds the threshold in force', 'app/Filament/Resources/Products/Schemas/ProductForm.php', 'admin_products.hints.',
    ],
    'app/Filament/Resources/Products/Schemas/ProductForm.php:weight_g' => [
        'measureHint() picks the text by the weight source', 'app/Filament/Resources/Products/Schemas/ProductForm.php', 'delivery.hints.weight_g.',
    ],
    'app/Filament/Resources/PriceRules/Schemas/PriceRuleForm.php:value' => [
        'valueHint() picks the text by the action', 'app/Filament/Resources/PriceRules/Schemas/PriceRuleForm.php', 'admin_pricing.hints.',
    ],
    'app/Filament/Resources/Roles/Schemas/RoleForm.php:$group . \'.\' . self::key($section)' => [
        'SCRIPT_RIGHT_HINTS maps a rights section to its warning', 'app/Filament/Resources/Roles/Schemas/RoleForm.php', 'roles.hints.',
    ],
];

/** Keys read by a hint that are not hint texts. */
const HINT_SHARED_KEYS = [
    'mailings.errors.no_test' => 'the reason the mailing cannot be sent, the same sentence MailingService reports',
];

/** `->hint(...)` lines that are not field hints: «file:field» => the only key they may show. */
const HINT_NOTE_CALLS = [
    'app/Filament/Resources/Orders/Pages/EditOrderContents.php:price' => 'order_edit.page.was_price',
];

/** Keys ending in `_hint` or `_help` that are not field hints: reason => keys. */
const HINT_LIKE_KEYS = [
    'storefront, cabinet and other page texts (Blade views, Livewire, services): not form fields' => [
        'account.register.password_hint',
        'account.login.by_code_hint',
        'account.login.unconfirmed_hint',
        'account.index.profile_hint',
        'account.index.orders_hint',
        'account.index.addresses_hint',
        'account.index.company_hint',
        'account.index.notifications_hint',
        'account.index.security_hint',
        'account.addresses.label_hint',
        'account.company.inn_hint',
        'account.company.kpp_hint',
        'account.company.ogrn_hint',
        'b2b.quick.menu_hint',
        'b2b.quick.list_hint',
        'b2b.quick.file_hint',
        'b2b.companies.menu_hint',
        'b2b.credit.method_hint',
        'b2b.credit.menu_hint',
        'certificates.checkout.reservation_hint',
        'certificates.cabinet.menu_hint',
        'consent.cabinet.telegram_hint',
        'customer_export.form.all_hint',
        'customer_export.list.index_hint',
        'group_prices.cart.tier_hint',
        'loyalty.referral.tile_hint',
        'loyalty.order.card_hint',
        'loyalty.box.cart_hint',
        'loyalty.cabinet.menu_hint',
        'reviews.form.email_hint',
        'reviews.form.phone_hint',
        'reviews.form.photos_hint',
        'reviews.cabinet.menu_hint',
        'storefront_sales.cart.delivery_hint',
        'storefront_sales.checkout.choice_hint',
        'storefront_sales.reservation.desired_hint',
        'telegram.cabinet.start_hint',
        'telegram_miniapp.me.login_hint',
        'telegram_miniapp.me.register_hint',
        'telegram_miniapp.login.code_hint',
        'wholesale.page.menu_hint',
        'wholesale.form.company_hint',
        'wholesale.form.inn_hint',
        'wholesale.form.kpp_hint',
        'wholesale.form.comment_hint',
        'wishlist.login_hint',
        'wishlist.menu_hint',
    ],
    'mail texts' => [
        'account.mail.email_changed_hint',
        'customer_export.mail.login_hint',
    ],
    'descriptions of sections and widgets, lines of text above fields' => [
        'admin_content.menu.table.reorder_hint',
        'admin_group_prices.rules.section_hint',
        'admin_pricing.rules.sections.period_hint',
        'admin_products.photos.reorder_hint',
        'automation.rules.conditions_hint',
        'blocks.admin.category_hint',
        'bundles.admin.fixed_hint',
        'bundles.admin.calculated_hint',
        'bundles.choice.admin.row_hint',
        'customer_groups.fields.allowed_hint',
        'customers.widget.new_week_hint',
        'customers.widget.unverified_hint',
        'dashboard.requests.expiring_hint',
        'delivery.fields.section_hint',
        'delivery.fields.category_hint',
        'mailings.stats.sent_hint',
        'promo_admin.codes.fields.confirm_discount_change_hint',
        'promo_admin.links.fields.utm_hint',
        'roles.form.sensitive_hint',
        'security.role_hint',
        'segments.fields.conditions_hint',
        'telegram_notify.admin.section_help',
        'themes.admin.section_theme_hint',
        'themes.admin.section_overrides_hint',
        'themes.a11y.section_hint',
        'wholesale.widget.new_hint',
    ],
    'texts of confirmation windows' => [
        'admin_group_prices.price_list.refresh_all_hint',
        'promo_admin.batches.actions.generate_hint',
        'promo_admin.batches.actions.apply_template_hint',
        'security.sessions.own_hint',
        'security.journal.trim_hint',
        'security.users.reset_hint',
    ],
    'column tooltips' => [
        'admin_categories.table.products_count_hint',
        'wishlist.admin.column_hint',
    ],
    'notes in admin Blade views' => [
        'admin_attributes.migration.loss_hint',
        'certificates.code_page.issued_hint',
        'import_ui.mapping.sheet_help',
        'import_ui.mapping.mode_full_sync_help',
        'import_ui.mapping.dry_run_help',
        'import_ui.process.browser_hint',
        'integrations.exchange.awaiting_help',
        'returns.form.bundle_hint',
        'security.page.two_factor_hint',
        'telegram_staff.personal.toggle_help',
    ],
    'messages of services (system checks, notices)' => [
        'integrations.exchange.off_hint',
        'security.doctor.time_hint',
        'variants.doctor.skus_hint',
        'variants.doctor.aggregates_hint',
    ],
    'labels of fields and names of sections that end so' => [
        'discounts.admin.fields.show_hint',
        'pwa.admin.install_hint',
        'roles.sections.settings__help',
    ],
];

/**
 * The key of a translation call as the source shows it: every branch of a ternary, and for a concatenation the literal
 * part up to the first run-time value (such a prefix ends with a dot).
 *
 * @return list<string>
 */
function hintKeyBranches(Node\Expr $key): array
{
    if ($key instanceof Node\Expr\Ternary) {
        return [...hintKeyBranches($key->if ?? $key->cond), ...hintKeyBranches($key->else)];
    }

    $literal = '';
    $leaves = [$key];

    while ($leaves !== []) {
        $leaf = array_shift($leaves);

        if ($leaf instanceof Node\Expr\BinaryOp\Concat) {
            array_unshift($leaves, $leaf->left, $leaf->right);
        } elseif ($leaf instanceof Node\Scalar\String_) {
            $literal .= $leaf->value;
        } elseif ($literal !== '') {
            break;
        }
    }

    return [$literal];
}

/** @return list<array{file: string, field: string, keys: list<string>}> every `->helperText(...)` of app/ and `->hint(...)` of app/Filament/ */
function hintCalls(): array
{
    static $calls = null;

    if ($calls !== null) {
        return $calls;
    }

    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $calls = [];

    foreach (hintSources(['app']) as $file => $code) {
        // Outside the panel `hint()` is something else (the discount engine has one).
        $methods = str_starts_with($file, 'app/Filament/') ? ['helperText', 'hint'] : ['helperText'];

        if (! str_contains($code, 'helperText') && ! str_contains($code, '->hint(')) {
            continue;
        }

        $found = $finder->find($parser->parse($code) ?? [], fn (Node $node): bool => ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
            && $node->name instanceof Node\Identifier && in_array($node->name->name, $methods, true));

        foreach ($found as $call) {
            $component = $call->var;

            while ($component instanceof Node\Expr\MethodCall) {
                $component = $component->var;
            }

            $name = $component instanceof Node\Expr\StaticCall ? ($component->args[0]->value ?? null) : $component;
            $argument = $call->args[0]->value;
            $keys = [];

            // A bare string is a text written in code: it has no key at all and fails the check below.
            if ($argument instanceof Node\Scalar\String_) {
                $keys[] = $argument->value;
            }

            foreach ($finder->find([$argument], fn (Node $node): bool => $node instanceof Node\Expr\FuncCall
                && $node->name instanceof Node\Name && in_array($node->name->toString(), ['__', 'trans', 'trans_choice'], true)) as $translation) {
                $keys = [...$keys, ...hintKeyBranches($translation->args[0]->value)];
            }

            $calls[] = [
                'file' => $file,
                'field' => match (true) {
                    $name instanceof Node\Scalar\String_ => $name->value,
                    $name === null => '',
                    default => (new Standard)->prettyPrintExpr($name),
                },
                'keys' => array_values(array_filter($keys, fn (string $key): bool => $key !== '')),
            ];
        }
    }

    return $calls;
}

/**
 * @param  list<string>  $directories
 * @return array<string, string> project path => source
 */
function hintSources(array $directories): array
{
    $sources = [];

    foreach ($directories as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $sources[ltrim(substr($file->getPathname(), strlen(base_path())), '/')] = (string) file_get_contents($file->getPathname());
            }
        }
    }

    ksort($sources);

    return $sources;
}

/** @return list<string> every leaf key of lang/ru */
function hintLangKeys(): array
{
    $keys = [];

    foreach (glob(lang_path('ru/*.php')) as $file) {
        foreach (array_keys(Arr::dot(require $file)) as $key) {
            $keys[] = basename($file, '.php').'.'.$key;
        }
    }

    return $keys;
}

/**
 * Keys that code builds at run time (D-437, «dynamic reads»).
 *
 * @param  array<string, string>  $sources
 * @return list<string>
 */
function dynamicHintKeys(array $sources): array
{
    $code = implode("\n", $sources);
    $keys = [];

    // ShowsStage36Functions: functionToggle('name', 'page') reads page.hints.name.
    preg_match_all('/functionToggle\(\'([a-z0-9_]+)\', \'([a-z0-9_.]+)\'\)/', $code, $toggles, PREG_SET_ORDER);

    foreach ($toggles as [, $name, $page]) {
        $keys[] = $page.'.hints.'.$name;
    }

    // These forms finish the key with a name they hold as a string literal of their own.
    foreach (['delivery_settings.hints.', 'reengagement.settings.hints.'] as $prefix) {
        foreach (hintLangKeys() as $key) {
            if (str_starts_with($key, $prefix) && str_contains($code, "'".substr($key, strlen($prefix))."'")) {
                $keys[] = $key;
            }
        }
    }

    foreach (ProductRelationType::cases() as $type) {
        $keys[] = 'related.hints.'.RelatedProductsEditor::field($type);
    }

    foreach (MeasureSource::cases() as $source) {
        $keys[] = 'delivery.hints.weight_g.'.$source->value;
    }

    return $keys;
}

it('takes every field hint from a hints. key (HN-16)', function (): void {
    $wrong = [];

    foreach (hintCalls() as $call) {
        foreach ($call['keys'] as $key) {
            if (! str_contains($key, '.hints.') && ! array_key_exists($key, HINT_SHARED_KEYS)
                && (HINT_NOTE_CALLS[$call['file'].':'.$call['field']] ?? null) !== $key) {
                $wrong[] = $call['file'].':'.$call['field'].' -> '.$key;
            }
        }
    }

    expect(count(hintCalls()))->toBeGreaterThan(400)
        ->and($wrong)->toBe([]);

    // An exception whose call is gone leaves the list.
    $calls = array_map(fn (array $call): string => $call['file'].':'.$call['field'], hintCalls());

    expect(array_values(array_diff(array_keys(HINT_NOTE_CALLS), $calls)))->toBe([]);
});

it('does not let the list of calls without a visible key grow (NF-191)', function (): void {
    $keyless = array_map(
        fn (array $call): string => $call['file'].':'.$call['field'],
        array_values(array_filter(hintCalls(), fn (array $call): bool => $call['keys'] === [])),
    );

    expect(array_values(array_diff($keyless, array_keys(HINT_KEYLESS_CALLS))))->toBe([])
        ->and(array_values(array_diff(array_keys(HINT_KEYLESS_CALLS), $keyless)))->toBe([])
        ->and($keyless)->toHaveCount(count(HINT_KEYLESS_CALLS))
        ->and(HINT_KEYLESS_CALLS)->toHaveCount(7);

    foreach (HINT_KEYLESS_CALLS as [, $source, $prefix]) {
        expect((string) file_get_contents(base_path($source)))->toContain("'".$prefix);
    }
});

it('reads every hints. key of lang/ru (NF-191)', function (): void {
    $sources = hintSources(['app', 'resources', 'routes', 'config', 'database']);
    $code = implode("\n", $sources);
    $dynamic = array_flip(dynamicHintKeys($sources));

    $unused = array_values(array_filter(
        hintLangKeys(),
        fn (string $key): bool => str_contains($key, '.hints.')
            && ! isset($dynamic[$key])
            && ! str_contains($code, "'".$key."'"),
    ));

    expect($unused)->toBe([]);
});

it('has every hints. key that the code names (NF-191)', function (): void {
    $defined = array_flip(hintLangKeys());
    $missing = [];

    foreach (hintCalls() as $call) {
        foreach ($call['keys'] as $key) {
            // A key finished at run time ends with a dot and is covered by the dynamic reads.
            if (str_contains($key, '.hints.') && ! str_ends_with($key, '.') && ! isset($defined[$key])) {
                $missing[] = $call['file'].':'.$call['field'].' -> '.$key;
            }
        }
    }

    expect($missing)->toBe([]);
});

it('keeps no `_hint` or `_help` key outside the explicit list (HN-16)', function (): void {
    $listed = array_merge(...array_values(HINT_LIKE_KEYS));
    $found = array_values(array_filter(
        hintLangKeys(),
        fn (string $key): bool => ! str_contains($key, '.hints.') && preg_match('/(_hint|_help)$/', $key) === 1,
    ));

    expect(array_values(array_diff($found, $listed)))->toBe([])
        // A key that is gone leaves the list too.
        ->and(array_values(array_diff($listed, $found)))->toBe([]);
});
