<?php

declare(strict_types=1);

namespace App\Services\Themes;

use App\Models\User;
use App\Settings\AppearanceSettings;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The theme of the current request: the saved one for everybody, the preview one for an authorized staff member
 * who started a preview (TH-27, TH-30). Resolved once per request.
 */
final class ActiveTheme
{
    private ?ResolvedTheme $resolved = null;

    private bool $preview = false;

    private bool $embed = false;

    private ?Request $forRequest = null;

    public function __construct(
        private readonly ThemeRegistry $themes,
        private readonly ThemeResolver $resolver,
        private readonly ThemePreview $previews,
    ) {}

    public function current(): ResolvedTheme
    {
        $request = request();

        if ($this->resolved === null || $this->forRequest !== $request) {
            $this->forRequest = $request;
            $this->resolved = $this->resolve($request);
        }

        return $this->resolved;
    }

    /**
     * Whether this request shows a staff preview (never cached, never indexed).
     */
    public function isPreview(): bool
    {
        $this->current();

        return $this->preview;
    }

    /**
     * Whether the preview was started from the admin overlay (D-210). The storefront hides its own bar only when the
     * page is also framed (Sec-Fetch-Dest: iframe), see ThemeComposer.
     */
    public function isEmbedPreview(): bool
    {
        $this->current();

        return $this->preview && $this->embed;
    }

    /**
     * The saved (public) theme.
     */
    public function saved(): ResolvedTheme
    {
        // The settings are read lazily: an error page must render even when the database is down (SF-07).
        try {
            $appearance = app(AppearanceSettings::class);
            $theme = $this->themes->findOrDefault($appearance->theme_id);

            return $this->resolver->resolve($theme, (array) ($appearance->theme_overrides[$theme->id] ?? []));
        } catch (QueryException) {
            return $this->resolver->resolve($this->themes->default());
        }
    }

    /**
     * Part of the home page cache key (TH-12): theme id and a hash of its overrides.
     */
    public function cacheKey(): string
    {
        $theme = $this->current();

        // AX-13: the cached blocks of the home page carry the pause button of the slider.
        $pause = app(AppearanceSettings::class)->a11y_slider_pause ? '-pause' : '';

        return $theme->id.'-'.ThemeCss::overridesHash($theme->overrides).$pause;
    }

    private function resolve(Request $request): ResolvedTheme
    {
        $this->preview = false;
        $this->embed = false;

        try {
            $user = $request->hasSession() ? Auth::guard('web')->user() : null;
            $state = $this->previews->state($request->hasSession() ? $request->session() : null, $user instanceof User ? $user : null);
        } catch (QueryException) {
            $state = null;
        }

        if ($state !== null) {
            $this->preview = true;
            $this->embed = $state['embed'];

            return $this->resolver->resolve($this->themes->findOrDefault($state['theme_id']), $state['overrides']);
        }

        return $this->saved();
    }
}
