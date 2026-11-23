<?php

declare(strict_types=1);

namespace App\Console;

use App\Reconcile\Reconciler;
use App\Security\TokenService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('nexus:reconcile', 'Compare desired cells with nexusd and report drift; purge expired API tokens')]
final readonly class ReconcileCommand
{
    public function __construct(private Reconciler $reconciler, private TokenService $tokens)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->tokens->purgeExpired();
        $drift = $this->reconciler->reconcile();
        $io->writeln($drift === 0 ? 'No drift.' : "{$drift} cell(s) drifting.");

        return 0;
    }
}
