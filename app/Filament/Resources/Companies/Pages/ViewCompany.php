<?php

declare(strict_types=1);

namespace App\Filament\Resources\Companies\Pages;

use App\Exceptions\CompanyException;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\PriceLists\PriceListAssignment;
use App\Filament\Support\CreditControls;
use App\Models\CustomerCompany;
use App\Models\CustomerGroup;
use App\Models\PriceList;
use App\Models\User;
use App\Rules\Inn;
use App\Rules\Kpp;
use App\Rules\Ogrn;
use App\Services\B2b\PriceLists\PriceListService;
use App\Services\Customers\Companies\CompanyAdminService;
use App\Settings\B2bSettings;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * CO-09: the card of a company. Every action is hidden without the right and checked again by the service.
 *
 * @property CustomerCompany $record
 */
class ViewCompany extends ViewRecord
{
    protected static string $resource = CompanyResource::class;

    public function getTitle(): string
    {
        return $this->record->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('requisites')
                ->label(__('b2b.companies.admin.edit_requisites'))
                ->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn (): bool => $this->mayUpdate())
                ->fillForm(fn (): array => $this->record->only(['name', 'inn', 'kpp', 'ogrn', 'legal_address']))
                ->schema([
                    TextInput::make('name')->label(__('account.company.fields.name'))->required()->maxLength(255),
                    TextInput::make('inn')->label(__('account.company.fields.inn'))->helperText(__('b2b.companies.hints.inn'))->required()->maxLength(12)->rules([new Inn]),
                    TextInput::make('kpp')->label(__('account.company.fields.kpp'))->helperText(__('b2b.companies.hints.kpp'))->maxLength(9)->rules([new Kpp]),
                    TextInput::make('ogrn')->label(__('account.company.fields.ogrn'))->helperText(__('b2b.companies.hints.ogrn'))->maxLength(15)->rules([new Ogrn]),
                    Textarea::make('legal_address')->label(__('account.company.fields.legal_address'))->required()->maxLength(1000),
                ])
                ->action(fn (array $data) => $this->run(fn (CompanyAdminService $service, User $actor) => $service->updateRequisites($actor, $this->record->id, $data))),
            Action::make('group')
                ->label(__('b2b.companies.admin.pin_group'))
                ->icon(Heroicon::OutlinedUserGroup)
                ->visible(fn (): bool => $this->mayUpdate())
                ->fillForm(fn (): array => ['group_id' => $this->record->customer_group_id])
                ->schema([
                    Select::make('group_id')->label(__('b2b.companies.admin.group'))->placeholder(__('b2b.companies.admin.group_of_manager'))->helperText(__('b2b.companies.hints.group_id'))
                        ->options(fn (): array => CustomerGroup::query()->where('code', '!=', CustomerGroup::GUEST)->orderBy('name')->pluck('name', 'id')->all()),
                ])
                ->action(fn (array $data) => $this->run(fn (CompanyAdminService $service, User $actor) => $service->pinGroup($actor, $this->record->id, filled($data['group_id'] ?? null) ? (int) $data['group_id'] : null))),
            Action::make('assign_price_list')
                ->label(__('b2b.price_lists.actions.assign'))
                ->icon(Heroicon::OutlinedDocumentCurrencyDollar)
                ->visible(fn (): bool => PriceListAssignment::mayAssign() && app(B2bSettings::class)->companies_enabled)
                ->fillForm(fn (): array => ['price_list_id' => $this->record->price_list_id])
                ->schema([
                    Select::make('price_list_id')->label(__('b2b.price_lists.fields.price_list'))->placeholder(__('b2b.price_lists.none_assigned'))->helperText(__('b2b.companies.hints.price_list_id'))
                        ->options(fn (): array => PriceList::query()->orderBy('name')->pluck('name', 'id')->all())->searchable(),
                ])
                ->action(fn (array $data) => $this->run(fn (CompanyAdminService $service, User $actor) => app(PriceListService::class)
                    ->assignCompany($actor, $this->record->id, filled($data['price_list_id'] ?? null) ? (int) $data['price_list_id'] : null))),
            CreditControls::action(fn (): CustomerCompany => $this->record),
            Action::make('restore')
                ->label(__('b2b.companies.admin.restore'))
                ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
                ->visible(fn (): bool => $this->mayUpdate() && $this->record->archived_at !== null && $this->record->customer_id !== null)
                ->requiresConfirmation()
                ->action(fn () => $this->run(fn (CompanyAdminService $service, User $actor) => $service->restore($actor, $this->record->id))),
            Action::make('block')
                ->label(__('b2b.companies.admin.block'))
                ->icon(Heroicon::OutlinedLockClosed)
                ->color('danger')
                ->visible(fn (): bool => $this->mayUpdate() && ! $this->record->is_blocked)
                ->requiresConfirmation()
                ->schema([Textarea::make('reason')->label(__('b2b.companies.admin.blocked_reason'))->maxLength(1000)->helperText(__('b2b.companies.hints.reason'))])
                ->action(fn (array $data) => $this->run(fn (CompanyAdminService $service, User $actor) => $service->block($actor, $this->record->id, $data['reason'] ?? null))),
            Action::make('unblock')
                ->label(__('b2b.companies.admin.unblock'))
                ->icon(Heroicon::OutlinedLockOpen)
                ->visible(fn (): bool => $this->mayUpdate() && $this->record->is_blocked)
                ->requiresConfirmation()
                ->action(fn () => $this->run(fn (CompanyAdminService $service, User $actor) => $service->unblock($actor, $this->record->id))),
        ];
    }

    private function mayUpdate(): bool
    {
        return Gate::allows('update', $this->record);
    }

    /**
     * @param  Closure(CompanyAdminService, User): mixed  $callback
     */
    private function run(Closure $callback): void
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        try {
            $callback(app(CompanyAdminService::class), $actor);
        } catch (CompanyException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }

        $this->record->refresh();
        Notification::make()->success()->title(__('b2b.companies.member_saved'))->send();
    }
}
