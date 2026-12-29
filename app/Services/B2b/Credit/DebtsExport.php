<?php

declare(strict_types=1);

namespace App\Services\B2b\Credit;

use App\Models\CreditAccount;
use App\Services\Export\CustomerOrdersExporter;
use App\Services\Export\XlsxBook;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * CR-08, NF-177: the list «Задолженность» as a workbook; names are written so that they never run as formulas.
 */
final class DebtsExport
{
    /**
     * @param  Builder<CreditAccount>  $debtors  with the columns `debt` and `overdue` in kopecks
     */
    public function export(Builder $debtors, string $path): void
    {
        $book = new XlsxBook($path);

        try {
            $book->sheet(__('b2b.credit.debts.title'), [1 => 40, 2 => 16, 3 => 12, 4 => 16, 5 => 16, 6 => 16]);
            $book->header(array_map(fn (string $key): string => __('b2b.credit.'.$key), ['debts.owner', 'limit', 'term', 'used', 'available', 'overdue']));

            foreach ($debtors->limit(5000)->get() as $account) {
                $debt = (int) round((float) $account->getAttribute('debt'));
                $limit = Money::fromRubles($account->credit_limit);
                $name = $account->customer_company_id !== null ? ($account->company->name ?? '') : ($account->customer->name ?? '');
                $book->row([
                    CustomerOrdersExporter::safeText((string) $name),
                    $book->money($limit),
                    $account->term_days,
                    $book->money($debt),
                    $book->money($account->is_active ? max(0, $limit - $debt) : 0),
                    $book->money((int) round((float) $account->getAttribute('overdue'))),
                ]);
            }
        } finally {
            $book->close();
        }
    }
}
