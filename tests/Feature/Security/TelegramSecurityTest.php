<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/security.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';
require_once __DIR__.'/../../Support/telegram_staff.php';

use App\Enums\StaffTwoFactorScope;
use App\Models\Order;
use App\Models\User;
use App\Services\Telegram\MiniApp\StaffSessionService;
use App\Services\Users\StaffSessions;
use App\Support\TelegramMode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->withoutVite();
    staffBot();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    securitySettings(['two_factor_enabled' => true, 'two_factor_required_for' => StaffTwoFactorScope::Everyone]);
});

/** An open «Рабочее место» session of this staff member. */
function workplaceSession(User $user): void
{
    Auth::guard(StaffSessionService::GUARD)->login($user);
    session()->put([TelegramMode::SESSION_KEY => true, TelegramMode::USER_KEY => 555, TelegramMode::STAFF_KEY => true, TelegramMode::STAFF_AT_KEY => time()]);
}

it('closes «Рабочее место» when the term is over, starting the term itself (TF-13)', function () {
    [$user] = linkedStaff();
    workplaceSession($user);
    $service = app(StaffSessionService::class);

    expect($service->valid(session()->driver()))->not->toBeNull()
        ->and($user->refresh()->two_factor_grace_started_at)->not->toBeNull();

    $this->travel(8)->days();
    session()->put(TelegramMode::STAFF_AT_KEY, time());
    Auth::guard(StaffSessionService::GUARD)->setUser($user->refresh());

    expect($service->valid(session()->driver()))->toBeNull();
    $this->get(route('tg.staff.home'))->assertForbidden()->assertSee(__('security.telegram.setup_required'));
});

it('never opens the admin with the Telegram sign-in (TF-13)', function () {
    [$user] = linkedStaff();
    giveSecondStep($user);
    workplaceSession($user);

    $this->get('/admin')->assertRedirect(route('filament.admin.auth.login'));
});

it('refuses the chat buttons after the term and keeps them for a configured member (TF-13)', function () {
    [$user] = linkedStaff();
    $order = Order::factory()->create();
    securitySettings(['two_factor_grace_days' => 0]);
    fakeTelegramSend();

    telegramWebhook(pressStaffButton(1, 'o:cf:'.$order->id.':'.$order->version))
        ->assertOk()->assertSee(json_encode(__('security.telegram.setup_required')), false);

    giveSecondStep($user);
    telegramWebhook(pressStaffButton(2, 'o:cf:'.$order->id.':'.$order->version))
        ->assertOk()->assertDontSee(json_encode(__('security.telegram.setup_required')), false);
});

it('ends «Рабочее место» with «Завершить все сеансы» (LJ-13)', function () {
    securitySettings(['two_factor_enabled' => false]);
    [$user] = linkedStaff();
    workplaceSession($user);
    $service = app(StaffSessionService::class);
    expect($service->valid(session()->driver()))->not->toBeNull();

    app(StaffSessions::class)->end($user->refresh());
    Auth::guard(StaffSessionService::GUARD)->setUser($user->refresh());

    expect($service->valid(session()->driver()))->toBeNull();
});
