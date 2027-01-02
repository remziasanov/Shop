<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftCertificates\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\GiftCertificateBatches\GiftCertificateBatchResource;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Filament\Resources\GiftCertificates\Support\CertificateActions;
use App\Models\GiftCertificate;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListGiftCertificates extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = GiftCertificateResource::class;

    public static function helpPageId(): string
    {
        return 'list_gift_certificates';
    }

    /**
     * GC-28: the liabilities (active and blocked certificates) and what of them ends within 30 days (one query).
     */
    public function getSubheading(): ?string
    {
        $soon = now()->addDays(30)->toDateTimeString();
        $now = now()->toDateTimeString();

        $row = GiftCertificate::query()
            ->owed()
            ->toBase()
            ->selectRaw('count(*) as total, coalesce(sum(balance), 0) as money')
            ->selectRaw('coalesce(sum(case when expires_at >= ? and expires_at <= ? then 1 else 0 end), 0) as soon_total', [$now, $soon])
            ->selectRaw('coalesce(sum(case when expires_at >= ? and expires_at <= ? then balance else 0 end), 0) as soon_money', [$now, $soon])
            ->first();

        return __('certificates.summary', [
            'count' => (int) $row->total,
            'money' => Money::format(Money::fromRubles((string) $row->money)),
            'soon' => (int) $row->soon_total,
            'soon_money' => Money::format(Money::fromRubles((string) $row->soon_money)),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            CertificateActions::issue(),
            CertificateActions::issueBatch(),
            CertificateActions::findByCode(),
            CertificateActions::exportList(),
            Action::make('batches')->label(__('certificates.batches'))->color('gray')->url(GiftCertificateBatchResource::getUrl('index')),
        ];
    }
}
