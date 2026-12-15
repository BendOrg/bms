<?php

namespace Modules\Core\TwoStep;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Modules\Core\Security\SecurityConfig;
use PragmaRX\Google2FA\Google2FA;

/** Authenticator-app codes: making a secret, its QR code, and checking a typed code. */
class Authenticator
{
    public function __construct(private readonly Google2FA $google2fa) {}

    public function newSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function qrCodeSvg(string $email, string $secret): string
    {
        $url = $this->google2fa->getQRCodeUrl('Bend BMS', $email, $secret);
        $writer = new Writer(new ImageRenderer(new RendererStyle(200), new SvgImageBackEnd));

        return $writer->writeString($url);
    }

    /** The accepted time step, or null. A step at or below $lastStep is refused. */
    public function acceptedStep(string $secret, string $code, ?int $lastStep): ?int
    {
        $code = str_replace(' ', '', $code);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }

        // The library returns true, not the step, when the old step is null; -1 means "none yet".
        $step = $this->google2fa->verifyKeyNewer($secret, $code, $lastStep ?? -1, SecurityConfig::int('two_step_window'));

        return $step === false ? null : (int) $step;
    }
}
