<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Enums\AuditAction;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\Settings;

/**
 * The only way «Настройки → Интеграции» and «Настройки → B2B» are saved (NF-173, NF-174): right, types, ranges, the
 * list of available functions, the «was ever on» marks and the admin journal with the old and new values.
 */
abstract class Stage36SettingsWriter
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        protected readonly Stage36Functions $functions,
    ) {}

    /** The right that saving needs. */
    abstract protected function permission(): string;

    abstract protected function action(): AuditAction;

    abstract protected function settings(): Settings;

    /** @return list<string> */
    abstract protected function booleans(): array;

    /** @return list<string> boolean settings that switch a function on */
    abstract protected function switches(): array;

    /** @return array<string, array{int, int}> name => [min, max] */
    abstract protected function numbers(): array;

    /** @return array<string, class-string<BackedEnum>> */
    abstract protected function enums(): array;

    /** @return list<string> settings holding a list */
    abstract protected function lists(): array;

    /** @return array<string, string> switch => the mark «the function was on at least once» (NF-173) */
    abstract protected function marks(): array;

    /**
     * Rules that depend on more than one field.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException
     */
    protected function check(array $values, Settings $settings): void {}

    /**
     * Values of the group the program writes by itself: a save of the whole group must not move them back to what the
     * object read earlier. Runs inside the transaction, right before the save.
     */
    protected function keepStored(Settings $settings): void {}

    /**
     * @param  array<string, mixed>  $data  any subset of the fields
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function save(User $actor, array $data): void
    {
        if (! $this->permissions->allows($actor, $this->permission())) {
            throw new AuthorizationException;
        }

        $settings = $this->settings();
        $values = $this->normalize($data);

        foreach ($this->numbers() as $name => [$min, $max]) {
            if (array_key_exists($name, $values) && ($values[$name] < $min || $values[$name] > $max)) {
                $this->fail($name, __('integrations.errors.range', ['min' => $min, 'max' => $max]));
            }
        }

        foreach ($this->switches() as $name) {
            if (($values[$name] ?? false) === true && $settings->{$name} !== true && ! $this->functions->isAvailable($name)) {
                $this->fail($name, __('integrations.errors.unavailable'));
            }
        }

        $this->check($values, $settings);

        $changes = [];

        foreach ($values as $name => $value) {
            $old = $settings->{$name};

            if ($old !== $value) {
                $changes[$name] = [$this->scalar($old), $this->scalar($value)];
            }
        }

        if ($changes === []) {
            return;
        }

        DB::transaction(function () use ($actor, $settings, $values, $changes): void {
            foreach ($values as $name => $value) {
                $settings->{$name} = $value;
            }

            foreach ($this->marks() as $switch => $mark) {
                if ($settings->{$switch} === true) {
                    $settings->{$mark} = true;
                }
            }

            $this->keepStored($settings);
            $settings->save();
            $this->audit->record($this->action(), $actor, null, ['changes' => $changes]);
        });
    }

    protected function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages(['data.'.$field => $message]);
    }

    /**
     * Known fields only, in their property types.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        $values = [];

        foreach ($this->booleans() as $name) {
            if (array_key_exists($name, $data)) {
                $values[$name] = (bool) $data[$name];
            }
        }

        foreach (array_keys($this->numbers()) as $name) {
            if (array_key_exists($name, $data)) {
                $values[$name] = (int) $data[$name];
            }
        }

        foreach ($this->enums() as $name => $enum) {
            if (array_key_exists($name, $data)) {
                $value = $data[$name];
                $values[$name] = $value instanceof $enum ? $value : ($enum::tryFrom(is_string($value) ? $value : '') ?? $this->fail($name, __('integrations.errors.value')));
            }
        }

        foreach ($this->lists() as $name) {
            if (array_key_exists($name, $data)) {
                $values[$name] = array_values((array) $data[$name]);
            }
        }

        return $values;
    }

    private function scalar(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
