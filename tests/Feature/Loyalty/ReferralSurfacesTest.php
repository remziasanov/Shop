<?php

declare(strict_types=1);

use App\Enums\ReferralStatus;
use App\Enums\ReferralSuspicious;
use App\Filament\Pages\Settings\ManageLoyaltySettings;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Referrals\Pages\ListReferrals;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Models\LoyaltyReferral;
use App\Models\User;
use App\Services\Loyalty\ReferralAttribution;
use App\Services\Telegram\MiniApp\TelegramStartParamResolver;
use App\Settings\LoyaltySettings;
use App\Support\TelegramMode;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function (): void {
    Mail::fake();
    sales(['min_order_amount' => 0]);
});

it('shows the block with a code, a link, counts and nameless invitations, and the tile (LP-44)', function (): void {
    referralOn(['referral_terms' => 'Только для новых покупателей']);
    $anna = verifiedCustomer(['name' => 'Анна']);
    $friend = verifiedCustomer(['name' => 'Секретный Друг']);
    signInCustomer($this, $anna);

    $this->get(route('account'))->assertOk()->assertSee('data-referral-link', false);
    nextRequest();
    $html = $this->get(route('customer.bonuses'))->assertOk()->getContent();
    $code = (string) $anna->refresh()->referral_code;

    expect($code)->toHaveLength(8)->and($html)->toContain(route('referral', ['code' => $code]))
        ->toContain('Вы получите 300 баллов, друг — 300 баллов после его первого заказа от 1 000 ₽')
        ->toContain('Только для новых покупателей')->toContain('Зарегистрировались: 0')->toContain('navigator.share');

    invite($anna, $friend);
    friendOrder($friend);
    signInCustomer($this, $anna);
    nextRequest();
    $html = $this->get(route('customer.bonuses'))->getContent();
    expect($html)->toContain('Зарегистрировались: 1')->toContain('Ожидают: 1')->toContain('бонус ожидает')
        ->not->toContain('Секретный')->not->toContain((string) $friend->phone)->not->toContain($friend->email);
    // The code is made once.
    expect($anna->refresh()->referral_code)->toBe($code);
});

it('asks for the phone before inviting and tells the friend what to do (LP-40, LP-44)', function (): void {
    referralOn();
    $anna = verifiedCustomer(['phone_verified_at' => null]);
    signInCustomer($this, $anna);
    $this->get(route('customer.bonuses'))->assertOk()->assertSee('Подтвердите телефон, чтобы приглашать друзей')->assertDontSee('data-referral-list', false);
    expect($anna->refresh()->referral_code)->toBeNull();

    $friend = verifiedCustomer();
    invite(verifiedCustomer(), $friend);
    signInCustomer($this, $friend);
    nextRequest();
    $this->get(route('customer.bonuses'))->assertOk()->assertSee('Вас пригласили. Сделайте первый заказ от 1 000 ₽ — получите 300 баллов.');
});

it('has no block and makes no code while the function is off (LP-36)', function (): void {
    pointsOn();
    $anna = verifiedCustomer();
    signInCustomer($this, $anna);

    $this->get(route('account'))->assertOk()->assertDontSee('data-referral-link', false);
    nextRequest();
    $this->get(route('customer.bonuses'))->assertOk()->assertDontSee('data-referral', false);
    expect($anna->refresh()->referral_code)->toBeNull();
});

it('gives the same mark in the Mini App by the signed parameter (LP-37, TM-08)', function (): void {
    referralOn();
    $anna = verifiedCustomer(['referral_code' => 'ABCDEFGH']);
    $request = Request::create('https://shop.test/tg/start');
    $session = app('session.store');
    $session->put(TelegramMode::SESSION_KEY, true);
    $request->setLaravelSession($session);
    app()->instance('request', $request);

    $response = app(TelegramStartParamResolver::class)->resolve('ref_abcdefgh', $request, signed: true);

    expect($response->getTargetUrl())->toBe(route('home'))
        ->and($session->get(ReferralAttribution::COOKIE))->toStartWith($anna->id.'.')
        ->and(app(ReferralAttribution::class)->current($request))->toBe($anna->id);
});

it('saves the referral tab and says what is missing (NF-148, LP-36)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageLoyaltySettings::class)
        ->fillForm(['referral_enabled' => true, 'referral_friend_points' => 500, 'referral_suspicious' => ReferralSuspicious::Reject->value, 'referral_cookie_days' => 91])
        ->call('save')->assertHasFormErrors(['referral_cookie_days']);
    Livewire::test(ManageLoyaltySettings::class)
        ->fillForm(['referral_enabled' => true, 'referral_friend_points' => 500, 'referral_suspicious' => ReferralSuspicious::Reject->value])
        ->call('save')->assertHasNoFormErrors()
        ->assertSee('Не хватает')->assertSee('включённых бонусных баллов');
    app()->forgetScopedInstances();
    $settings = app(LoyaltySettings::class);
    expect([$settings->referral_enabled, $settings->referral_friend_points, $settings->referral_suspicious])->toBe([true, 500, ReferralSuspicious::Reject]);
});

it('lists invitations for loyalty.view and offers decisions only with loyalty.referrals (LP-45)', function (): void {
    referralOn();
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();
    $anna = verifiedCustomer(['consent_ip' => '203.0.113.7']);
    $galina = verifiedCustomer(['consent_ip' => '203.0.113.7']);
    $referral = invite($anna, $galina);

    $this->actingAs($manager);
    expect(ReferralResource::canAccess())->toBeTrue()->and(ReferralResource::getNavigationBadge())->toBe('1');
    Livewire::test(ListReferrals::class)->assertCanSeeTableRecords([$referral])
        ->assertActionHidden(TestAction::make('approve')->table($referral))
        ->assertActionHidden(TestAction::make('reject')->table($referral));
    $this->get(ReferralResource::getUrl('index'))->assertOk()->assertSee('тот же IP');
    Livewire::test(ViewCustomer::class, ['record' => $anna->getRouteKey()])->assertSee('Пригласил(а): 1');
    Livewire::test(ViewCustomer::class, ['record' => $galina->getRouteKey()])->assertSee('Приглашён покупателем');

    $this->actingAs($admin);
    app()->forgetScopedInstances();
    Livewire::test(ListReferrals::class)->callAction(TestAction::make('approve')->table($referral))->assertHasNoActionErrors();
    expect($referral->refresh()->status)->toBe(ReferralStatus::Registered);
});

it('hides the section while the function is off and was never used (LP-45, NF-148)', function (): void {
    pointsOn();
    $this->actingAs(User::factory()->admin()->create());

    expect(ReferralResource::canAccess())->toBeFalse()->and(ReferralResource::getNavigationBadge())->toBeNull();
    $this->get(ReferralResource::getUrl('index'))->assertForbidden();
    expect(LoyaltyReferral::query()->count())->toBe(0);
});
