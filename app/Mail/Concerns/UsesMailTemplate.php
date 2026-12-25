<?php

declare(strict_types=1);

namespace App\Mail\Concerns;

use App\Enums\MailTemplateKey;
use App\Services\Notifications\Templates\MailTemplateCatalog;
use App\Services\Notifications\Templates\MailTemplateStore;
use App\Services\Notifications\Templates\TemplateText;
use App\Settings\GeneralSettings;
use App\Settings\ReengagementSettings;
use App\Support\ShopName;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * ET-01…ET-08: the subject, introduction and closing of a service mail from the editor. While the editor is off (or the
 * texts are empty) nothing is added and the mail is what it was before. A broken template never stops the mail.
 */
trait UsesMailTemplate
{
    /**
     * Unsaved texts of the preview and the test send.
     *
     * @var array{subject?: string|null, intro?: string|null, outro?: string|null}|null
     */
    protected ?array $templateDraft = null;

    /** @var array{subject: string|null, html: array<string, string>, plain: array<string, string>}|null */
    private ?array $templateResolved = null;

    abstract protected function templateKey(): ?MailTemplateKey;

    /**
     * The values of the variables of this mail (without the shop ones).
     *
     * @return array<string, string>
     */
    abstract protected function templateValues(): array;

    /**
     * @param  array{subject?: string|null, intro?: string|null, outro?: string|null}  $draft
     */
    public function withTemplateDraft(array $draft): static
    {
        $this->templateDraft = $draft;
        $this->templateResolved = null;

        return $this;
    }

    protected function templatedSubject(string $standard): string
    {
        return $this->resolveTemplate()['subject'] ?? $standard;
    }

    /**
     * @return array<string, HtmlString> `templateIntro` / `templateOutro`; empty for the standard texts
     */
    protected function templateBlocks(): array
    {
        return array_map(fn (string $html): HtmlString => new HtmlString($html), $this->resolveTemplate()['html']);
    }

    /** The text part gets the plain form of the blocks. */
    protected function buildMarkdownText($viewData)
    {
        foreach ($this->resolveTemplate()['plain'] as $name => $plain) {
            $viewData[$name] = new HtmlString($plain);
        }

        return parent::buildMarkdownText($viewData);
    }

    /**
     * @return array{subject: string|null, html: array<string, string>, plain: array<string, string>}
     */
    private function resolveTemplate(): array
    {
        return $this->templateResolved ??= $this->buildTemplate();
    }

    /**
     * @return array{subject: string|null, html: array<string, string>, plain: array<string, string>}
     */
    private function buildTemplate(): array
    {
        $empty = ['subject' => null, 'html' => [], 'plain' => []];
        $key = null;

        try {
            if ($this->templateDraft === null && ! app(ReengagementSettings::class)->mail_templates_enabled) {
                return $empty;
            }

            $key = $this->templateKey();

            if ($key === null) {
                return $empty;
            }

            $row = $this->templateDraft ?? app(MailTemplateStore::class)->get($key);
            $texts = array_filter(
                ['subject' => $row['subject'] ?? null, 'intro' => $row['intro'] ?? null, 'outro' => $row['outro'] ?? null],
                fn (mixed $text): bool => is_string($text) && trim($text) !== '',
            );

            if ($texts === []) {
                return $empty;
            }

            $renderer = app(TemplateText::class);
            $allowed = app(MailTemplateCatalog::class)->variables($key);
            $values = $this->templateValues() + [
                'shop_name' => ShopName::get(),
                'shop_phone' => (string) (app(GeneralSettings::class)->phones[0] ?? ''),
            ];
            $result = $empty;

            if (isset($texts['subject'])) {
                $result['subject'] = $renderer->subject($texts['subject'], $values, $allowed) ?: null;
            }

            foreach (['intro' => 'templateIntro', 'outro' => 'templateOutro'] as $field => $name) {
                $html = isset($texts[$field]) ? $renderer->html($texts[$field], $values, $allowed) : '';

                if ($html !== '') {
                    $result['html'][$name] = $html;
                    $result['plain'][$name] = $renderer->plain($html);
                }
            }

            if ($this->templateDraft === null && ($row['fallback'] ?? false)) {
                app(MailTemplateStore::class)->markFallback($key, false);
            }

            return $result;
        } catch (Throwable $e) {
            // No message of the error: it could carry customer data.
            Log::warning('Mail template failed, the standard text is used.', ['key' => $key?->value, 'error' => $e::class]);

            if ($key !== null && $this->templateDraft === null) {
                rescue(fn () => app(MailTemplateStore::class)->markFallback($key, true), report: false);
            }

            return $empty;
        }
    }
}
