<?php

declare(strict_types=1);

namespace App\Filament\Resources\Api\ApiTokens\Pages;

use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Models\ApiToken;
use App\Services\Integrations\Api\ApiTokens;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\HtmlString;

class EditApiToken extends EditRecord
{
    protected static string $resource = ApiTokenResource::class;

    public function getTitle(): string
    {
        return __('integrations.api.edit_title');
    }

    /** Not a public property: the value never enters the Livewire state. */
    private ?string $valueShown = null;

    /**
     * API-02: the value of a new token, once, on the page that opens after creating it.
     */
    public function getSubheading(): string|Htmlable|null
    {
        $value = $this->valueShown ??= $this->takeValue();

        return $value === null ? null : new HtmlString(e(__('integrations.api.token_once')).' <code style="word-break:break-all">'.e($value).'</code>');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['allowed_ips'] ??= [];

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof ApiToken, 404);

        return ApiTokenResource::guarded(fn (): ApiToken => app(ApiTokens::class)->update(ApiTokenResource::actor(), $record, $data));
    }

    protected function getHeaderActions(): array
    {
        return [
            ApiTokenResource::revokeAction()->after(fn () => $this->redirect(ApiTokenResource::getUrl('index'))),
        ];
    }

    private function takeValue(): ?string
    {
        $flash = session()->get(ApiTokenResource::TOKEN_FLASH);

        if (! is_array($flash) || (int) ($flash['id'] ?? 0) !== (int) $this->getRecord()->getKey()) {
            return null;
        }

        session()->forget(ApiTokenResource::TOKEN_FLASH);

        return Crypt::decryptString((string) $flash['value']);
    }
}
