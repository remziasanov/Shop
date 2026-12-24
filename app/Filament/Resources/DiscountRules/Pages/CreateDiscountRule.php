<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Pages;

use App\Filament\Resources\DiscountRules\Actions\PreviewAction;
use App\Filament\Resources\DiscountRules\Concerns\ShowsRuleWarnings;
use App\Filament\Resources\DiscountRules\DiscountRuleResource;
use App\Models\User;
use App\Services\Discounts\DiscountRuleSaver;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CreateDiscountRule extends CreateRecord
{
    use ShowsRuleWarnings;

    protected static string $resource = DiscountRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [PreviewAction::make(fn (): array => ['state' => (array) $this->data, 'record' => null])];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $rule = app(DiscountRuleSaver::class)->save(null, $data, $user);
        $this->showWarnings($rule);

        return $rule;
    }
}
