<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateTransaction;
use App\Services\Certificates\CertificateLookup;
use App\Services\Certificates\CertificateService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * GC-17: the balance page. The code is posted, never put into an address or the session, and is not echoed back; the
 * attempts share the counters of the checkout (GC-11).
 */
class GiftCardController extends Controller
{
    private const OPERATIONS = 10;

    public function show(): Response
    {
        return $this->page(null);
    }

    public function check(Request $request, CertificateService $certificates): Response
    {
        $input = $request->input('certificate_code');
        $customer = Auth::guard('customer')->user();

        $lookup = $certificates->findGuarded(
            is_string($input) ? $input : null,
            $customer instanceof Customer ? $customer : null,
            (string) $request->ip(),
            $request->session()->getId(),
        );

        return $this->page($lookup);
    }

    private function page(?CertificateLookup $lookup): Response
    {
        $certificate = $lookup?->certificate;

        return response()->view('storefront.gift-card', [
            'lookup' => $lookup,
            'certificate' => $certificate,
            'operations' => $certificate instanceof GiftCertificate
                ? GiftCertificateTransaction::query()->where('gift_certificate_id', $certificate->id)->orderByDesc('id')->limit(self::OPERATIONS)->get()
                : collect(),
        ])->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'no-store, private');
    }
}
