<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings\Support;

use App\Exceptions\MailingException;
use App\Models\Mailing;
use App\Models\User;
use App\Services\Marketing\Mailings\MailingSaver;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;

/**
 * The create and edit pages save through {@see MailingSaver}; its messages appear under the fields.
 */
trait SavesMailing
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function saveMailing(?Mailing $mailing, array $data): Mailing
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            return app(MailingSaver::class)->save($actor, $mailing, $data);
        } catch (MailingException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        } catch (ValidationException $e) {
            $errors = [];

            foreach ($e->errors() as $field => $messages) {
                $errors['data.'.$field] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }
    }
}
