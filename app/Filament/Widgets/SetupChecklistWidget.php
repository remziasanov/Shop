<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\User;
use App\Services\Help\ChecklistState;
use App\Services\Help\ChecklistWriter;
use App\Services\Help\SetupChecklist;
use App\Services\Help\SetupStep;
use App\Services\Users\PermissionService;
use Filament\Widgets\Widget;

/**
 * «Запуск магазина» at the top of the dashboard (HN-02, HN-03).
 */
class SetupChecklistWidget extends Widget
{
    /** The state computed for this request, so canView() and the view do not query twice (NF-184). */
    private const MEMO = 'help.checklist_state';

    protected static bool $isLazy = false;

    protected static ?int $sort = -30;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.setup-checklist';

    public static function canView(): bool
    {
        return self::state() !== null;
    }

    public function check(string $step): void
    {
        $this->change(fn (ChecklistWriter $writer) => $writer->check($step), $step);
    }

    public function uncheck(string $step): void
    {
        $this->change(fn (ChecklistWriter $writer) => $writer->uncheck($step), $step);
    }

    public function hide(): void
    {
        $this->change(fn (ChecklistWriter $writer) => $writer->hide());
    }

    /**
     * @return array{state: ?ChecklistState, editable: bool}
     */
    protected function getViewData(): array
    {
        return ['state' => self::state(), 'editable' => self::mayEdit()];
    }

    private static function mayEdit(): bool
    {
        return app(PermissionService::class)->allowsCurrent('settings.help.update');
    }

    private static function isOwnStep(string $step): bool
    {
        $user = auth()->user();

        return $user instanceof User && in_array($step, array_map(
            fn (SetupStep $own): string => $own->key,
            app(SetupChecklist::class)->visibleSteps($user),
        ), true);
    }

    private static function state(): ?ChecklistState
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $attributes = request()->attributes;
        $key = self::MEMO.':'.$user->getKey();

        if (! $attributes->has($key)) {
            $attributes->set($key, app(SetupChecklist::class)->state($user));
        }

        return $attributes->get($key);
    }

    /**
     * @param  \Closure(ChecklistWriter): void  $change
     * @param  string|null  $step  a step being ticked or unticked: it must be one of the person's own (D-430)
     */
    private function change(\Closure $change, ?string $step = null): void
    {
        abort_unless(self::mayEdit() && ($step === null || self::isOwnStep($step)), 403);

        $change(app(ChecklistWriter::class));

        request()->attributes->remove(self::MEMO.':'.auth()->id());
    }
}
