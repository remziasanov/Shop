<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Pages;

use App\Filament\Resources\DiscountRules\Actions\PreviewAction;
use App\Filament\Resources\DiscountRules\Concerns\ShowsRuleWarnings;
use App\Filament\Resources\DiscountRules\DiscountRuleResource;
use App\Filament\Resources\DiscountRules\Tables\DiscountRulesTable;
use App\Models\DiscountRule;
use App\Models\User;
use App\Services\Discounts\DiscountRuleSaver;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * @property DiscountRule $record
 */
class EditDiscountRule extends EditRecord
{
    use ShowsRuleWarnings;

    protected static string $resource = DiscountRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PreviewAction::make(fn (): array => ['state' => (array) $this->data, 'record' => $this->record]),
            ViewAction::make(),
            DiscountRulesTable::deleteAction()->successRedirectUrl(DiscountRuleResource::getUrl()),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return app(DiscountRuleSaver::class)->formState($this->record);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var DiscountRule $record */
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $rule = app(DiscountRuleSaver::class)->save($record, $data, $user);
        $this->showWarnings($rule);

        return $rule;
    }
}
