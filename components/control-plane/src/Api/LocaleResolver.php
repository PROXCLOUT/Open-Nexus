<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

final readonly class LocaleResolver
{
    public const LOCALES = ['de', 'en', 'fr', 'es'];

    public function __construct(private Security $security)
    {
    }

    /** User profile, then Accept-Language, then `de` */
    public function resolve(Request $request): string
    {
        $user = $this->security->getUser();
        if ($user instanceof User && in_array($user->getLocale(), self::LOCALES, true)) {
            return $user->getLocale();
        }

        return $request->getPreferredLanguage(self::LOCALES) ?? 'de';
    }
}
