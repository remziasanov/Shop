<?php

declare(strict_types=1);

use App\Services\B2b\Credit\CreditDebt;
use Illuminate\Support\Facades\File;

it('uses no floating point for the money of the deferred payment (NF-180)', function (): void {
    $files = [...File::allFiles(app_path('Services/B2b/Credit')), new SplFileInfo(app_path('Filament/Pages/Debts.php'))];
    expect(count($files))->toBeGreaterThan(5);

    foreach ($files as $file) {
        $code = '';

        // Comments and string literals (the SQL with its ROUND) are not PHP arithmetic.
        foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        expect($code)->not->toMatch('/\(float\)|\(double\)|floatval|\bround\s*\(/i', $file->getFilename());
    }
});

it('reads an SQL sum as integer kopecks from what both databases return (CR-03)', function (mixed $value, int $expected): void {
    expect(CreditDebt::kopecks($value))->toBe($expected);
})->with([
    [null, 0], [0, 0], [400030, 400030], [400030.0, 400030], ['400030', 400030], ['400030.0000', 400030], [999999999999.0, 999999999999],
]);
