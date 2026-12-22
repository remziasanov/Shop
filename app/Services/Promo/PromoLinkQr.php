<?php

declare(strict_types=1);

namespace App\Services\Promo;

use App\Enums\PromoQrFormat;
use App\Enums\PromoQrTarget;
use App\Models\PromoLink;
use App\Services\Telegram\MiniApp\MiniAppConfig;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use GdImage;
use InvalidArgumentException;
use RuntimeException;

/**
 * QR codes of promo links (PM-28…PM-30): error correction Q, quiet zone of 4 modules, black on white, no logo. Images are
 * rendered on the fly and never stored. The address comes only from the link record and the settings.
 */
final class PromoLinkQr
{
    public const SIZES = [512, 1024, 2048];

    public const DEFAULT_SIZE = 1024;

    private const QUIET_ZONE = 4;

    public function __construct(
        private readonly PromoLinkSaver $saver,
        private readonly MiniAppConfig $miniApp,
        private readonly PromoLinkResolver $resolver,
    ) {}

    /**
     * The encoded address: `{APP_URL}/go/{slug}`, or the `startapp` link of the Mini App; null for Telegram while no bot
     * is connected (TM-08).
     */
    public function url(PromoLink $link, PromoQrTarget $target = PromoQrTarget::Site): ?string
    {
        return match ($target) {
            PromoQrTarget::Site => $this->saver->publicUrl($link->slug),
            PromoQrTarget::Telegram => $this->miniApp->startappLink('go_'.$link->slug),
        };
    }

    /**
     * Why the link would not work now (switched off, not started, expired), or null.
     */
    public function warning(PromoLink $link): ?string
    {
        $reason = $this->resolver->statusProblem($link, now());

        return $reason === null ? null : __('promo.link.reasons.'.$reason);
    }

    public function render(string $url, PromoQrFormat $format, int $size = self::DEFAULT_SIZE): string
    {
        return match ($format) {
            PromoQrFormat::Png => $this->png($url, $size),
            PromoQrFormat::Svg => $this->svg($url),
        };
    }

    /**
     * Exactly `$size` x `$size` pixels. Modules keep a whole number of pixels (sharp edges for print); the remainder of
     * the division widens the white quiet zone evenly.
     */
    public function png(string $url, int $size = self::DEFAULT_SIZE): string
    {
        if (! in_array($size, self::SIZES, true)) {
            throw new InvalidArgumentException('Unsupported QR size: '.$size);
        }

        $matrix = (new QRCode($this->options(QROutputInterface::GDIMAGE_PNG)))->addByteSegment($url)->getQRMatrix();
        $options = $this->options(QROutputInterface::GDIMAGE_PNG, [
            'returnResource' => true,
            'scale' => max(1, intdiv($size, $matrix->getSize())),
        ]);

        $code = (new QRCode($options))->renderMatrix($matrix);
        $canvas = imagecreatetruecolor($size, $size);

        if (! $code instanceof GdImage || $canvas === false) {
            throw new RuntimeException('GD could not create the QR image.');
        }

        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        $offset = intdiv($size - imagesx($code), 2);
        imagecopy($canvas, $code, $offset, $offset, 0, 0, imagesx($code), imagesy($code));

        ob_start();
        imagepng($canvas);

        return (string) ob_get_clean();
    }

    /**
     * A vector image made of two paths: no scripts, external references or embedded rasters.
     */
    public function svg(string $url): string
    {
        $options = $this->options(QROutputInterface::MARKUP_SVG, [
            'outputBase64' => false,
            'connectPaths' => true,
            'drawLightModules' => true,
        ]);

        return (string) (new QRCode($options))->addByteSegment($url)->render();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function options(string $outputType, array $extra = []): QROptions
    {
        return new QROptions($extra + [
            'outputType' => $outputType,
            'eccLevel' => EccLevel::Q,
            'addQuietzone' => true,
            'quietzoneSize' => self::QUIET_ZONE,
        ]);
    }
}
