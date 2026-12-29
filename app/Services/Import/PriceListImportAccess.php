<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\ImportField;
use App\Models\Import;
use App\Models\User;
use App\Services\Integrations\Exchange\ExchangeImports;
use App\Services\Users\PermissionService;

/**
 * CP-11, NF-174: who may write price list rows through the price list columns of an import. `imports.run` is not enough:
 * the author of a manual import needs `price_lists.manage`. An automatic import has no author, so it follows the source
 * option set when the mapping was saved by a staff member with that right.
 */
final class PriceListImportAccess
{
    public const PERMISSION = 'price_lists.manage';

    /** Key of `exchange_sources.options`: the saved mapping has price list columns and was saved with the right. */
    public const SOURCE_OPTION = 'price_list_columns';

    public function __construct(private readonly PermissionService $permissions) {}

    public function allowsUser(?User $user): bool
    {
        return $user !== null && $this->permissions->allows($user, self::PERMISSION);
    }

    public function allowsImport(Import $import): bool
    {
        if (ExchangeImports::isAutomatic($import)) {
            return ($import->exchangeSource?->options[self::SOURCE_OPTION] ?? false) === true;
        }

        return $import->user_id !== null && $this->allowsUser(User::query()->find($import->user_id));
    }

    /**
     * Whether a mapping assigns some column to a price list.
     *
     * @param  array<int|string, string|null>  $mapping
     */
    public static function hasListColumns(array $mapping): bool
    {
        foreach ($mapping as $target) {
            if (self::isListTarget($target)) {
                return true;
            }
        }

        return false;
    }

    public static function isListTarget(?string $target): bool
    {
        return (ImportField::priceColumnTarget($target)['list'] ?? false) === true;
    }
}
