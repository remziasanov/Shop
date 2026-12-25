<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Filament\Resources\MarketingMessages\Tables\MarketingMessagesTable;
use App\Models\MarketingMessage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Tab «Рекламные сообщения» of a customer card (ML-11): the last 50.
 */
class MarketingMessagesRelationManager extends RelationManager
{
    public const LIMIT = 50;

    protected static string $relationship = 'marketingMessages';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('viewAny', MarketingMessage::class);
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('reengagement.log.relation');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return MarketingMessagesTable::configure($table, withCustomer: false)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('id', '>=', (int) MarketingMessage::query()
                ->where('customer_id', $this->getOwnerRecord()->getKey())
                ->orderByDesc('id')->skip(self::LIMIT - 1)->value('id')));
    }
}
