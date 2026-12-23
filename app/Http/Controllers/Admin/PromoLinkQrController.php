<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\PromoQrFormat;
use App\Enums\PromoQrTarget;
use App\Models\PromoLink;
use App\Services\Promo\PromoLinkQr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Download of a promo link QR code (PM-31): `promo_links.view`, always an attachment, never cached. A size or target
 * outside the allowed values answers 422.
 */
final class PromoLinkQrController
{
    public function __invoke(Request $request, PromoLink $promoLink, string $format, PromoLinkQr $qr): Response
    {
        Gate::authorize('view', $promoLink);

        $format = PromoQrFormat::from($format);

        $size = $request->query('size', (string) PromoLinkQr::DEFAULT_SIZE);
        abort_unless(is_string($size) && in_array($size, array_map(strval(...), PromoLinkQr::SIZES), true), 422);

        $target = $request->query('target', PromoQrTarget::Site->value);
        $target = is_string($target) ? PromoQrTarget::tryFrom($target) : null;
        abort_if($target === null, 422);

        $url = $qr->url($promoLink, $target);
        abort_if($url === null, 422);

        $name = 'qr-'.preg_replace('/[^A-Za-z0-9-]+/', '_', $promoLink->slug).'.'.$format->value;

        return response($qr->render($url, $format, (int) $size), 200, [
            'Content-Type' => $format->contentType(),
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
