<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\CookieBannerMode;
use Spatie\LaravelSettings\Settings;

class LegalSettings extends Settings
{
    /** Seller details (name, INN/OGRN, address). */
    public ?string $seller_details;

    public string $consent_text;

    public bool $cookie_banner_enabled;

    public string $cookie_banner_text;

    /** Page id of the privacy policy (pages arrive in stage 5). */
    public ?int $privacy_page_id;

    /** Page id of the personal data consent. */
    public ?int $consent_page_id;

    /** CX-11: seller bank requisites; with the bank, BIK and account filled the PDF document is an invoice. */
    public ?string $bank_name;

    public ?string $bik;

    /** Settlement account (р/с). */
    public ?string $account;

    /** Correspondent account (к/с). */
    public ?string $corr_account;

    /** CX-11: the VAT line of the document, «Без НДС» by default; empty = no line. */
    public ?string $vat_note;

    /** Footnote of the PDF document. */
    public ?string $invoice_footer;

    /** Private disk path of the signature/stamp image of the PDF document (optional). */
    public ?string $signature_image;

    /**
     * CX-10: bank requisites needed for «Счёт на оплату» are filled (the corr. account is optional).
     */
    public function hasBankRequisites(): bool
    {
        return filled($this->bank_name) && filled($this->bik) && filled($this->account);
    }

    // CK-01: the mode of the cookie banner.
    public CookieBannerMode $cookie_mode;

    public string $cookie_choice_text;

    public string $cookie_necessary_text;

    public string $cookie_analytics_text;

    public string $cookie_marketing_text;

    public int $cookie_choice_days;

    /** @var list<string> CK-10: cookies of counters removed when the visitor refuses. */
    public array $cookie_cleanup_names;

    public bool $cookie_journal_enabled;

    public bool $cookie_journal_seen;

    public int $cookie_journal_days;

    public static function group(): string
    {
        return 'legal';
    }
}
