<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Models\CustomerNotification;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Marketing\ConsentPage;
use App\Services\Stock\WaitingList;
use App\Services\Telegram\CustomerTelegramPreferences;
use App\Services\Telegram\TelegramBotSetup;
use App\Settings\TelegramSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Cabinet notifications (CA-18). Reading marks a notification as read; a notification of another customer is a 404.
 */
class NotificationController extends Controller
{
    use RendersAccountPages;

    private const PER_PAGE = 20;

    public function index(Request $request, CustomerNotificationService $service, WaitingList $backInStock): View
    {
        $customer = $this->currentCustomer($request);

        $consent = app(ConsentPage::class)->checkbox();
        $setup = app(TelegramBotSetup::class);
        $account = $customer->telegramAccount;

        return $this->page('notifications', __('account.notifications.title'), [
            'waiting' => $backInStock->rows($customer),
            // TG-07, TG-11: the Telegram block; the hint appears while the bot cannot write (new bot, never started).
            'telegram' => [
                'available' => $setup->isConnected() && app(TelegramSettings::class)->customer_notifications_enabled,
                'linked' => $account !== null,
                'username' => $account?->username,
                'needsStart' => $account !== null && $account->chat_started_at === null,
                // TN-05, TN-06: the stopped state and the event switches (only the events the shop reports).
                'stopped' => $account !== null && ! $account->notify_enabled,
                'events' => array_map(fn ($event): array => [
                    'value' => $event->value,
                    'label' => $event->customerLabel(),
                    'enabled' => app(CustomerTelegramPreferences::class)->isEnabled($customer, $event),
                ], app(CustomerTelegramPreferences::class)->switchable()),
            ],
            // SB-06: null while consent is off. The state columns come with the customer, no extra query.
            'marketing' => $consent === null ? null : [
                'consent' => $consent,
                'email' => $customer->marketing_email_at?->format('d.m.Y'),
                'telegram' => $customer->marketing_telegram_at?->format('d.m.Y'),
                'linked' => $account !== null,
            ],
            'unreadTotal' => $service->unreadCount($customer),
            'notifications' => CustomerNotification::query()
                ->where('customer_id', $customer->id)
                ->orderByDesc('id')
                ->paginate(self::PER_PAGE),
        ]);
    }

    /**
     * Marks one notification as read and goes to the page it is about (if any).
     */
    public function read(Request $request, int $notification, CustomerNotificationService $notifications): RedirectResponse
    {
        $customer = $this->currentCustomer($request);
        $row = CustomerNotification::query()->where('customer_id', $customer->id)->whereKey($notification)->first() ?? abort(404);

        $notifications->markRead($customer, $row->id);

        // Only a path of this shop is followed.
        $url = $row->url;

        return is_string($url) && str_starts_with($url, '/') && ! str_starts_with($url, '//')
            ? redirect($url)
            : redirect()->route('customer.notifications');
    }

    public function readAll(Request $request, CustomerNotificationService $notifications): RedirectResponse
    {
        $notifications->markAllRead($this->currentCustomer($request));

        return redirect()->route('customer.notifications')->with('status', __('account.notifications.all_read'));
    }
}
