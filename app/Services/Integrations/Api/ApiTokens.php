<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\ApiAbility;
use App\Enums\AuditAction;
use App\Models\ApiToken;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\IntegrationSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * API-02, API-04, RB-08, D-399: the only writer of API tokens. The value is returned once, by {@see create()}; only its
 * SHA-256 hash is stored. Every action needs `api_tokens.manage`, and giving a token an ability (also keeping one while
 * changing the token) needs the matching right of the staff member: the check is here, not in forms.
 */
final class ApiTokens
{
    public const PREFIX = 'shp_';

    public const RANDOM_LENGTH = 40;

    public const MAX_ACTIVE = 10;

    public const MAX_IPS = 20;

    public const MAX_NAME = 100;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly IntegrationSettings $settings,
    ) {}

    /** The staff right needed to give a token this ability. */
    public static function staffPermission(ApiAbility $ability): string
    {
        return match ($ability) {
            ApiAbility::OrdersRead => 'orders.view',
            ApiAbility::OrdersContacts => 'customers.view',
            ApiAbility::StockRead, ApiAbility::PricesRead => 'products.view',
            ApiAbility::StockWrite, ApiAbility::PricesWrite => 'products.update',
        };
    }

    /**
     * The abilities this staff member may give.
     *
     * @return list<ApiAbility>
     */
    public function grantableAbilities(User $actor): array
    {
        if (! $this->permissions->allows($actor, 'api_tokens.manage')) {
            return [];
        }

        return array_values(array_filter(ApiAbility::cases(), fn (ApiAbility $ability): bool => $this->permissions->allows($actor, self::staffPermission($ability))));
    }

    /**
     * @param  array<string, mixed>  $data  name, abilities, allowed_ips, days (30, 90, 365 or 0 = no expiry; the setting
     *                                      `api_token_days` by default)
     * @return array{0: ApiToken, 1: string} the token and its value, shown once
     */
    public function create(User $actor, array $data): array
    {
        $this->authorize($actor);

        $values = [
            'name' => $this->name($data['name'] ?? null),
            'abilities' => $this->abilities($actor, $data['abilities'] ?? null, []),
            'allowed_ips' => $this->allowedIps($data['allowed_ips'] ?? null),
        ];
        $days = $this->days($data['days'] ?? $this->settings->api_token_days);
        $plain = self::PREFIX.Str::random(self::RANDOM_LENGTH);

        $token = Cache::lock('api-tokens:create', 30)->block(10, fn (): ApiToken => DB::transaction(function () use ($actor, $values, $days, $plain): ApiToken {
            if ($this->activeCount() >= self::MAX_ACTIVE) {
                $this->fail('name', 'token_limit', ['limit' => self::MAX_ACTIVE]);
            }

            $token = new ApiToken;
            $token->forceFill($values + [
                'token_prefix' => substr($plain, 0, 8),
                'token_hash' => hash('sha256', $plain),
                'expires_at' => $days === 0 ? null : now()->addDays($days),
                'created_by_user_id' => $actor->id,
            ])->save();
            $this->audit->record(AuditAction::ApiTokenCreated, $actor, $token, ['name' => $token->name, 'abilities' => $token->abilities]);

            return $token;
        }));

        return [$token, $plain];
    }

    /**
     * Name, abilities and allowed addresses; the value and the term of a token never change.
     *
     * @param  array<string, mixed>  $data  any of name, abilities, allowed_ips
     */
    public function update(User $actor, ApiToken $token, array $data): ApiToken
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $token, $data): ApiToken {
            // The row of now: what another employee changed since the form was opened is not written back (NF-178).
            $token->setRawAttributes(ApiToken::query()->whereKey($token->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);

            if ($token->revoked_at !== null) {
                $this->fail('name', 'token_revoked');
            }

            $token->forceFill([
                'name' => $this->name($data['name'] ?? $token->name),
                'abilities' => $this->abilities($actor, $data['abilities'] ?? $token->abilities, $token->abilities),
                'allowed_ips' => $this->allowedIps(array_key_exists('allowed_ips', $data) ? $data['allowed_ips'] : $token->allowed_ips),
            ])->save();
            $this->audit->record(AuditAction::ApiTokenUpdated, $actor, $token, ['name' => $token->name, 'abilities' => $token->abilities]);

            return $token;
        });
    }

    /** Works from the next request; a revoked token is never restored. */
    public function revoke(User $actor, ApiToken $token): void
    {
        $this->authorize($actor);

        DB::transaction(function () use ($actor, $token): void {
            $revoked = ApiToken::query()->whereKey($token->id)->whereNull('revoked_at')->toBase()
                ->update(['revoked_at' => now(), 'updated_at' => now()]);

            if ($revoked === 1) {
                $this->audit->record(AuditAction::ApiTokenRevoked, $actor, $token, ['name' => $token->name, 'abilities' => $token->abilities]);
            }
        });

        $token->refresh();
    }

    public function activeCount(): int
    {
        return ApiToken::query()->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->count();
    }

    private function authorize(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'api_tokens.manage')) {
            throw new AuthorizationException;
        }
    }

    private function name(mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';

        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            $this->fail('name', 'token_name', ['max' => self::MAX_NAME]);
        }

        return $name;
    }

    /**
     * NF-178: `orders.contacts` can be newly granted only once the privacy policy names the receivers; a token that
     * already holds it keeps it (the answer itself is gated when it is read).
     *
     * @param  list<string>  $held  the abilities the token has now
     * @return list<string>
     */
    private function abilities(User $actor, mixed $abilities, array $held): array
    {
        $chosen = [];

        foreach (is_array($abilities) ? $abilities : [] as $ability) {
            $case = $ability instanceof ApiAbility ? $ability : (is_string($ability) ? ApiAbility::tryFrom($ability) : null);

            if ($case === null) {
                $this->fail('abilities', 'token_abilities');
            }

            $chosen[$case->value] = $case;
        }

        if ($chosen === []) {
            $this->fail('abilities', 'token_abilities');
        }

        if (isset($chosen[ApiAbility::OrdersContacts->value]) && ! isset($chosen[ApiAbility::OrdersRead->value])) {
            $this->fail('abilities', 'token_contacts_alone');
        }

        foreach ($chosen as $ability) {
            if (! $this->permissions->allows($actor, self::staffPermission($ability))) {
                throw new AuthorizationException(__('api.errors.token_right', ['ability' => $ability->value]));
            }
        }

        if (isset($chosen[ApiAbility::OrdersContacts->value]) && ! in_array(ApiAbility::OrdersContacts->value, $held, true)
            && ! $this->settings->integrations_policy_ack) {
            $this->fail('abilities', 'token_contacts_policy');
        }

        // The order of the enum, whatever the order of the form.
        return array_values(array_map(fn (ApiAbility $a): string => $a->value, array_filter(ApiAbility::cases(), fn (ApiAbility $a): bool => isset($chosen[$a->value]))));
    }

    /**
     * Addresses and CIDR ranges, IPv4 and IPv6; null = any address.
     *
     * @return list<string>|null
     */
    private function allowedIps(mixed $ips): ?array
    {
        $list = [];

        foreach (is_array($ips) ? $ips : [] as $ip) {
            $ip = is_string($ip) ? trim($ip) : '';

            if ($ip === '') {
                continue;
            }

            [$address, $mask] = array_pad(explode('/', $ip, 2), 2, null);
            $isV6 = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

            if (filter_var($address, FILTER_VALIDATE_IP) === false
                || ($mask !== null && (preg_match('/\A\d{1,3}\z/', $mask) !== 1 || (int) $mask > ($isV6 ? 128 : 32)))) {
                $this->fail('allowed_ips', 'token_ip', ['ip' => mb_substr($ip, 0, 50)]);
            }

            $list[$ip] = $ip;
        }

        if (count($list) > self::MAX_IPS) {
            $this->fail('allowed_ips', 'token_ips_limit', ['limit' => self::MAX_IPS]);
        }

        return $list === [] ? null : array_values($list);
    }

    private function days(mixed $days): int
    {
        $days = is_numeric($days) ? (int) $days : -1;

        if (! in_array($days, [30, 90, 365, 0], true)) {
            $this->fail('days', 'token_days');
        }

        return $days;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function fail(string $field, string $key, array $params = []): never
    {
        throw ValidationException::withMessages([$field => __('api.errors.'.$key, $params)]);
    }
}
