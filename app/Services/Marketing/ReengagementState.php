<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\DB;

/**
 * Writes the settings fields only services write (NF-115). The write waits for the commit of the surrounding
 * transaction: the settings cache is updated by the save itself and would otherwise keep a rolled-back value.
 */
final class ReengagementState
{
    /**
     * @param  array<string, mixed>  $fields  property => value
     */
    public function write(array $fields): void
    {
        DB::afterCommit(function () use ($fields): void {
            $settings = app(ReengagementSettings::class);
            $settings->refresh();

            foreach ($fields as $property => $value) {
                $settings->{$property} = $value;
            }

            $settings->save();
        });
    }
}
