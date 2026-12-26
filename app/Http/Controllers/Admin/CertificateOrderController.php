<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\CertificateException;
use App\Exceptions\SalesException;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Certificates\CertificatePayments;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * GC-18: «Оплатить сертификатом» of an order. A plain server page on purpose, like the other pages that take a code: it
 * never sits in the state of a Livewire component. The rights are checked by the service.
 */
final class CertificateOrderController
{
    private const NO_STORE = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private readonly CertificatePayments $payments,
        private readonly CertificateFeatures $features,
        private readonly PermissionService $permissions,
    ) {}

    public function form(Request $request, Order $order): Response
    {
        $this->authorizeOrder($request, $order);

        return $this->page($order);
    }

    public function preview(Request $request, Order $order): Response
    {
        $user = $this->authorizeOrder($request, $order);
        $input = $request->input('certificate_code');

        try {
            $quote = $this->payments->lookup($user, $order, is_string($input) ? $input : null, (string) $request->ip());
        } catch (CertificateException $e) {
            // Not a redirect: the typed code must not be flashed into the session.
            return $this->page($order, error: $e->getMessage(), status: 422);
        } catch (AuthorizationException) {
            abort(403);
        }

        $due = CertificatePayments::due($order);

        return $this->page($order, [
            'certificate_id' => $quote->certificate->id,
            'amount_value' => $quote->amount,
            'balance' => Money::format(Money::fromRubles($quote->certificate->balance)),
            'amount' => Money::format($quote->amount),
            'left' => Money::format($due - $quote->amount),
            'tail' => $quote->certificate->maskedCode(),
        ]);
    }

    public function confirm(Request $request, Order $order): Response|RedirectResponse
    {
        $user = $this->authorizeOrder($request, $order);
        $data = $request->validate(['certificate_id' => ['required', 'integer'], 'amount' => ['required', 'integer', 'min:1'], 'version' => ['required', 'integer']]);

        try {
            $this->payments->redeemByStaff($order->id, (int) $data['version'], (int) $data['certificate_id'], (int) $data['amount'], $user);
        } catch (CertificateException|SalesException $e) {
            return $this->page($order->refresh(), error: $e->getMessage(), status: 422);
        } catch (AuthorizationException) {
            abort(403);
        }

        return redirect(OrderResource::getUrl('view', ['record' => $order]));
    }

    /**
     * @param  array<string, mixed>|null  $preview
     */
    private function page(Order $order, ?array $preview = null, ?string $error = null, int $status = 200): Response
    {
        return response()->view('admin.certificates.redeem', [
            'order' => $order,
            'preview' => $preview,
            'error' => $error,
            'back' => OrderResource::getUrl('view', ['record' => $order]),
        ], $status, self::NO_STORE);
    }

    private function authorizeOrder(Request $request, Order $order): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->features->enabled(), 404);
        Gate::forUser($user)->authorize('view', $order);
        abort_unless($this->permissions->allows($user, 'gift_certificates.redeem') && $this->permissions->allows($user, 'orders.update'), 403);

        return $user;
    }
}
