<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;

/**
 * The outline of admin pages for «everything off looks as on main» (NF-163): visible text, fields, buttons and links,
 * without the random identifiers of Livewire. The fixtures in tests/Fixtures/stage35-baseline were made by this very
 * function on main before stage 35.
 *
 * They prove «as on main» only until the next intended change of these pages (login, users, user card, roles, menu);
 * after such a change the comparison says nothing about stage 35 any more: regenerate the files or drop the test.
 *
 * To regenerate, run this function on the code to compare with, outside the checkout (no git worktree):
 *   1. `git archive <ref> | tar -x -C <dir>`; `cp -al vendor <dir>/vendor`; copy `.env` to `<dir>`;
 *   2. copy this file to `<dir>/tests/Support/` and add a test in `<dir>/tests/Feature/` that writes each entry of
 *      `adminOutlines($this)` to `tests/Fixtures/stage35-baseline/<page>.txt` of the checkout;
 *   3. run it in `<dir>` with its own `LARAVEL_STORAGE_PATH`.
 *
 * @return array<string, string> page => outline
 */
function adminOutlines(object $test): array
{
    $test->travelTo('2027-03-01 12:00:00');
    $role = fn (SystemRole $code): int => (int) Role::query()->where('code', $code->value)->value('id');
    $admin = User::factory()->create(['name' => 'Outline Admin', 'email' => 'admin@example.test', 'role_id' => $role(SystemRole::Admin)]);
    $manager = User::factory()->create(['name' => 'Outline Manager', 'email' => 'manager@example.test', 'role_id' => $role(SystemRole::Manager)]);

    $outlines = ['login' => outlineOf((string) $test->get('/admin/login')->assertOk()->getContent(), 'body')];
    $test->actingAs($admin);

    foreach (['users' => '/admin/users', 'user-edit' => '/admin/users/'.$manager->id.'/edit', 'roles' => '/admin/roles'] as $name => $url) {
        $html = (string) $test->get($url)->assertOk()->getContent();
        $outlines[$name] = outlineOf($html, 'main');

        if ($name === 'users') {
            $outlines['menu'] = implode("\n", array_values(array_filter(
                explode("\n", outlineOf($html, 'aside')),
                fn (string $line): bool => str_starts_with($line, 'a '),
            )))."\n";
        }
    }

    return $outlines;
}

function outlineOf(string $html, string $element): string
{
    // libxml before 2.14 has no HTML5 tokenizer: an attribute name that starts with `@` (Alpine's `@click`) throws it
    // off, and it then turns the rest of the tag into made-up attributes or text. The event handlers are not part of
    // the outline, so they are taken out first: every libxml then reads the page the same way (as in A11yDom::load()).
    $html = (string) preg_replace('/\s@[\w.:-]+=(?:"[^"]*"|\'[^\']*\')/', '', $html);
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $root = $document->getElementsByTagName($element)->item(0);
    $xpath = new DOMXPath($document);
    $lines = [];

    foreach ($xpath->query('descendant::text()[not(ancestor::script or ancestor::style or ancestor::svg)] | descendant::*[self::a or self::input or self::select or self::textarea or self::button or self::form]', $root) ?: [] as $node) {
        if ($node instanceof DOMText) {
            $text = trim((string) preg_replace('/\s+/u', ' ', $node->textContent));

            if ($text !== '') {
                $lines[] = $text;
            }

            continue;
        }

        /** @var DOMElement $node */
        $line = $node->nodeName;

        foreach (['type', 'name', 'href', 'action'] as $attribute) {
            if ($node->getAttribute($attribute) !== '') {
                $line .= ' '.$attribute.'='.preg_replace(['#^https?://[^/]+#', '#/\d+(?=/|$|\?)#'], ['', '/N'], $node->getAttribute($attribute));
            }
        }

        $lines[] = $line;
    }

    return implode("\n", $lines)."\n";
}
