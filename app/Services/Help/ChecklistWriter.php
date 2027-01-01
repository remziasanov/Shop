<?php

declare(strict_types=1);

namespace App\Services\Help;

use App\Enums\AuditAction;
use App\Services\Users\AuditLogger;
use App\Settings\HelpSettings;
use InvalidArgumentException;

/**
 * Changes of the checklist marks (HN-03): saved in the shared `help` settings and written to the admin journal.
 * The caller checks `settings.help.update`.
 */
final class ChecklistWriter
{
    public function __construct(
        private readonly SetupChecklist $checklist,
        private readonly AuditLogger $audit,
    ) {}

    public function check(string $step): void
    {
        $this->assertManual($step);
        $this->setChecked([...app(HelpSettings::class)->checklist_checked, $step], ['checked' => $step]);
    }

    public function uncheck(string $step): void
    {
        $this->assertManual($step);
        $this->setChecked(array_diff(app(HelpSettings::class)->checklist_checked, [$step]), ['unchecked' => $step]);
    }

    public function uncheckAll(): void
    {
        $this->setChecked([], ['unchecked' => 'all']);
    }

    public function hide(): void
    {
        $this->setHidden(true);
    }

    public function show(): void
    {
        $this->setHidden(false);
    }

    /**
     * @param  array<int, string>  $steps
     * @param  array<string, string>  $data
     */
    private function setChecked(array $steps, array $data): void
    {
        $settings = app(HelpSettings::class);
        $steps = array_values(array_unique($steps));

        if ($steps === $settings->checklist_checked) {
            return;
        }

        $settings->checklist_checked = $steps;
        $settings->save();
        $this->audit->record(AuditAction::HelpSettingsChanged, data: ['fields' => ['checklist_checked'], ...$data]);
    }

    private function setHidden(bool $hidden): void
    {
        $settings = app(HelpSettings::class);

        if ($settings->checklist_hidden === $hidden) {
            return;
        }

        $settings->checklist_hidden = $hidden;
        $settings->save();
        $this->audit->record(AuditAction::HelpSettingsChanged, data: ['fields' => ['checklist_hidden']]);
    }

    private function assertManual(string $step): void
    {
        if (! in_array($step, $this->checklist->manualKeys(), true)) {
            throw new InvalidArgumentException('Not a manual checklist step: '.$step);
        }
    }
}
