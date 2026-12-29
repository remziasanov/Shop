<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Exceptions\QuickOrderFileException;
use App\Exceptions\SalesException;
use App\Http\Controllers\Controller;
use App\Http\Requests\QuickOrderFileRequest;
use App\Services\Access\ViewerContext;
use App\Services\Cart\QuickOrderLimits;
use App\Services\Cart\QuickOrderUploads;
use App\Services\Cart\QuickOrderWorkbook;
use App\Settings\B2bSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class QuickOrderController extends Controller
{
    public function show(B2bSettings $settings): View
    {
        return view('storefront.quick-order', ['fileRows' => $settings->quick_order_file_rows]);
    }

    /**
     * QO-03: the file is read at once or queued; the page shows the result.
     */
    public function upload(QuickOrderFileRequest $request, QuickOrderUploads $uploads, QuickOrderLimits $limits, ViewerContext $viewer): RedirectResponse
    {
        try {
            $viewer->assertNotPreview();
            $limits->file($request);
            $result = $uploads->accept((string) $request->file('file')?->getRealPath(), $request);
        } catch (QuickOrderFileException|SalesException $e) {
            return redirect()->route('quick-order')->withErrors(['file' => $e->getMessage()]);
        }

        if ($result['upload'] === null) {
            return redirect()->route('quick-order')->with('quick_order.rows', $result['rows']);
        }

        $request->session()->put('quick_order.upload', $result['upload']->id);

        return redirect()->route('quick-order');
    }

    public function sample(QuickOrderWorkbook $workbook): BinaryFileResponse
    {
        $path = $workbook->write([['sku' => 'ART-001', 'qty' => 2], ['sku' => 'ART-002', 'qty' => 10]]);

        return response()->download($path, 'zayavka.xlsx')->deleteFileAfterSend();
    }
}
