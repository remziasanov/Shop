<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Filament\Pages\MySecurity;
use App\Listeners\TrackStaffSignIn;
use App\Livewire\Admin\PriceRecalcBanner;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Users\StaffGate;
use App\Services\Users\StaffSessions;
use App\Services\Users\StaffTwoFactor;
use App\Settings\SecuritySettings;
use Closure;
use Filament\Livewire\Notifications;
use Filament\Livewire\Sidebar;
use Filament\Livewire\Topbar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rules of the staff sign-in on every admin request (TF-08, TF-09, D-372): panel pages, their Livewire updates and
 * the admin routes outside the panel. Order: ended sessions, a «remember me» restore that is not allowed, the switch,
 * the set up secret, the unreadable secret, the mandatory second step.
 */
class EnsureStaffSecurity
{
    /** Livewire components that stay usable on the setup page (no data of the shop in any of them). */
    private const SETUP_COMPONENTS = [MySecurity::class, Notifications::class, Topbar::class, Sidebar::class, PriceRecalcBanner::class];

    public function __construct(
        private readonly StaffTwoFactor $twoFactor,
        private readonly StaffSessions $sessions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();

        if ($this->sessions->ended($session, $user)) {
            return $this->signOut($request);
        }

        $settings = app(SecuritySettings::class);

        if (! $settings->two_factor_enabled) {
            return $next($request);
        }

        $guard = Auth::guard('web');

        // TF-11: a session from a «remember me» cookie lives only while such cookies are allowed and the token is young.
        if (($session->get(TrackStaffSignIn::VIA_REMEMBER) === true || $guard->viaRemember())
            && ($settings->remember_days === 0 || $user->rememberTokenExpired($settings->remember_days))) {
            return $this->signOut($request);
        }

        if ($this->twoFactor->gate($user) !== StaffGate::SetupOnly || $this->isSetupRequest($request)) {
            return $next($request);
        }

        // A panel page goes to the setup page; a file, JSON or Livewire request is refused.
        $page = str_starts_with((string) $request->route()?->getName(), 'filament.') && ! $request->expectsJson() && ! $this->isLivewire();

        abort_unless($page, 403, __('security.setup_only'));

        return redirect()->to(MySecurity::getUrl());
    }

    private function isSetupRequest(Request $request): bool
    {
        if ($request->routeIs('filament.admin.auth.logout')) {
            return true;
        }

        if (! $request->routeIs('filament.admin.pages.my-security')) {
            return false;
        }

        if (! $this->isLivewire()) {
            return true;
        }

        // Every component of the update must be one of the setup page.
        $allowed = array_map(fn (string $class): string => app('livewire.factory')->resolveComponentName($class), self::SETUP_COMPONENTS);
        $components = app('request')->input('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            $snapshot = json_decode((string) ($component['snapshot'] ?? ''), true);

            if (! in_array($snapshot['memo']['name'] ?? null, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    private function isLivewire(): bool
    {
        return app('request')->hasHeader('X-Livewire');
    }

    /**
     * Ends the staff sign-in of this browser; a customer signed in to the same browser stays (CA-32).
     */
    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logoutCurrentDevice();

        $session = $request->session();

        if (Auth::guard('customer')->check()) {
            $session->forget([ViewerContext::PREVIEW_KEY, 'password_hash_web', StaffSessions::MARK_WEB, TrackStaffSignIn::VIA_REMEMBER]);
            $session->migrate(true);
        } else {
            $session->invalidate();
        }

        $session->regenerateToken();

        abort_if($request->expectsJson(), 401);

        return redirect()->guest(route('filament.admin.auth.login'));
    }
}
