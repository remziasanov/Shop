<?php

declare(strict_types=1);

namespace App\Filament\Resources\StaffSignIns\Pages;

use App\Enums\AuditAction;
use App\Enums\StaffSignInResult;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\StaffSignIns\StaffSignInResource;
use App\Jobs\TrimSignInAddresses;
use App\Models\StaffSignIn;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListStaffSignIns extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = StaffSignInResource::class;

    public static function helpPageId(): string
    {
        return 'list_staff_sign_ins';
    }

    /**
     * LJ-06: the summary of the last 24 hours.
     */
    public function getSubheading(): string
    {
        $since = now()->subDay();
        $count = fn (StaffSignInResult $result): int => StaffSignIn::query()->where('created_at', '>=', $since)->where('result', $result->value)->count();

        return __('security.journal.summary', [
            'failed' => $count(StaffSignInResult::Failed),
            'locked' => $count(StaffSignInResult::Locked),
            'new' => StaffSignIn::query()->where('created_at', '>=', $since)->where('new_device', true)->count(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('trimAddresses')
                ->label(__('security.journal.trim'))
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(__('security.journal.trim_hint'))
                ->visible(fn (): bool => app(PermissionService::class)->allowsCurrent('staff_sign_ins.manage'))
                ->action(function (): void {
                    abort_unless(app(PermissionService::class)->allowsCurrent('staff_sign_ins.manage'), 403);
                    TrimSignInAddresses::dispatch();
                    app(AuditLogger::class)->record(AuditAction::SignInIpsTrimmed);
                    Notification::make()->success()->title(__('security.journal.trim_started'))->send();
                }),
        ];
    }
}
