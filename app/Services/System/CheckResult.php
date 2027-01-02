<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Enums\CheckGroup;
use App\Enums\CheckStatus;

final readonly class CheckResult
{
    public function __construct(
        public string $key,
        public string $label,
        public CheckStatus $status,
        public string $value,
        public ?string $hint = null,
        public CheckGroup $group = CheckGroup::Server,
        public ?FixLink $fix = null,
    ) {}

    /** The same result with its group and fix link; the checker fills them in for every row (HN-13). */
    public function placed(CheckGroup $group, ?FixLink $fix): self
    {
        return new self($this->key, $this->label, $this->status, $this->value, $this->hint, $group, $fix);
    }

    /**
     * @return array{key: string, label: string, status: string, value: string, hint: ?string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'status' => $this->status->value,
            'value' => $this->value,
            'hint' => $this->hint,
        ];
    }
}
