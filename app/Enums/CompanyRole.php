<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * CO-04: the three fixed roles inside a company.
 */
enum CompanyRole: string
{
    case Owner = 'owner';
    case Buyer = 'buyer';
    case Viewer = 'viewer';

    public function label(): string
    {
        return __('b2b.companies.roles.'.$this->value);
    }

    /** CO-04: who may place orders for the company and sees its contract prices. */
    public function mayOrder(): bool
    {
        return $this !== self::Viewer;
    }

    /** CO-04: who edits the requisites, the members and the archive. */
    public function mayManage(): bool
    {
        return $this === self::Owner;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_column(array_map(fn (self $role): array => ['v' => $role->value, 'l' => $role->label()], self::cases()), 'l', 'v');
    }
}
