<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Wire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ProblemResponder
{
    public function __construct(private TranslatorInterface $translator, private LocaleResolver $locales)
    {
    }

    /** @param array<string, scalar|null> $params */
    public function respond(Request $request, int $status, string $code, array $params = []): JsonResponse
    {
        $placeholders = [];
        foreach ($params as $name => $value) {
            $placeholders['{'.$name.'}'] = (string) $value;
        }
        $title = $this->translator->trans($code, $placeholders, 'messages', $this->locales->resolve($request));

        return new JsonResponse(
            ['type' => 'about:blank', 'status' => $status, 'title' => $title, 'code' => $code, 'params' => Wire::object($params)],
            $status,
            ['Content-Type' => 'application/problem+json'],
        );
    }
}
