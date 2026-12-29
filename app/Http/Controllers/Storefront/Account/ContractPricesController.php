<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Models\PriceListItem;
use App\Services\B2b\PriceLists\CustomerPriceList;
use App\Services\B2b\PriceLists\PriceListExporter;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * CP-09: «Ваши цены по договору» and its Excel file, also in the Mini App. A buyer without a working list has no such
 * page. The file is built on the fly from the rows of the list (at most 5000).
 */
class ContractPricesController extends Controller
{
    use RendersAccountPages;

    private const PER_PAGE = 100;

    public function show(Request $request, CustomerPriceList $cabinet): View
    {
        $list = $cabinet->current($this->currentCustomer($request));
        abort_if($list === null, 404);
        $rows = $cabinet->rows($list)->with(['product', 'variant'])->orderBy('product_id')->orderBy('variant_key')->orderBy('min_qty')->paginate(self::PER_PAGE);

        return $this->page('contract-prices', __('b2b.cabinet.title'), [
            'until' => $list->valid_until?->format('d.m.Y'),
            'rows' => $rows,
            'names' => collect($rows->items())->mapWithKeys(fn (PriceListItem $item): array => [$item->id => $cabinet->unitName($item)]),
        ]);
    }

    public function download(Request $request, CustomerPriceList $cabinet, PriceListExporter $exporter): BinaryFileResponse
    {
        $list = $cabinet->current($this->currentCustomer($request));
        abort_if($list === null, 404);
        $path = (string) tempnam(sys_get_temp_dir(), 'cp');
        $exporter->exportRows($cabinet->rows($list), $path);

        return response()->download($path, 'contract-prices.xlsx', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
    }
}
