<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Services\Notifications\HtmlEscaper;
use App\Settings\ReengagementSettings;

/**
 * Text and buttons of an advertising Telegram message (ML-09, SB-09): HTML parse mode, at most 4096 characters, the
 * action as a Mini App button and always «Не присылать предложения».
 */
final class TelegramMarketingMessage
{
    public const OPT_OUT_CALLBACK = 'mk:off';

    public const MAX_LENGTH = 4096;

    public function text(MarketingContent $content): string
    {
        $label = trim(app(ReengagementSettings::class)->ad_label);
        $text = ($label !== '' ? HtmlEscaper::e($label)."\n\n" : '').$content->telegramHtml;

        if (mb_strlen($text) <= self::MAX_LENGTH) {
            return $text;
        }

        // Cutting HTML may break a tag, so the whole message becomes plain text.
        $plain = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        do {
            $escaped = HtmlEscaper::e($plain).'…';
            $plain = mb_substr($plain, 0, max(0, mb_strlen($plain) - max(1, mb_strlen($escaped) - self::MAX_LENGTH)));
        } while (mb_strlen($escaped) > self::MAX_LENGTH);

        return $escaped;
    }

    /**
     * @return array{inline_keyboard: list<list<array<string, mixed>>>}
     */
    public function markup(MarketingContent $content): array
    {
        $rows = [];

        if ($content->telegramUrl !== null && $content->telegramButtonText !== null && str_starts_with($content->telegramUrl, 'https://')) {
            $rows[] = [$content->telegramExternal
                ? ['text' => $content->telegramButtonText, 'url' => $content->telegramUrl]
                : ['text' => $content->telegramButtonText, 'web_app' => ['url' => $content->telegramUrl]]];
        }

        $rows[] = [['text' => __('consent.telegram.opt_out_button'), 'callback_data' => self::OPT_OUT_CALLBACK]];

        return ['inline_keyboard' => $rows];
    }
}
