<?php

declare(strict_types=1);

namespace App\Services\Notifications\Templates;

use App\Enums\MailTemplateKey;
use App\Models\MailTemplate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ET-04: the edited texts, read through one file cache entry, so a mail costs no query while the cache is warm. The
 * entry is dropped after the commit of every change.
 */
final class MailTemplateStore
{
    public const CACHE_KEY = 'mail-templates:v1';

    /**
     * @return array{subject: string|null, intro: string|null, outro: string|null, telegram_body: string|null, fallback: bool}|null
     */
    public function get(MailTemplateKey $key): ?array
    {
        $rows = Cache::rememberForever(self::CACHE_KEY, fn (): array => MailTemplate::query()->get()
            ->mapWithKeys(fn (MailTemplate $row): array => [$row->key => [
                'subject' => $row->subject,
                'intro' => $row->intro,
                'outro' => $row->outro,
                'telegram_body' => $row->telegram_body,
                'fallback' => $row->fallback_at !== null,
            ]])
            ->all());

        return $rows[$key->value] ?? null;
    }

    public function forget(): void
    {
        DB::afterCommit(fn () => Cache::forget(self::CACHE_KEY));
    }

    /** ET-08: marks or clears «the last send used the standard text»; no new version. */
    public function markFallback(MailTemplateKey $key, bool $failed): void
    {
        DB::table('mail_templates')->where('key', $key->value)->update(['fallback_at' => $failed ? now() : null]);
        $this->forget();
    }
}
