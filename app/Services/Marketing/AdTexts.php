<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MailTemplateKey;
use App\Services\Notifications\Templates\MailTemplateCatalog;
use App\Services\Notifications\Templates\MailTemplateStore;
use App\Services\Notifications\Templates\TemplateText;
use App\Support\ShopName;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The texts of the advertising messages (AC-06, TC-09): the edited ones or the defaults of lang/ru, with the variables
 * of the key. A broken edited text is replaced by the default one (ET-08).
 */
final class AdTexts
{
    /** A variable of the promo code; a line that has one is left out while the message carries no code. */
    public const PROMO_VARIABLE = '/\{promo_(?:code|discount|until)\}/';

    public function __construct(
        private readonly MailTemplateStore $store,
        private readonly MailTemplateCatalog $catalog,
        private readonly TemplateText $text,
    ) {}

    /**
     * @return array{subject: string, intro: string, outro: string, telegram_body: string}
     */
    public function source(MailTemplateKey $key): array
    {
        $row = $this->store->get($key);

        return $this->withDefaults($key, $row ?? []);
    }

    /**
     * Subject and plain Telegram text with raw values, introduction and closing as Markdown with escaped values.
     *
     * @param  array<string, string>  $values
     * @param  array<string, mixed>|null  $draft  unsaved texts of the preview
     * @return array{subject: string, intro: string, outro: string, telegram: string}
     */
    public function render(MailTemplateKey $key, array $values, ?array $draft = null): array
    {
        $values += ['shop_name' => ShopName::get()];

        try {
            return $this->fill($key, $draft === null ? $this->source($key) : $this->withDefaults($key, $draft), $values);
        } catch (Throwable $e) {
            Log::warning('Mail template failed, the standard text is used.', ['key' => $key->value, 'error' => $e::class]);

            if ($draft === null) {
                rescue(fn () => $this->store->markFallback($key, true), report: false);
            }

            return $this->fill($key, $this->withDefaults($key, []), $values);
        }
    }

    /**
     * @param  array<string, mixed>  $texts
     * @return array{subject: string, intro: string, outro: string, telegram_body: string}
     */
    private function withDefaults(MailTemplateKey $key, array $texts): array
    {
        $result = [];

        foreach (['subject', 'intro', 'outro', 'telegram_body'] as $field) {
            $value = $texts[$field] ?? null;
            $result[$field] = is_string($value) && trim($value) !== '' ? $value : (string) __('mail_templates.defaults.'.$key->value.'.'.$field);
        }

        return $result;
    }

    /**
     * @param  array{subject: string, intro: string, outro: string, telegram_body: string}  $texts
     * @param  array<string, string>  $values
     * @return array{subject: string, intro: string, outro: string, telegram: string}
     */
    private function fill(MailTemplateKey $key, array $texts, array $values): array
    {
        $allowed = $this->catalog->variables($key);

        // AC-07, TC-08: no code (switched off, too often, no longer usable) — no line with an empty place in it.
        if (($values['promo_code'] ?? '') === '') {
            $texts = $this->withoutPromoLines($key, $texts);
        }

        $telegram = [];

        foreach ($allowed as $name) {
            $telegram['{'.$name.'}'] = $values[$name] ?? '';
        }

        return [
            'subject' => $this->text->subject($texts['subject'], $values, $allowed),
            'intro' => trim($this->text->markdown($texts['intro'], $values, $allowed)),
            'outro' => trim($this->text->markdown($texts['outro'], $values, $allowed)),
            'telegram' => trim(strtr($texts['telegram_body'], $telegram)),
        ];
    }

    /**
     * @param  array{subject: string, intro: string, outro: string, telegram_body: string}  $texts
     * @return array{subject: string, intro: string, outro: string, telegram_body: string}
     */
    private function withoutPromoLines(MailTemplateKey $key, array $texts): array
    {
        foreach ($texts as $field => $text) {
            if (preg_match(self::PROMO_VARIABLE, $text) !== 1) {
                continue;
            }

            $kept = trim(implode("\n", array_filter(preg_split('/\R/u', $text) ?: [], fn (string $line): bool => preg_match(self::PROMO_VARIABLE, $line) !== 1)));
            // Nothing but the code in the text: the standard one, so that the message is not blank.
            $texts[$field] = $kept !== '' ? $kept : (string) __('mail_templates.defaults.'.$key->value.'.'.$field);
        }

        return $texts;
    }
}
