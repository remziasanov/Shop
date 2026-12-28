<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Users\StaffTwoFactor;
use Illuminate\Console\Command;

/**
 * TF-14 (3): the last way back in for the only administrator. Run on the server over SSH.
 */
class TwoFactorResetCommand extends Command
{
    protected $signature = 'shop:2fa-reset {email? : E-mail of the staff member} {--all : Reset everyone} {--force : Do not ask}';

    protected $description = 'Reset the second step of the staff sign-in (TF-14)';

    public function handle(StaffTwoFactor $twoFactor): int
    {
        $email = $this->argument('email');
        $all = (bool) $this->option('all');

        if ($all) {
            $users = User::query()->orderBy('id')->get();
        } elseif (is_string($email) && $email !== '') {
            $users = User::query()->where('email', $email)->get();

            if ($users->isEmpty()) {
                $this->components->error(__('security.console.not_found'));

                return self::FAILURE;
            }
        } else {
            $this->components->error(__('security.console.need_target'));

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirmed($all, (string) $email)) {
            $this->components->warn(__('security.console.cancelled'));

            return self::FAILURE;
        }

        $done = 0;

        foreach ($users as $user) {
            $done += $twoFactor->resetFromConsole($user, $all) ? 1 : 0;
        }

        $done === 0
            ? $this->components->warn(__('security.console.nothing'))
            : $this->components->info(__('security.console.done', ['count' => $done]));

        return self::SUCCESS;
    }

    private function confirmed(bool $all, string $email): bool
    {
        if (! $this->input->isInteractive()) {
            return false;
        }

        if ($all) {
            return trim((string) $this->ask(__('security.console.confirm_all'))) === __('security.console.confirm_word');
        }

        return $this->confirm(__('security.console.confirm_one', ['email' => $email]));
    }
}
