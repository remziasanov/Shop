<?php

declare(strict_types=1);

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\PhoneVerificationJournal;
use App\Models\User;
use Filament\Facades\Filament;

/**
 * NF-189: menu names are distinct and written like the rest of the menu; no translation keys or model names on screen.
 */
beforeEach(function (): void {
    $this->actingAs(User::factory()->admin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

/** @return list<string> the labels of every page and resource that has a menu group or is the dashboard */
function menuLabels(): array
{
    $panel = Filament::getPanel('admin');
    $labels = [];

    foreach ([...$panel->getResources(), ...$panel->getPages()] as $class) {
        if ($class::shouldRegisterNavigation() && ($class::getNavigationGroup() !== null || $class === Filament\Pages\Dashboard::class || is_a($class, Dashboard::class, true))) {
            $labels[] = (string) $class::getNavigationLabel();
        }
    }

    return $labels;
}

it('gives every menu item a name of its own (NF-189)', function (): void {
    $labels = menuLabels();

    // «Рассылки» and «Отзывы» name a section and its settings page in two menu groups; D-429 did not list them (D-432).
    $duplicates = array_keys(array_filter(array_count_values($labels), fn (int $count): bool => $count > 1));

    expect(array_values(array_diff($duplicates, ['Рассылки', 'Отзывы'])))->toBe([])
        ->and($labels)->toContain('Главная', 'Главная страница', 'Автоскидки', 'Автоскидки: настройки', 'Подтверждение телефона', 'Журнал подтверждений телефона');
});

it('writes the second word of a menu item in lower case (NF-189)', function (): void {
    expect(menuLabels())->toContain('Правила цен', 'История цен', 'Партии кодов', 'Зоны доставки', 'Пункты выдачи', 'Движение остатков', 'Журнал сообщений');

    // A capital after a space is a proper name, never a title-cased word.
    $titleCased = array_filter(menuLabels(), fn (string $label): bool => preg_match('/ [А-ЯЁ][а-яё]/u', $label) === 1);

    expect(array_values($titleCased))->toBe([]);
});

it('names the records of the phone verification journal in Russian (NF-189)', function (): void {
    $this->get(PhoneVerificationJournal::getUrl())->assertOk()
        ->assertSee('Не найдено подтверждений телефона')
        ->assertDontSee('phone verifications');
});

it('has a Russian text for the loading state of lazy widgets (NF-189)', function (): void {
    app()->setLocale('ru');

    expect(__('filament::loading.label'))->toBe('Загрузка…')->and(__('filament::loading.error'))->toBe('Не удалось загрузить.');
});
