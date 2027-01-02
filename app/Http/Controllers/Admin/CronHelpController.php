<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\HelpCenter;
use App\Models\User;
use App\Services\Help\HelpArticles;
use App\Services\Help\HelpCronLines;
use App\Services\Users\PermissionService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * Cron setup instructions (AD-11): the two lines to add in the hosting panel. While the help is on, the instructions
 * are its article «cron» (HN-15), and this address redirects to it; the lines come from HelpCronLines in both.
 */
final class CronHelpController
{
    public function __invoke(PermissionService $permissions, HelpArticles $articles): View|RedirectResponse
    {
        // Linked from the dashboard warning (dashboard.view) and from the system status page (system.view).
        $user = auth()->user();
        abort_unless($user instanceof User && $permissions->allowsAny($user, 'dashboard.view', 'system.view'), 403);

        if ($articles->enabled()) {
            return redirect()->to(HelpCenter::getUrl(['article' => 'cron']));
        }

        return view('admin.help.cron', [
            'scheduler' => HelpCronLines::scheduler(),
            'queue' => HelpCronLines::queue(),
            'panelUrl' => url((string) config('shop.admin_path')),
        ]);
    }
}
