<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

use App\Enums\CarrierCheckResult;
use App\Enums\CarrierCode;
use App\Exceptions\CarrierUnsupported;
use App\Services\Delivery\Carriers\Data\CarrierConfig;
use App\Settings\DeliverySettings;
use Closure;

/**
 * DL-01, DL-02: the registry of drivers and the state of every service. Code outside this namespace reaches the services
 * only through it. A service acts only when its driver exists here, its switch is on, its required keys are filled and
 * the last «Проверить подключение» succeeded with exactly these keys (DL-04, DL-05). The global switch and the weights
 * are checked by `DeliveryFeatures`.
 *
 * A real driver is added to {@see DRIVERS}; the four real services have none yet.
 */
final class CarrierManager
{
    /** @var array<string, class-string<CarrierDriver>> */
    private const DRIVERS = [
        'fake' => FakeCarrierDriver::class,
    ];

    /** @var array<string, Closure(): CarrierDriver> */
    private array $extensions = [];

    /** @var array<string, CarrierDriver> */
    private array $drivers = [];

    /**
     * Replaces or adds a driver (tests).
     *
     * @param  Closure(): CarrierDriver  $factory
     */
    public function extend(CarrierCode $code, Closure $factory): void
    {
        $this->extensions[$code->value] = $factory;
        unset($this->drivers[$code->value]);
    }

    /** A driver exists and may be created in this environment (DL-15: the test service never on a real shop). */
    public function implemented(CarrierCode $code): bool
    {
        if ($code === CarrierCode::Fake && ! app()->environment(['local', 'testing'])) {
            return false;
        }

        return isset($this->extensions[$code->value]) || isset(self::DRIVERS[$code->value]);
    }

    /** Whether there is anything to switch on at all: no real service has a driver yet, and `fake` is for tests. */
    public function hasDrivers(): bool
    {
        foreach (CarrierCode::cases() as $code) {
            if ($this->implemented($code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The services the settings page lists: every real one and the test service where it exists.
     *
     * @return list<CarrierCode>
     */
    public function listed(): array
    {
        $codes = [];

        foreach (CarrierCode::cases() as $code) {
            if ($code !== CarrierCode::Fake || $this->implemented($code)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public function driver(CarrierCode $code): CarrierDriver
    {
        if (! $this->implemented($code)) {
            throw new CarrierUnsupported('No driver for '.$code->value);
        }

        return $this->drivers[$code->value] ??= isset($this->extensions[$code->value])
            ? ($this->extensions[$code->value])()
            : app(self::DRIVERS[$code->value]);
    }

    public function config(CarrierCode $code): CarrierConfig
    {
        /** @var array<string, mixed> $row */
        $row = app(DeliverySettings::class)->{$code->setting('config')};

        return CarrierConfig::fromArray($row);
    }

    /** @return array<string, string> */
    public function secrets(CarrierCode $code): array
    {
        /** @var array<string, mixed>|null $secrets */
        $secrets = app(DeliverySettings::class)->{$code->setting('secrets')};

        return array_filter($secrets ?? [], fn (mixed $value): bool => is_string($value) && $value !== '');
    }

    /** Every required key of the driver is filled. */
    public function complete(CarrierCode $code): bool
    {
        if (! $this->implemented($code)) {
            return false;
        }

        $secrets = $this->secrets($code);

        foreach ($this->driver($code)->credentialFields() as $field) {
            if ($field->required && ! isset($secrets[$field->name])) {
                return false;
            }
        }

        return true;
    }

    /** DL-05: changes with any key or the contour; a stored check with another one does not count. */
    public function fingerprint(CarrierCode $code): string
    {
        $secrets = $this->secrets($code);
        ksort($secrets);

        return hash_hmac('sha256', (string) json_encode([$this->config($code)->environment, $secrets]), (string) config('app.key'));
    }

    /** The result of the last check of the current keys; null = not checked. */
    public function checked(CarrierCode $code): ?CarrierCheckResult
    {
        /** @var array<string, string>|null $check */
        $check = app(DeliverySettings::class)->{$code->setting('check')};

        if ($check === null || ! hash_equals($this->fingerprint($code), (string) ($check['fingerprint'] ?? ''))) {
            return null;
        }

        return CarrierCheckResult::tryFrom((string) ($check['result'] ?? ''));
    }

    /** The service is switched on and can act. */
    public function enabled(CarrierCode $code): bool
    {
        return (bool) app(DeliverySettings::class)->{$code->setting('enabled')}
            && $this->implemented($code)
            && $this->complete($code)
            && $this->checked($code) === CarrierCheckResult::Ok;
    }

    /** @return list<CarrierCode> */
    public function enabledCodes(): array
    {
        return array_values(array_filter(CarrierCode::cases(), fn (CarrierCode $code): bool => $this->enabled($code)));
    }
}
