<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Entity\MailWebmailSession;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Development only (pattern: `DbAdminDevRelay`): in production the edge checks the token hash and forwards `/webmail/<token>/` to Roundcube in
 * the mail cell. Without an edge (`scripts/dev.sh`) this shows a notice instead of a 404. Outside dev/test the route does not answer.
 * It does not redeem the token: the one-time sign-in belongs to the plugin in the mail cell.
 */
final class WebmailDevRelay
{
    public function __construct(private readonly EntityManagerInterface $em, #[Autowire('%kernel.environment%')] private readonly string $environment)
    {
    }

    #[Route('/webmail/{token}/', name: 'webmail_dev_relay', requirements: ['token' => '[A-Za-z0-9_-]{32,128}'], methods: ['GET'])]
    public function __invoke(string $token): Response
    {
        $session = in_array($this->environment, ['dev', 'test'], true) ? $this->em->getRepository(MailWebmailSession::class)->findOneBy(['tokenHash' => hash('sha256', $token)]) : null;
        if ($session === null || !$session->isUsable()) {
            return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
        }
        $html = '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title>Webmail</title>'
            .'<style>body{font:16px/1.5 system-ui,sans-serif;max-width:36rem;margin:15vh auto;padding:0 16px;color:#1f2937}</style></head><body>'
            .'<h1>Webmail (Entwicklungsmodus)</h1>'
            .'<p>Das Webmail (Roundcube mit Kalender und Kontakten) läuft auf dem echten Server in der Mail-Zelle; im Entwicklungsmodus wird das nur simuliert.</p>'
            .'<p>Die Einmal-Anmeldung ist gültig bis '.$session->getExpiresAt()->format('H:i:s').' Uhr.</p>'
            .'</body></html>';

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'"]);
    }
}
