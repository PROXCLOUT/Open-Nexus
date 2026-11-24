<?php

declare(strict_types=1);

namespace App\Console;

use App\Notification\DigestSender;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:notifications:digest', 'Send the daily/weekly notification digests that are due (run every 15 minutes)')]
final readonly class NotificationDigestCommand
{
    public function __construct(private DigestSender $digests)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->writeln($this->digests->run().' digest(s) sent.');

        return 0;
    }
}
