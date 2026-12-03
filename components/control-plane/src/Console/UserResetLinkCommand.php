<?php

declare(strict_types=1);

namespace App\Console;

use App\Entity\PasswordLink;
use App\Entity\User;
use App\Identity\PasswordLinks;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Recovery from the console (root in p-panel, i.e. on the host): a one-time link to set a new password, through the same
 * flow as a reset from the panel (older links end, the new password ends every session). Real VPS 2026-12-03: the first
 * install stopped after the operator was created, and the one-time password was never shown.
 */
#[AsCommand('nexus:user:reset-link', 'Print a one-time link to set a new password (recovery from the console)')]
final readonly class UserResetLinkCommand
{
    public function __construct(private EntityManagerInterface $em, private PasswordLinks $links)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument] string $email,
        #[Option('Hours the link stays valid (1-72)')] int $hours = 1,
    ): int {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => mb_strtolower(trim($email))]);
        if ($user === null) {
            $io->error("No user {$email}.");

            return 1;
        }
        $hours = max(PasswordLink::MIN_HOURS, min(PasswordLink::DEFAULT_HOURS, $hours));
        $purpose = $user->hasPassword() ? PasswordLink::RESET : PasswordLink::INVITE;
        ['entity' => $link, 'url' => $url] = $this->links->issue($user, $purpose, null, $hours);
        $this->links->audit(($purpose === PasswordLink::INVITE ? 'invite.link' : 'password.reset').'.created', $user, null, $link, null, null, ['delivery' => 'console', 'hours' => $hours]);
        $io->writeln($url);
        $io->note("Valid for {$hours} h, once. Older links of {$email} no longer work.");

        return 0;
    }
}
