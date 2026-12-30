<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use App\Services\Customers\Companies\CompanyAccountErasure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * CO-10: the orders of a closed company, the ones other members placed too, keep their totals but not the requisites:
 * the company part of the payer snapshot becomes the anonymized one. One short statement per chunk; `version` grows, so
 * an edit form opened before cannot write the old requisites back (OE-08). Repeating it changes nothing.
 */
class AnonymizeCompanyPayers implements ShouldQueue
{
    use Queueable;

    public const CHUNK = 200;

    private const SECONDS = 25;

    public int $tries = 5;

    public int $timeout = 40;

    public function __construct(public readonly int $companyId, public readonly int $afterId = 0) {}

    public function handle(): void
    {
        $blank = CompanyAccountErasure::blankRequisites();
        $deadline = microtime(true) + self::SECONDS;
        $lastId = $this->afterId;

        do {
            /** @var Collection<int, Order> $orders */
            $orders = Order::withTrashed()->where('customer_company_id', $this->companyId)->whereNotNull('payer_snapshot')
                ->where('id', '>', $lastId)->orderBy('id')->limit(self::CHUNK)->get(['id', 'payer_snapshot']);
            $byValue = [];

            foreach ($orders as $order) {
                $lastId = $order->id;
                $snapshot = $order->payer_snapshot;

                // The order of the keys does not matter: MySQL reorders the keys of a JSON column.
                if (is_array($snapshot) && is_array($snapshot['company'] ?? null) && $snapshot['company'] != $blank) {
                    $byValue[json_encode([...$snapshot, 'company' => $blank], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)][] = $order->id;
                }
            }

            foreach ($byValue as $value => $ids) {
                Order::withTrashed()->whereKey($ids)->update(['payer_snapshot' => $value, 'version' => DB::raw('version + 1')]);
            }

            if ($orders->count() === self::CHUNK && microtime(true) >= $deadline) {
                self::dispatch($this->companyId, $lastId);

                return;
            }
        } while ($orders->count() === self::CHUNK);
    }

    /** The message of the exception is left out: it may quote the requisites. `shop:cleanup` queues the job again. */
    public function failed(Throwable $e): void
    {
        Log::warning('Payer requisites of a closed company were not anonymized', [
            'company' => $this->companyId,
            'exception' => $e::class,
        ]);
    }
}
