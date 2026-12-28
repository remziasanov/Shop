<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\CookieConsentSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\CookieConsentRequest;
use App\Services\Consent\ConsentState;
use App\Services\Consent\CookieChoice;
use App\Services\Consent\CookieConsentService;
use App\Services\Content\MenuService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * CK-06, CK-07: saving the cookie choice and the «Настройки cookie» page. Both exist only in the mode with categories.
 */
final class CookieConsentController extends Controller
{
    public function __construct(
        private readonly ConsentState $state,
        private readonly CookieConsentService $consents,
    ) {}

    public function show(MenuService $menus): Response
    {
        abort_unless($this->state->choiceMode(), 404);

        $view = view('storefront.cookie-settings', [
            'choice' => $this->state->choice(),
            'expiresAt' => $this->state->expiresAt(),
            'policyUrl' => $menus->all()['privacy']['url'] ?? null,
        ]);

        return response($view)->header('Cache-Control', 'no-store, private');
    }

    /**
     * The banner: a plain form is sent back to the page, the script gets JSON.
     */
    public function store(CookieConsentRequest $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->state->choiceMode(), 404);

        $result = $this->save($request, CookieConsentSource::Banner);
        $choice = $result['choice'];

        if ($request->expectsJson()) {
            $response = response()->json([
                'analytics' => $choice->analytics,
                'marketing' => $choice->marketing,
                'metrika' => $this->consents->counter($choice),
            ]);
        } else {
            $response = redirect()->to($this->back($request));
        }

        foreach ($result['cookies'] as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    /**
     * The form of the settings page.
     */
    public function storeFromPage(CookieConsentRequest $request): RedirectResponse
    {
        abort_unless($this->state->choiceMode(), 404);

        $result = $this->save($request, CookieConsentSource::Page);
        $response = redirect()->route('cookie-settings')->with('cookie_saved', true);

        foreach ($result['cookies'] as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    /**
     * @return array{choice: CookieChoice, cookies: list<Cookie>}
     */
    private function save(CookieConsentRequest $request, CookieConsentSource $source): array
    {
        return $this->consents->save($request->button(), $request->boolean('analytics'), $request->boolean('marketing'), $source, $request);
    }

    /**
     * The page the form was sent from, only an address of this site.
     */
    private function back(CookieConsentRequest $request): string
    {
        $parts = parse_url((string) $request->headers->get('referer'));

        if (! is_array($parts) || ($parts['host'] ?? null) !== $request->getHost() || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            return route('home');
        }

        return url('/'.ltrim($parts['path'] ?? '', '/\\').(isset($parts['query']) ? '?'.$parts['query'] : ''));
    }
}
