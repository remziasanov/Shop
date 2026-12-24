<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Home\HomePageRenderer;
use App\Services\Seo\SeoBuilder;
use Illuminate\Contracts\View\View;

class HomeController extends Controller
{
    public function __invoke(HomePageRenderer $renderer, SeoBuilder $seo): View
    {
        $page = $renderer->page();
        $data = ['blocksHtml' => $page['html'], 'preloadImages' => $page['preload']];

        // PB-14: without FAQ blocks the layout builds the meta tags of the home page itself.
        if ($page['faq'] !== []) {
            $data['seo'] = $seo->withFaq($seo->home(), $page['faq']);
        }

        return view('storefront.home', $data);
    }
}
