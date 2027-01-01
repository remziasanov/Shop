<?php

declare(strict_types=1);

namespace App\Services\Help;

use Closure;

/**
 * One step of the «Запуск магазина» checklist (HN-02). Texts live in `help.steps.<key>`; the link is built from code
 * (HN-09). `quick` answers without touching the database (null = only `done` knows).
 */
final readonly class SetupStep
{
    /**
     * @param  list<string>  $rights  all of them are needed to see the step (they open and change the target)
     * @param  Closure(): bool  $done
     * @param  Closure(): ?bool  $quick
     * @param  Closure(): string  $url
     * @param  ?Closure(): array{string, array<string, string>}  $text  translation key suffix and replacements
     */
    public function __construct(
        public string $key,
        public array $rights,
        public bool $manual,
        private Closure $done,
        private Closure $quick,
        private Closure $url,
        private ?Closure $text = null,
    ) {}

    public function title(): string
    {
        return __('help.steps.'.$this->key.'.title');
    }

    public function text(): string
    {
        [$suffix, $replace] = $this->text === null ? ['text', []] : ($this->text)();

        return __('help.steps.'.$this->key.'.'.$suffix, $replace);
    }

    public function url(): string
    {
        return ($this->url)();
    }

    public function isDone(): bool
    {
        return ($this->quick)() ?? ($this->done)();
    }

    public function quick(): ?bool
    {
        return ($this->quick)();
    }

    /** A step about the shop's settings or server, not about its content: only such a step brings up the checklist. */
    public function isShopStep(): bool
    {
        foreach ($this->rights as $right) {
            if (str_starts_with($right, 'settings.') || str_starts_with($right, 'system.')) {
                return true;
            }
        }

        return false;
    }
}
