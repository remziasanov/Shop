<?php

declare(strict_types=1);

namespace App\Services\Notifications\Templates;

use App\Enums\AuditAction;
use App\Enums\MailTemplateKey;
use App\Models\MailTemplate;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\ReengagementSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saving, one-step undo and reset of an edited mail text (ET-03…ET-07, ET-10). Rights are checked here: service mails
 * need `mail_templates.*` and the editor switched on, advertising texts need the rights of the «Рассылки» page.
 */
final class MailTemplateSaver
{
    public const LIMITS = ['subject' => 150, 'intro' => 3000, 'outro' => 3000, 'telegram_body' => 1000];

    public function __construct(
        private readonly MailTemplateCatalog $catalog,
        private readonly TemplateText $text,
        private readonly MailTemplateStore $store,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function may(User $actor, MailTemplateKey $key, string $action = 'view'): bool
    {
        if ($key->isAdvertising()) {
            $rights = ['settings.reengagement.update', ...($action === 'view' ? ['settings.reengagement.view'] : [])];
        } elseif (app(ReengagementSettings::class)->mail_templates_enabled) {
            $rights = ['mail_templates.update', ...($action === 'view' ? ['mail_templates.view'] : [])];
        } else {
            return false;
        }

        foreach ($rights as $right) {
            if ($this->permissions->allows($actor, $right)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fields a key has: the Telegram text exists for advertising messages only.
     *
     * @return list<string>
     */
    public function fields(MailTemplateKey $key): array
    {
        return $key->isAdvertising() ? ['subject', 'intro', 'outro', 'telegram_body'] : ['subject', 'intro', 'outro'];
    }

    /**
     * Trimmed values; an empty one means «the standard text».
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     *
     * @throws ValidationException with the field names as keys
     */
    public function validate(MailTemplateKey $key, array $data): array
    {
        $allowed = $this->catalog->variables($key);
        $values = [];
        $errors = [];

        foreach ($this->fields($key) as $field) {
            $value = trim(str_replace("\r\n", "\n", (string) ($data[$field] ?? '')));

            if ($field === 'subject') {
                $value = trim((string) preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}]+/u', ' ', $value));
            }

            $values[$field] = $value === '' ? null : $value;

            if (mb_strlen($value) > self::LIMITS[$field]) {
                $errors[$field][] = __('mail_templates.errors.too_long', ['max' => self::LIMITS[$field]]);
            }

            foreach ($this->text->problems($value, $allowed, in_array($field, ['intro', 'outro'], true)) as [$code, $params]) {
                $errors[$field][] = __('mail_templates.errors.'.$code, $params);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function save(User $actor, MailTemplateKey $key, array $data): MailTemplate
    {
        $this->authorize($actor, $key);

        return $this->write($actor, $key, $this->validate($key, $data), AuditAction::MailTemplateUpdated);
    }

    /** ET-07 «Вернуть стандартный текст»; the old texts stay one step of undo away. */
    public function reset(User $actor, MailTemplateKey $key): MailTemplate
    {
        $this->authorize($actor, $key);

        return $this->write($actor, $key, array_fill_keys($this->fields($key), null), AuditAction::MailTemplateReset);
    }

    /** ET-07 «Вернуть предыдущую версию»; null when there is nothing to return to. */
    public function revert(User $actor, MailTemplateKey $key): ?MailTemplate
    {
        $this->authorize($actor, $key);
        $previous = MailTemplate::query()->where('key', $key->value)->first()?->previous;

        if ($previous === null) {
            return null;
        }

        $values = [];

        foreach ($this->fields($key) as $field) {
            $values[$field] = $previous[$field] ?? null;
        }

        return $this->write($actor, $key, $values, AuditAction::MailTemplateUpdated);
    }

    private function authorize(User $actor, MailTemplateKey $key): void
    {
        if (! $this->may($actor, $key, 'update')) {
            throw new AuthorizationException;
        }
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function write(User $actor, MailTemplateKey $key, array $values, AuditAction $action): MailTemplate
    {
        return DB::transaction(function () use ($actor, $key, $values, $action): MailTemplate {
            $row = MailTemplate::query()->where('key', $key->value)->lockForUpdate()->first() ?? new MailTemplate(['key' => $key->value]);
            $old = [];

            foreach (array_keys($values) as $field) {
                $old[$field] = $row->getAttribute($field);
            }

            $changed = array_keys(array_filter($values, fn (?string $value, string $field): bool => $value !== $old[$field], ARRAY_FILTER_USE_BOTH));

            if ($changed === []) {
                return $row;
            }

            $row->fill($values + ['previous' => $old, 'updated_by' => $actor->id]);
            $row->forceFill(['version' => $row->exists ? $row->version + 1 : 1, 'fallback_at' => null])->save();
            $this->store->forget();
            $this->audit->record($action, $actor, $row, ['key' => $key->value, 'fields' => $changed]);

            return $row;
        });
    }
}
