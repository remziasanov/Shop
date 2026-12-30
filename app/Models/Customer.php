<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Customers\Companies\CompanyAccountErasure;
use App\Services\Customers\CustomerAuthService;
use Carbon\CarbonInterface;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Storefront customer (CA-02, 17.5): a separate table and the `customer` guard, never mixed with the staff `users`
 * (D-071). It does not implement the Filament user contract, so it cannot enter the admin panel.
 *
 * Only the profile fields are mass assignable. The group, e-mail, verification, block and deletion fields are
 * written by {@see CustomerAuthService} and the admin services with forceFill().
 *
 * @property int $id
 * @property string $uuid
 * @property int $customer_group_id
 * @property int|null $last_pickup_point_id
 * @property string $name
 * @property string $email
 * @property CarbonInterface|null $email_verified_at
 * @property string|null $phone
 * @property string $password
 * @property int $auth_version
 * @property bool $is_blocked
 * @property string|null $blocked_reason
 * @property CarbonInterface|null $consent_at
 * @property string|null $consent_ip
 * @property CarbonInterface|null $last_login_at
 * @property CarbonInterface|null $deletion_requested_at
 * @property CarbonInterface|null $anonymized_at
 * @property CarbonInterface|null $phone_verified_at PV-08: the phone number was verified (call or SMS code, Telegram)
 * @property list<string>|null $telegram_notify_events TN-05: the switched-off Telegram events (null = all on)
 * @property bool|null $review_requests RV-27: «Напоминать оценить покупку»; null = not chosen
 * @property CarbonInterface|null $marketing_email_at SB-03: consent to advertising e-mail; written by ConsentService only
 * @property CarbonInterface|null $marketing_telegram_at
 * @property CarbonInterface|null $marketing_email_failed_at SB-12: the address refuses advertising mail
 * @property int $marketing_email_failures
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property string|null $referral_code LP-38
 * @property int|null $price_list_id CP-02: the personal contract price list
 * @property int|null $active_company_id CO-05: «buying as»
 * @property bool $in_companies NF-176: has a membership other than the own single company
 * @property bool $loyalty_notices LP-26
 */
