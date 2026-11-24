<?php

declare(strict_types=1);

namespace App\Hosting\DbAdmin;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Development only: in production the edge validates the token hash and forwards `/dbadmin/<token>/` into the cell. Without an edge
 * (`scripts/dev.sh`) this shows a notice instead of a 404. Outside dev/test the route does not answer.
 */
final class DbAdminDevRelay
{
    public function __construct(private readonly DatabaseAdminSessions $sessions, #[Autowire('%kernel.environment%')] private readonly string $environment)
    {
    }

    #[Route('/dbadmin/{token}/', name: 'dbadmin_dev_relay', requirements: ['token' => '[A-Za-z0-9_-]{32,128}'], methods: ['GET'])]
    public function __invoke(string $token): Response
    {
        $session = in_array($this->environment, ['dev', 'test'], true) ? $this->sessions->find($token) : null;
        if ($session === null) {
            return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
        }
        $tool = $session->getTool() === 'phpmyadmin' ? 'phpMyAdmin' : 'Adminer';
        $html = '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title>'.$tool.'</title>'
            .'<style>body{font:16px/1.5 system-ui,sans-serif;max-width:36rem;margin:15vh auto;padding:0 16px;color:#1f2937}</style></head><body>'
            .'<h1>'.$tool.' (Entwicklungsmodus)</h1>'
            .'<p>'.$tool.' läuft auf dem echten Server in der Zelle der Datenbank; im Entwicklungsmodus wird das nur simuliert.</p>'
            .'<p>Die Sitzung ist gültig: '.($session->isReadOnly() ? 'nur lesen' : 'lesen und schreiben').', bis '.$session->getExpiresAt()->format('H:i').' Uhr.</p>'
            .'</body></html>';

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'"]);
    }
}
