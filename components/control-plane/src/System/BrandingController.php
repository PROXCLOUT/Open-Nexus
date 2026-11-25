<?php

declare(strict_types=1);

namespace App\System;

use App\Api\ApiController;
use App\Api\Op;
use App\System\Settings\SettingsEngine;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `GET /branding`: what the sign-in page may show without a session. Only the public fields of the settings section `general` (product name, logo,
 * accent colour, support contact, legal links, default language) and whether self-registration is offered. Never an internal value.
 */
final class BrandingController extends ApiController
{
    /** Self-registration (`/signup*`) is a Beta feature (backlog B1): the flag stays false while the operations answer 501 */
    private const SIGNUP_AVAILABLE = false;

    public function __construct(private readonly SettingsEngine $settings)
    {
    }

    #[Op('GET', '/branding', 'getPublicBranding', 'public')]
    public function show(): JsonResponse
    {
        $general = $this->settings->read('general');
        $branding = is_array($general['branding'] ?? null) ? $general['branding'] : [];
        $contact = is_array($branding['supportContact'] ?? null) ? $branding['supportContact'] : [];
        $locale = (string) ($general['defaultLocale'] ?? 'de');

        return $this->json([
            'productName' => is_string($branding['productName'] ?? null) && $branding['productName'] !== '' ? $branding['productName'] : 'OpenNexus',
            'logoUrl' => self::https($branding['logoUrl'] ?? null),
            'accentColor' => is_string($branding['accentColor'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $branding['accentColor']) === 1 ? $branding['accentColor'] : null,
            'supportContact' => [
                'email' => is_string($contact['email'] ?? null) && filter_var($contact['email'], FILTER_VALIDATE_EMAIL) !== false ? $contact['email'] : null,
                'url' => self::https($contact['url'] ?? null),
                'phone' => is_string($contact['phone'] ?? null) ? mb_substr($contact['phone'], 0, 40) : null,
            ],
            'imprintUrl' => self::https($branding['imprintUrl'] ?? null),
            'privacyUrl' => self::https($branding['privacyUrl'] ?? null),
            'termsUrl' => self::https($branding['termsUrl'] ?? null),
            'defaultLocale' => in_array($locale, ['de', 'en', 'fr', 'es'], true) ? $locale : 'de',
            'selfServiceSignup' => self::SIGNUP_AVAILABLE && $this->settings->value('customerDefaults', 'selfServiceSignup') === true,
        ]);
    }

    private static function https(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}
