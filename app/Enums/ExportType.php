<?php

declare(strict_types=1);

namespace App\Enums;

enum ExportType: string
{
    case Catalog = 'catalog';
    case Orders = 'orders';
    case PromoBatch = 'promo_batch';
    case CustomerOrdersXlsx = 'customer_orders_xlsx';
    case CustomerOrdersPdf = 'customer_orders_pdf';
    case PriceList = 'price_list';
    case SalesReport = 'sales_report';
    /** RV-30. */
    case Reviews = 'reviews';
    /** SJ-15. */
    case StockMovements = 'stock_movements';
    /** IV-08. */
    case Stocktake = 'stocktake';
    /** RT-23. */
    case Returns = 'returns';
    /** SG-09. */
    case SegmentCustomers = 'segment_customers';
    /** LP-33: the points operations of a period; no comments. */
    case LoyaltyTransactions = 'loyalty_transactions';
    /** GC-34: the list of certificates, never with codes. */
    case Certificates = 'certificates';
    /** GC-30: the printable certificates of a batch (codes inside; 24 hours). */
    case CertificateBatchPdf = 'certificate_batch_pdf';
    /** GC-30: the table of a batch (codes inside; 24 hours). */
    case CertificateBatchXlsx = 'certificate_batch_xlsx';
    /** IX-08 (stage 36): the order export in CommerceML. */
    case OrdersCommerceMl = 'orders_commerceml';
    /** CP-08 (stage 36): the rows of a contract price list. */
    case ContractPriceList = 'contract_price_list';

    /**
     * Exports a customer makes from the cabinet (CX-01).
     */
    public function isCustomerOrders(): bool
    {
        return $this === self::CustomerOrdersXlsx || $this === self::CustomerOrdersPdf;
    }

    /**
     * A file that holds certificate codes (GC-30): the right to reveal, 24 hours, every download audited.
     */
    public function holdsCertificateCodes(): bool
    {
        return $this === self::CertificateBatchPdf || $this === self::CertificateBatchXlsx;
    }

    public function extension(): string
    {
        return match ($this) {
            self::CustomerOrdersPdf, self::CertificateBatchPdf => 'pdf',
            self::OrdersCommerceMl => 'xml',
            default => 'xlsx',
        };
    }

    public function label(): string
    {
        return __('import.export_types.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
