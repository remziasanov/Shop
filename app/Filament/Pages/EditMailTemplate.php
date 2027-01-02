<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\MailTemplateKey;
use App\Models\MailTemplate;
use App\Models\User;
use App\Services\Marketing\AdTexts;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Notifications\Templates\MailTemplateCatalog;
use App\Services\Notifications\Templates\MailTemplateDemo;
use App\Services\Notifications\Templates\MailTemplateSaver;
use App\Services\Notifications\Templates\MailTemplateTester;
use App\Settings\ReengagementSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Throwable;

/**
 * The editor of one letter (ET-03…ET-08). Service letters need `mail_templates.*` and the editor switched on; the
 * advertising texts are opened from their settings tabs and need the rights of that page. The key of the page is
 * checked on every request.
 *
 * @property-read Schema $form
 */
class EditMailTemplate extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'mail-template';

    protected string $view = 'filament.pages.edit-mail-template';

    #[Url]
    #[Locked]
    public string $key = '';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user() instanceof User;
    }

    public function mount(): void
    {
        $this->authorizeKey();
        $this->loadTexts();
    }

    public function getTitle(): string
    {
        return $this->templateKey()->label();
    }

    public function form(Schema $schema): Schema
    {
        $key = MailTemplateKey::tryFrom($this->key);
        $fields = [
            TextInput::make('subject')->label(__('mail_templates.fields.subject'))->maxLength(MailTemplateSaver::LIMITS['subject']),
            Textarea::make('intro')->label(__('mail_templates.fields.intro'))->helperText(__('mail_templates.hints.intro'))->rows(6)->maxLength(MailTemplateSaver::LIMITS['intro']),
            Textarea::make('outro')->label(__('mail_templates.fields.outro'))->rows(6)->maxLength(MailTemplateSaver::LIMITS['outro']),
        ];

        // LP-26: an offer would turn the service reminder into advertising.
        if ($key === MailTemplateKey::PointsExpiring) {
            array_unshift($fields, TextEntry::make('points_warning')->hiddenLabel()->state(__('loyalty.reminder.template_warning')));
        }

        if ($key?->isAdvertising()) {
            $fields[] = Textarea::make('telegram_body')->label(__('mail_templates.fields.telegram_body'))->rows(4)->maxLength(MailTemplateSaver::LIMITS['telegram_body']);
        }

        return $schema->statePath('data')->components($fields)->disabled(fn (): bool => ! $this->mayUpdate());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label(__('mail_templates.actions.save'))
                ->visible(fn (): bool => $this->mayUpdate())
                ->action(fn () => $this->save()),
            Action::make('preview')
                ->label(__('mail_templates.actions.preview'))
                ->color('gray')
                ->modalWidth('4xl')
                ->modalSubmitAction(false)
                ->modalContent(fn (): View => $this->previewView()),
            Action::make('sendToMe')
                ->label(__('mail_templates.actions.send_to_me'))
                ->color('gray')
                ->visible(fn (): bool => $this->mayUpdate())
                ->action(function (): void {
                    $this->guarded(function (User $actor, MailTemplateKey $key): void {
                        $data = $this->form->getState();

                        try {
                            $telegram = app(MailTemplateTester::class)->send($actor, $key, $data);
                        } catch (AuthorizationException|ValidationException $e) {
                            throw $e;
                        } catch (Throwable $e) {
                            report(MailDeliveryException::sanitize($e, anyAddress: true));
                            Notification::make()->danger()->title(__('mail_templates.sample.failed'))->send();

                            return;
                        }

                        Notification::make()->success()->title(__($telegram ? 'mail_templates.sample.sent_both' : 'mail_templates.sample.sent'))->send();
                    });
                }),
            Action::make('revert')
                ->label(__('mail_templates.actions.revert'))
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(__('help_actions.content.mail_revert'))
                ->visible(fn (): bool => $this->mayUpdate() && $this->row()?->previous !== null)
                ->action(function (): void {
                    $this->guarded(function (User $actor, MailTemplateKey $key): void {
                        app(MailTemplateSaver::class)->revert($actor, $key);
                        $this->loadTexts();
                        Notification::make()->success()->title(__('mail_templates.saved'))->send();
                    });
                }),
            Action::make('resetStandard')
                ->label(__('mail_templates.actions.reset'))
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('help_actions.content.mail_reset'))
                ->visible(fn (): bool => $this->mayUpdate() && $this->row() !== null)
                ->action(function (): void {
                    $this->guarded(function (User $actor, MailTemplateKey $key): void {
                        app(MailTemplateSaver::class)->reset($actor, $key);
                        $this->loadTexts();
                        Notification::make()->success()->title(__('mail_templates.saved'))->send();
                    });
                }),
        ];
    }

    public function save(): void
    {
        $this->guarded(function (User $actor, MailTemplateKey $key): void {
            $row = app(MailTemplateSaver::class)->save($actor, $key, $this->form->getState());
            $this->loadTexts();
            Notification::make()->success()->title(__('mail_templates.saved'))->send();

            $written = implode("\n", array_map(fn (string $field): string => (string) $row->getAttribute($field), app(MailTemplateSaver::class)->fields($key)));

            if ($key->isAdvertising() && preg_match(AdTexts::PROMO_VARIABLE, $written) === 1) {
                Notification::make()->warning()->title(__('mail_templates.promo_variable_warning'))->persistent()->send();
            }
        });
    }

    /**
     * @return array<string, string> variable => description
     */
    public function variables(): array
    {
        $names = app(MailTemplateCatalog::class)->variables($this->templateKey());

        return array_combine($names, array_map(fn (string $name): string => __('mail_templates.variables.'.$name), $names));
    }

    /**
     * @return array<string, string> key => status label, for «Статус изменён»
     */
    public function statusOptions(): array
    {
        $options = [];

        foreach (MailTemplateKey::cases() as $case) {
            if ($case->isStatus()) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }

    public function templateKey(): MailTemplateKey
    {
        return MailTemplateKey::tryFrom($this->key) ?? abort(404);
    }

    public function isAdvertising(): bool
    {
        return $this->templateKey()->isAdvertising();
    }

    public function fellBack(): bool
    {
        return $this->row()?->fallback_at !== null;
    }

    private function row(): ?MailTemplate
    {
        return MailTemplate::query()->where('key', $this->key)->first();
    }

    private function mayUpdate(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(MailTemplateSaver::class)->may($user, $this->templateKey(), 'update');
    }

    private function authorizeKey(): void
    {
        $user = auth()->user();
        // ET-01: a service letter has no page while the editor is off.
        abort_if(! $this->templateKey()->isAdvertising() && ! app(ReengagementSettings::class)->mail_templates_enabled, 404);
        abort_unless($user instanceof User && app(MailTemplateSaver::class)->may($user, $this->templateKey()), 403);
    }

    private function loadTexts(): void
    {
        $row = $this->row();
        $this->form->fill([
            'subject' => $row?->subject,
            'intro' => $row?->intro,
            'outro' => $row?->outro,
            'telegram_body' => $row?->telegram_body,
        ]);
    }

    private function previewView(): View
    {
        $this->authorizeKey();
        $key = $this->templateKey();
        $html = null;
        $subject = '';
        $errors = [];

        try {
            $draft = app(MailTemplateSaver::class)->validate($key, (array) $this->data);
            $mail = app(MailTemplateDemo::class)->mailable($key, $draft);
            $html = $mail->render();
            $subject = method_exists($mail, 'envelope') ? (string) $mail->envelope()->subject : '';
        } catch (ValidationException $e) {
            $errors = array_merge(...array_values($e->errors()));
        } catch (Throwable $e) {
            report($e);
            $errors = [__('mail_templates.errors.preview')];
        }

        return view('filament.pages.partials.mail-preview', ['html' => $html, 'subject' => $subject, 'errors_' => $errors]);
    }

    /**
     * @param  callable(User, MailTemplateKey): void  $callback
     */
    private function guarded(callable $callback): void
    {
        $this->authorizeKey();
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            $callback($actor, $this->templateKey());
        } catch (AuthorizationException $e) {
            Notification::make()->danger()->title($e->getMessage() !== '' ? $e->getMessage() : __('reengagement.forbidden'))->send();
        } catch (ValidationException $e) {
            $messages = [];

            foreach ($e->errors() as $field => $list) {
                $messages['data.'.preg_replace('/^data\./', '', $field)] = $list;
            }

            throw ValidationException::withMessages($messages);
        }
    }
}