#[Fillable(['name', 'phone'])]
#[Hidden(['password', 'remember_token', 'blocked_reason'])]
class Customer extends Authenticatable
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (Customer $customer): void {
            if (empty($customer->uuid)) {
                $customer->uuid = (string) Str::uuid();
            }
        });

        // NF-179, CO-10: companies do not cascade with their creator; another manager takes over or the company closes.
        static::deleting(function (Customer $customer): void {
            app(CompanyAccountErasure::class)->erase($customer->id, $customer->email);
        });
    }

    /**
     * NF-179, CO-10: the hand-over of the companies and the removal of the row are one unit. A failed removal leaves no
     * account with a company already closed, and a deadlock repeats the whole unit.
     */
    public function delete(): ?bool
    {
        $erasure = app(CompanyAccountErasure::class);
        $cartIds = $erasure->cartIds([(int) $this->getKey()]);

        return DB::transaction(function () use ($erasure, $cartIds): ?bool {
            // NF-180: carts before companies; the cascade would reach them only after the companies are locked.
            $erasure->lockCarts($cartIds);

            return parent::delete();
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'loyalty_notices' => 'boolean',
            'price_list_id' => 'integer',
            'active_company_id' => 'integer',
            'in_companies' => 'boolean',
            'customer_group_id' => 'integer',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'auth_version' => 'integer',
            'telegram_notify_events' => 'array',
            'is_blocked' => 'boolean',
            'consent_at' => 'datetime',
            'last_login_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'anonymized_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'review_requests' => 'boolean',
            'marketing_email_at' => 'datetime',
            'marketing_telegram_at' => 'datetime',
            'marketing_email_failed_at' => 'datetime',
            'marketing_email_failures' => 'integer',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return BelongsTo<CustomerGroup, $this>
     */
    /**
     * The group that rules the customer's prices and rights (CG-16): a deactivated or missing group means «Розница».
     */
    public function effectiveGroup(): CustomerGroup
    {
        /** @var CustomerGroup|null $group */
        $group = $this->group;

        return $group !== null && $group->is_active ? $group : CustomerGroup::retail();
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class, 'customer_group_id');
    }

    /**
     * @return HasOne<TelegramAccount, $this>
     */
    public function telegramAccount(): HasOne
    {
        return $this->hasOne(TelegramAccount::class);
    }

    /**
     * @return HasMany<CustomerAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class)->orderByDesc('is_default')->orderBy('id');
    }

    /**
     * The company this customer is the main manager of (CA-10): the first one that is not archived.
     *
     * @return HasOne<CustomerCompany, $this>
     */
    public function company(): HasOne
    {
        return $this->hasOne(CustomerCompany::class)->whereNull('archived_at')->orderBy('id');
    }

    /**
     * @return HasMany<CustomerNotification, $this>
     */
    public function notifications(): HasMany
    {
        return $this->hasMany(CustomerNotification::class)->orderByDesc('id');
    }

    /**
     * Favorites (WL-02).
     *
     * @return HasMany<WishlistItem, $this>
     */
    public function wishlistItems(): HasMany
    {
        return $this->hasMany(WishlistItem::class);
    }

    /**
     * @return HasMany<StockSubscription, $this>
     */
    public function stockSubscriptions(): HasMany
    {
        return $this->hasMany(StockSubscription::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * RV-31.
     *
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * SB-05.
     *
     * @return HasMany<MarketingConsent, $this>
     */
    public function marketingConsents(): HasMany
    {
        return $this->hasMany(MarketingConsent::class)->orderByDesc('id');
    }

    /**
     * ML-11.
     *
     * @return HasMany<MarketingMessage, $this>
     */
    public function marketingMessages(): HasMany
    {
        return $this->hasMany(MarketingMessage::class)->orderByDesc('id');
    }

    /**
     * The order figures (SG-04).
     *
     * @return HasOne<CustomerStat, $this>
     */
    public function stat(): HasOne
    {
        return $this->hasOne(CustomerStat::class);
    }

    /**
     * @return HasMany<WholesaleApplication, $this>
     */
    public function wholesaleApplications(): HasMany
    {
        return $this->hasMany(WholesaleApplication::class)->orderByDesc('id');
    }

    public function hasVerifiedEmail(): bool
    {
        return $this->email_verified_at !== null;
    }

    /**
     * The only gate to the cabinet and to orders under the account (CA-03): confirmed, not blocked, not anonymized.
     */
    public function canSignIn(): bool
    {
        return $this->hasVerifiedEmail() && ! $this->is_blocked && $this->anonymized_at === null;
    }

    /**
     * CA-31: ends every other session of the customer (the stored version no longer matches) and the «remember me»
     * cookies. Atomic; the caller updates the current session with the new value if it stays signed in.
     */
    public function bumpAuthVersion(): void
    {
        $this->increment('auth_version');
        $this->forceFill(['remember_token' => Str::random(60)])->save();
    }

    /**
     * LP-02: the points account.
     *
     * @return HasOne<LoyaltyAccount, $this>
     */
    public function loyaltyAccount(): HasOne
    {
        return $this->hasOne(LoyaltyAccount::class);
    }

    /**
     * @return HasMany<LoyaltyLot, $this>
     */
    public function loyaltyLots(): HasMany
    {
        return $this->hasMany(LoyaltyLot::class);
    }

    /**
     * @return HasMany<LoyaltyTransaction, $this>
     */
    public function loyaltyTransactions(): HasMany
    {
        return $this->hasMany(LoyaltyTransaction::class);
    }

    /**
     * Named certificates (GC-07).
     *
     * @return HasMany<GiftCertificate, $this>
     */
    public function giftCertificates(): HasMany
    {
        return $this->hasMany(GiftCertificate::class);
    }

    /**
     * CO-02: the memberships in companies.
     *
     * @return HasMany<CompanyMember, $this>
     */
    public function companyMemberships(): HasMany
    {
        return $this->hasMany(CompanyMember::class);
    }

    /**
     * CP-02.
     *
     * @return BelongsTo<PriceList, $this>
     */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    /**
     * CO-05.
     *
     * @return BelongsTo<CustomerCompany, $this>
     */
    public function activeCompany(): BelongsTo
    {
        return $this->belongsTo(CustomerCompany::class, 'active_company_id');
    }

    /**
     * AR-02: never shown to the customer.
     *
     * @return BelongsToMany<Tag, $this, CustomerTag, 'pivot'>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'customer_tag')->using(CustomerTag::class)->orderBy('tags.position')->orderBy('tags.id');
    }
}
