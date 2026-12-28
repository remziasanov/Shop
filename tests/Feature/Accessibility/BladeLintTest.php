<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * AX-04: what one rendered response does not show, read from the sources of the storefront templates (the directories of
 * the TH-06 linter) and of the project's own admin templates.
 */

const BLADE_LINT_DIRS = ['storefront', 'components', 'livewire', 'errors', 'shared', 'admin', 'filament'];

/**
 * The start tags of a template: name, attributes, line, and the rest of the source after the tag. `>` inside quotes,
 * parentheses and `{{ }}` does not end a tag.
 *
 * @return list<array{name: string, attributes: string, line: int, rest: string}>
 */
function bladeTags(string $source): array
{
    $source = (string) preg_replace_callback(
        ['/\{\{--.*?--\}\}/s', '/<!--.*?-->/s', '/@php\b.*?@endphp/s', '/<\?php.*?\?>/s', '/<script\b.*?<\/script>/s', '/<style\b.*?<\/style>/s'],
        static fn (array $match): string => str_repeat("\n", substr_count($match[0], "\n")),
        $source,
    );
    $tags = [];
    preg_match_all('/<([a-zA-Z][\w:.-]*)(?=[\s\/>])/', $source, $matches, PREG_OFFSET_CAPTURE);

    foreach ($matches[1] as $i => [$name, $offset]) {
        $start = $offset + strlen($name);
        $length = strlen($source);
        $quote = null;
        $depth = 0;

        for ($at = $start; $at < $length; $at++) {
            $char = $source[$at];

            if ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === '}') {
                $depth--;
            } elseif ($char === '>' && $depth <= 0 && $source[$at - 1] !== '-' && $source[$at - 1] !== '=') {
                break;
            }
        }

        $tags[] = [
            'name' => strtolower($name),
            'attributes' => substr($source, $start, $at - $start),
            'line' => substr_count(substr($source, 0, $matches[0][$i][1]), "\n") + 1,
            'rest' => substr($source, $at + 1),
        ];
    }

    return $tags;
}

function bladeAttribute(string $attributes, string $name): bool
{
    return preg_match('/(?<![\w:.-])'.preg_quote($name, '/').'(?![\w:-])/', $attributes) === 1;
}

/**
 * @return list<string> problems of one template
 */
function bladeProblems(string $source): array
{
    $problems = [];

    foreach (bladeTags($source) as $tag) {
        ['name' => $name, 'attributes' => $attributes, 'line' => $line] = $tag;
        $component = str_starts_with($name, 'x-') || str_starts_with($name, 'livewire:');
        $control = in_array($name, ['button', 'a', 'input', 'select', 'textarea', 'summary', 'label', 'option'], true);
        $hidden = str_contains($attributes, 'aria-hidden="true"');
        // A click that is not «outside the window» or «on the backdrop» (Esc does that with the keyboard).
        $clickable = preg_match('/(?<![\w-])(@click|x-on:click|wire:click)((?:\.[\w-]+)*)=/', $attributes, $click) === 1
            && ! str_contains($click[2], 'outside') && ! str_contains($click[2], 'self');

        if ($clickable && ! $control && ! $component && ! $hidden
            && ! (bladeAttribute($attributes, 'role') && str_contains($attributes, 'tabindex') && preg_match('/@keydown|x-on:keydown|wire:keydown/', $attributes) === 1)) {
            $problems[] = "{$line}: click handler on <{$name}> without keyboard support";
        }

        if ($name === 'a' && preg_match('/(?<![\w-])(:|x-bind:)?href(?![\w-])/', $attributes) !== 1 && ! str_contains($attributes, '$attributes')) {
            $problems[] = "{$line}: <a> without href";
        }

        if (preg_match('/(?<![\w-])outline-none(?![\w-])/', $attributes) === 1 && ! str_contains($attributes, 'focus-visible:') && ! str_contains($attributes, 'focus:ring')) {
            $problems[] = "{$line}: outline-none without a focus-visible style";
        }

        if (in_array($name, ['button', 'a'], true) && ! str_contains($attributes, 'aria-label') && ! str_contains($attributes, 'aria-labelledby') && ! $hidden) {
            $end = strpos($tag['rest'], '</'.$name.'>');
            $inner = $end === false ? '' : substr($tag['rest'], 0, $end);
            $words = trim(strip_tags((string) preg_replace('/<svg\b.*?<\/svg>/s', '', $inner)));

            if (str_contains($inner, '<svg') && $words === '' && ! str_contains($inner, 'x-text') && ! str_contains($inner, 'x-html') && ! str_contains($inner, '@include')) {
                $problems[] = "{$line}: icon-only <{$name}> without aria-label";
            }

            if (bladeAttribute($attributes, 'title') && $words === '' && ! str_contains($inner, 'x-text')) {
                $problems[] = "{$line}: title is the only name of <{$name}>";
            }
        }

        if ($hidden && in_array($name, ['button', 'a', 'input', 'select', 'textarea'], true) && ! str_contains($attributes, 'tabindex="-1"') && ! str_contains($attributes, 'type="hidden"')) {
            $problems[] = "{$line}: aria-hidden on a focusable <{$name}>";
        }

        if (preg_match('/(?<![\w-])autofocus(?![\w-])/', $attributes) === 1 && ! str_contains($attributes, 'tabindex="-1"')) {
            $problems[] = "{$line}: autofocus outside a window";
        }
    }

    return $problems;
}

it('has no keyboard or naming problems in the templates (AX-04)', function (): void {
    $violations = [];
    $files = Finder::create()->files()->name('*.blade.php')->in(array_map(fn (string $dir): string => resource_path('views/'.$dir), BLADE_LINT_DIRS));

    foreach ($files as $file) {
        foreach (bladeProblems($file->getContents()) as $problem) {
            $violations[] = substr($file->getPathname(), strlen(base_path()) + 1).':'.$problem;
        }
    }

    expect($violations)->toBe([]);
});

it('animates nothing against «уменьшить движение» (AX-04, AX-13)', function (): void {
    $css = (string) file_get_contents(resource_path('css/app.css'));

    // One rule for every element of every stylesheet of the project switches animations and transitions off.
    expect($css)->toMatch('/@media \(prefers-reduced-motion: reduce\) \{\s*\*,\s*::before,\s*::after \{[^}]*animation-duration:[^}]*transition-duration:/s');
});

it('finds the offenders (the linter itself works, AX-04)', function (string $source, string $problem): void {
    expect(implode("\n", bladeProblems($source)))->toContain($problem);
})->with([
    ['<div @click="open = true">x</div>', 'without keyboard support'],
    ['<a class="x">y</a>', 'without href'],
    ['<input class="focus:outline-none">', 'outline-none'],
    ['<button type="button"><svg><path/></svg></button>', 'icon-only'],
    ['<button type="button" aria-hidden="true">x</button>', 'aria-hidden'],
    ['<input autofocus>', 'autofocus'],
    ['<a href="/" title="Корзина"><svg/></a>', 'only name'],
]);
