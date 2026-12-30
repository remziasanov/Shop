<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks\WebhookEndpoints\Pages;

use App\Filament\Resources\Webhooks\WebhookEndpoints\WebhookEndpointResource;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Integrations\Webhooks\WebhookEndpoints;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

class EditWebhookEndpoint extends EditRecord
{
    protected static string $resource = WebhookEndpointResource::class;

    public function getTitle(): string
    {
        return __('integrations.webhooks.edit_title');
    }

    /** Not a public property: the secret never enters the Livewire state. */
    private ?string $secretShown = null;

    /**
     * WH-05: the new secret, once, on the page that opens after creating or rotating.
     */
    public function getSubheading(): string|Htmlable|null
    {
        $secret = $this->secretShown ??= $this->takeSecret();

        return $secret === null ? null : new HtmlString(e(__('integrations.webhooks.secret_once')).' <code>'.e($secret).'</code>');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var WebhookEndpoint $record */
        $record = $this->getRecord();

        try {
            $data['url'] = $record->credentials()[0];
        } catch (DecryptException) {
            $data['url'] = '';
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $record instanceof WebhookEndpoint, 403);

        return app(WebhookEndpoints::class)->update($actor, $record, $data);
    }

    protected function getHeaderActions(): array
    {
        return [
            WebhookEndpointResource::testAction(),
            WebhookEndpointResource::enableAction(),
            Action::make('rotate')
                ->label(__('integrations.webhooks.actions.rotate'))
                ->icon(Heroicon::OutlinedKey)
                ->authorize(fn (WebhookEndpoint $record): bool => Gate::allows('update', $record))
                ->requiresConfirmation()
                ->modalDescription(__('integrations.webhooks.actions.rotate_confirm'))
                ->action(function (WebhookEndpoint $record): void {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);
                    WebhookEndpointResource::flashSecret($record, app(WebhookEndpoints::class)->rotateSecret($actor, $record));
                    $this->redirect(WebhookEndpointResource::getUrl('edit', ['record' => $record]));
                }),
            WebhookEndpointResource::contactsAction(),
            DeleteAction::make()
                ->modalHeading(__('integrations.webhooks.delete_title'))
                ->modalDescription(__('integrations.webhooks.actions.delete_confirm'))
                ->using(function (WebhookEndpoint $record): bool {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);
                    app(WebhookEndpoints::class)->delete($actor, $record);

                    return true;
                }),
        ];
    }

    private function takeSecret(): ?string
    {
        $flash = session()->get(WebhookEndpointResource::SECRET_FLASH);

        if (! is_array($flash) || (int) ($flash['id'] ?? 0) !== (int) $this->getRecord()->getKey()) {
            return null;
        }

        session()->forget(WebhookEndpointResource::SECRET_FLASH);

        return Crypt::decryptString((string) $flash['secret']);
    }
}
