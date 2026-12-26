<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Services\Certificates\CertificateCabinet;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * GC-35: «Сертификаты» of the cabinet, also in the Mini App. A customer without a bound certificate has no such page.
 */
class CertificatesController extends Controller
{
    use RendersAccountPages;

    public function __invoke(Request $request, CertificateCabinet $cabinet): View
    {
        $customer = $this->currentCustomer($request);
        $certificates = $cabinet->list($customer);
        abort_if($certificates->isEmpty(), 404);

        return $this->page('certificates', __('certificates.cabinet.title'), [
            'certificates' => $certificates,
            'operations' => $cabinet->operations($customer, $certificates),
        ]);
    }
}
