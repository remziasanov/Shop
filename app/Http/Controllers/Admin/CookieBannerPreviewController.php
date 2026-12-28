<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\Settings\ManageLegalSettings;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Consent\ConsentState;
use App\Services\Users\PermissionService;
use App\Settings\LegalSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * CK-16: the saved banner in the current theme, for the person who edits it. Nothing is saved from here.
 */
final class CookieBannerPreviewController extends Controller
{
    public function __invoke(Request $request, PermissionService $permissions, LegalSettings $legal, ConsentState $state): View
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($permissions->allows($user, ManageLegalSettings::settingsPermission('view'))
            || $permissions->allows($user, ManageLegalSettings::settingsPermission('update'))), 403);

        return view('storefront.cookie-banner-preview', [
            'choice' => $state->choiceMode(),
            'text' => $state->choiceMode() ? $legal->cookie_choice_text : $legal->cookie_banner_text,
        ]);
    }
}
