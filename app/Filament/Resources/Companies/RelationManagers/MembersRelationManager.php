<?php

declare(strict_types=1);

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Exceptions\CompanyException;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\User;
use App\Services\Customers\Companies\CompanyMemberService;
use App\Services\Search\SearchNormalizer;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * CO-09: members with roles and the unanswered invitations of a company; staff add, change and remove them.
 */
class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('b2b.companies.members');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('b2b.companies.admin.members_empty'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('customer'))
            ->columns([
                TextColumn::make('name')->label(__('customers.view.name'))
                    ->state(fn (CompanyMember $record): ?string => $record->customer?->name)
                    ->placeholder('—')
                    ->url(fn (CompanyMember $record): ?string => $record->customer === null ? null : CustomerResource::getUrl('view', ['record' => $record->customer])),
                TextColumn::make('email')->label(__('b2b.companies.fields.email'))
                    ->state(fn (CompanyMember $record): ?string => $record->customer->email ?? $record->invited_email),
                TextColumn::make('role')->label(__('b2b.companies.fields.role'))->badge()
                    ->formatStateUsing(fn (CompanyRole $state): string => $state->label()),
                TextColumn::make('status')->label(__('b2b.companies.admin.state'))
                    ->formatStateUsing(fn (CompanyMemberStatus $state): string => __('b2b.companies.statuses.'.$state->value)),
                TextColumn::make('order_limit')->label(__('b2b.companies.fields.order_limit'))->placeholder('—'),
            ])
            ->headerActions([
                Action::make('add_member')
                    ->label(__('b2b.companies.admin.add_member'))
                    // The search shows names and e-mails of all customers: it needs `customers.view` too.
                    ->visible(fn (): bool => $this->mayUpdate() && Gate::allows('viewAny', Customer::class))
                    ->schema([
                        Select::make('customer_id')->label(__('b2b.companies.admin.customer'))->helperText(__('b2b.companies.hints.customer_id'))->required()->searchable()
                            ->getSearchResultsUsing(function (string $search): array {
                                $like = '%'.app(SearchNormalizer::class)->escapeLike($search).'%';

                                return Customer::query()->whereNull('anonymized_at')
                                    ->where(fn (Builder $query) => $query->whereRaw("email like ? escape '!'", [$like])->orWhereRaw("name like ? escape '!'", [$like]))
                                    ->orderBy('id')->limit(20)->get()
                                    ->mapWithKeys(fn (Customer $customer): array => [$customer->id => $customer->name.' · '.$customer->email])->all();
                            })
                            ->getOptionLabelUsing(fn ($value): ?string => Customer::query()->find($value)?->name),
                        Select::make('role')->label(__('b2b.companies.fields.role'))->options(CompanyRole::options())->helperText(__('b2b.companies.hints.role'))->default(CompanyRole::Buyer->value)->required(),
                    ])
                    ->action(fn (array $data) => $this->run(fn (CompanyMemberService $service, User $actor) => $service->add(
                        $actor, $this->company()->id, Customer::query()->findOrFail((int) $data['customer_id']), CompanyRole::from((string) $data['role']),
                    ))),
            ])
            ->recordActions([
                Action::make('edit_member')
                    ->label(__('b2b.companies.admin.edit_member'))
                    ->visible(fn (CompanyMember $record): bool => $this->mayUpdate() && $record->status !== CompanyMemberStatus::Invited)
                    ->fillForm(fn (CompanyMember $record): array => ['role' => $record->role->value, 'order_limit' => $record->order_limit, 'sees_all_orders' => $record->sees_all_orders])
                    ->schema([
                        Select::make('role')->label(__('b2b.companies.fields.role'))->options(CompanyRole::options())->helperText(__('b2b.companies.hints.role'))->required(),
                        TextInput::make('order_limit')->label(__('b2b.companies.fields.order_limit'))->maxLength(20)->helperText(__('b2b.companies.hints.order_limit')),
                        Toggle::make('sees_all_orders')->label(__('b2b.companies.fields.sees_all_orders'))->helperText(__('b2b.companies.hints.sees_all_orders')),
                    ])
                    ->action(fn (CompanyMember $record, array $data) => $this->run(fn (CompanyMemberService $service, User $actor) => $service->update($actor, $this->company()->id, $record->id, [
                        'role' => CompanyRole::from((string) $data['role']),
                        'order_limit' => $data['order_limit'] ?? null,
                        'sees_all_orders' => (bool) ($data['sees_all_orders'] ?? false),
                    ]))),
                Action::make('approve')
                    ->label(__('b2b.companies.admin.approve'))
                    ->visible(fn (CompanyMember $record): bool => $this->mayUpdate() && $record->status === CompanyMemberStatus::PendingApproval)
                    ->requiresConfirmation()
                    ->action(fn (CompanyMember $record) => $this->run(fn (CompanyMemberService $service, User $actor) => $service->approve($actor, $this->company()->id, $record->id))),
                Action::make('remove')
                    ->label(__('b2b.companies.remove'))
                    ->color('danger')
                    ->visible(fn (): bool => $this->mayUpdate())
                    ->requiresConfirmation()
                    ->modalDescription(__('help_actions.customers.member_remove'))
                    ->action(fn (CompanyMember $record) => $this->run(fn (CompanyMemberService $service, User $actor) => $service->remove($actor, $this->company()->id, $record->id))),
            ]);
    }

    private function company(): CustomerCompany
    {
        /** @var CustomerCompany $company */
        $company = $this->getOwnerRecord();

        return $company;
    }

    private function mayUpdate(): bool
    {
        return Gate::allows('update', $this->company());
    }

    /**
     * @param  Closure(CompanyMemberService, User): mixed  $callback
     */
    private function run(Closure $callback): void
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        try {
            $callback(app(CompanyMemberService::class), $actor);
            Notification::make()->success()->title(__('b2b.companies.member_saved'))->send();
        } catch (CompanyException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }
}
