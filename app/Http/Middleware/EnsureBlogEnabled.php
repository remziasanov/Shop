<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Settings\ContentSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * BL-01: every blog route answers 404 while the blog is off, before any blog table is read.
 */
class EnsureBlogEnabled
{
    public function __construct(private readonly ContentSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->settings->blog_enabled, 404);

        return $next($request);
    }
}
