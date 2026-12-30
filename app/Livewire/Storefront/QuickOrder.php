<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Enums\QuickOrderLineStatus;
use App\Enums\QuickOrderUploadStatus;
use App\Exceptions\SalesException;
use App\Livewire\Storefront\Concerns\RequiresOpenShop;
use App\Services\Cart\QuickOrderAccess;
use App\Services\Cart\QuickOrderAdder;
use App\Services\Cart\QuickOrderLimits;
use App\Services\Cart\QuickOrderParser;
use App\Services\Cart\QuickOrderPreview;
use App\Services\Cart\QuickOrderResolver;
use App\Services\Cart\QuickOrderSuggestions;
use App\Services\Cart\QuickOrderUploads;
use App\Services\Cart\QuickOrderWorkbook;
use App\Settings\B2bSettings;
use App\Support\Money;
use App\Support\QtyLimit;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * QO-02…QO-07: the list, the preview and «Добавить в корзину». The state holds only the typed articles and quantities;
 * found, prices and availability are decided on the server on every render.
 *
 * @phpstan-import-type Row from QuickOrderParser
 */
class QuickOrder extends Component
{
    use RequiresOpenShop;

    /** Lines of one tab shown at once. */
    public const PAGE = 100;

    public string $list = '';

    /** @var list<Row> */
    #[Locked]
    public array $rows = [];

    /** Empty: the first tab that has lines. */
    #[Locked]
    public string $tab = '';

    #[Locked]
    public int $shown = self::PAGE;

    public string $lookup = '';

    public string $lookupQty = '';

    /** @var list<array{sku: string, name: string}> */
    #[Locked]
    public array $suggestions = [];

    #[Locked]
    public ?int $uploadId = null;

    #[Locked]
    public int $uploadDone = 0;

    #[Locked]
    public int $uploadTotal = 0;

    #[Locked]
    public bool $adding = false;

    #[Locked]
    public int $step = 0;

    #[Locked]
    public int $added = 0;

    #[Locked]
    public int $toAdd = 0;

    #[Locked]
    public ?string $notice = null;

    public function boot(QuickOrderAccess $access): void
    {
        abort_unless($access->allowed(), 404);
    }

    public function mount(): void
    {
        $rows = session('quick_order.rows');
        $this->rows = is_array($rows) ? array_values($rows) : [];
        $upload = session('quick_order.upload');
        $this->uploadId = is_int($upload) ? $upload : null;

        if ($this->uploadId !== null) {
            $this->checkUpload(app(QuickOrderUploads::class));
        }
    }

    public function parse(QuickOrderParser $parser, QuickOrderLimits $limits, B2bSettings $settings): void
    {
        if ($this->adding) {
            return;
        }

        $this->resetErrorBag();
        $limits->parse(request());

        $count = $parser->lineCount($this->list);
        $error = match (true) {
            $count === 0 => __('b2b.quick.errors.empty'),
            $count > $settings->quick_order_max_lines => __('b2b.quick.errors.too_many_lines', ['count' => $settings->quick_order_max_lines]),
            default => null,
        };

        if ($error !== null) {
            $this->addError('list', $error);
            $this->dispatch('quick-order-invalid');

            return;
        }

        $this->show($parser->text($this->list));
    }

    public function checkUpload(QuickOrderUploads $uploads): void
    {
        if ($this->uploadId === null) {
            return;
        }

        $upload = $uploads->find($this->uploadId, request());

        if ($upload !== null && in_array($upload->status, [QuickOrderUploadStatus::Pending, QuickOrderUploadStatus::Processing], true)) {
            $this->uploadDone = $upload->rows_done;
            $this->uploadTotal = $upload->rows_total;

            return;
        }

        $this->uploadId = null;
        session()->forget('quick_order.upload');

        if ($upload?->status === QuickOrderUploadStatus::Done) {
            $this->show($uploads->rowsOf($upload));
        } else {
            $this->addError('upload', __('b2b.quick.errors.upload_failed'));
        }
    }

    public function setTab(string $tab): void
    {
        $this->tab = QuickOrderLineStatus::tryFrom($tab) === null ? $this->tab : $tab;
        $this->shown = self::PAGE;
    }

    public function showMore(): void
    {
        $this->shown += self::PAGE;
    }

    /** The customer's own correction of a quantity. */
    public function setQty(int $index, mixed $value): void
    {
        if (! isset($this->rows[$index]) || $this->adding || ! is_scalar($value) || preg_match('/^\d{1,6}$/', trim((string) $value)) !== 1) {
            return;
        }

        $this->rows[$index] = ['qty' => QtyLimit::clamp((int) $value), 'bad' => false, 'all' => false, 'error' => null] + $this->rows[$index];
    }

    /** QO-04: «Взять сколько есть». */
    public function takeAll(int $index): void
    {
        if (isset($this->rows[$index]) && ! $this->adding) {
            $this->rows[$index] = ['all' => true, 'error' => null] + $this->rows[$index];
        }
    }

    public function add(QuickOrderResolver $resolver): void
    {
        if ($this->adding) {
            return;
        }

        $this->resetErrorBag();
        $this->notice = null;
        $ready = count($resolver->resolve($this->rows, request())->of(QuickOrderLineStatus::Ready));

        if ($ready === 0) {
            return;
        }

        $this->adding = true;
        $this->added = 0;
        $this->toAdd = $ready;
        $this->step++;
    }

    /** One batch of 50; the view asks for the next while {@see $adding}. */
    public function addStep(QuickOrderAdder $adder): void
    {
        if (! $this->adding) {
            return;
        }

        try {
            $result = $adder->step($this->rows, request());
        } catch (SalesException $e) {
            $this->adding = false;
            $this->addError('cart', $e->getMessage());

            return;
        }

        $this->rows = $result['rows'];
        $this->added += $result['added'];
        $this->step++;

        if ($result['added'] > 0) {
            $this->dispatch('cart-updated');
        }

        if ($result['units'] !== []) {
            $this->dispatch('shop-ec', payload: ['action' => 'add', 'products' => $result['units']]);
        }

        if (! $result['more']) {
            $this->adding = false;
            $this->notice = trans_choice('b2b.quick.added', $this->added, ['count' => $this->added]);
            $this->tab = '';
            $this->shown = self::PAGE;
            $this->dispatch('cart-toast', message: (string) $this->notice);
            $this->dispatch('quick-order-parsed');
        }
    }

    public function updatedLookup(QuickOrderSuggestions $suggestions, QuickOrderLimits $limits): void
    {
        $this->lookup = mb_substr($this->lookup, 0, QuickOrderParser::MAX_SKU);
        $this->suggestions = trim($this->lookup) !== '' && $limits->allowsSuggestion(request()) ? $suggestions->for($this->lookup) : [];
    }

    /** Puts a chosen hint (or what was typed) into the list. */
    public function appendLine(QuickOrderParser $parser, ?int $choice = null): void
    {
        $sku = trim($choice === null ? $this->lookup : ($this->suggestions[$choice]['sku'] ?? ''));

        if ($sku === '') {
            return;
        }

        $qty = preg_match('/^\d{1,6}$/', trim($this->lookupQty)) === 1 ? ' '.QtyLimit::clamp((int) $this->lookupQty) : '';
        $this->list = ltrim(rtrim($this->list)."\n".str_replace(["\r", "\n"], ' ', $sku).$qty);
        $this->reset('lookup', 'lookupQty', 'suggestions');
    }

    public function downloadNotFound(QuickOrderResolver $resolver, QuickOrderWorkbook $workbook): ?BinaryFileResponse
    {
        $rows = [];

        foreach ($resolver->resolve($this->rows, request())->of(QuickOrderLineStatus::NotFound) as $line) {
            $rows[] = ['sku' => $line->sku, 'qty' => $line->requested];
        }

        return $rows === [] ? null : response()->download($workbook->write($rows), 'ne-naydeno.xlsx')->deleteFileAfterSend();
    }

    /**
     * @param  list<Row>  $rows
     */
    private function show(array $rows): void
    {
        $this->rows = $rows;
        $this->tab = '';
        $this->shown = self::PAGE;
        $this->notice = null;
        $this->dispatch('quick-order-parsed');
    }

    public function render(QuickOrderResolver $resolver, B2bSettings $settings): View
    {
        $preview = $this->rows === [] ? null : $resolver->resolve($this->rows, request());

        $counts = $this->counts($preview);
        $tab = $this->tab !== '' ? $this->tab : (array_key_first(array_filter($counts)) ?? QuickOrderLineStatus::Ready->value);

        return view('livewire.storefront.quick-order', [
            'preview' => $preview,
            'activeTab' => $tab,
            'lines' => $preview === null ? [] : array_slice($preview->of(QuickOrderLineStatus::from($tab)), 0, $this->shown),
            'counts' => $counts,
            'maxLines' => $settings->quick_order_max_lines,
            'total' => Money::format($preview?->total() ?? 0),
        ]);
    }

    /**
     * @return array<string, int> by the value of the status
     */
    private function counts(?QuickOrderPreview $preview): array
    {
        $counts = [];

        foreach (QuickOrderLineStatus::cases() as $status) {
            $counts[$status->value] = $preview === null ? 0 : count($preview->of($status));
        }

        return $counts;
    }
}
