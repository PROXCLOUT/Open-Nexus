<?php

declare(strict_types=1);

namespace App\Console;

use App\Billing\BillingDunning;
use App\Billing\BillingException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The regular billing run (a timer calls it every few minutes): the planned reconciliation with the provider when due, then the dunning clock
 * (reminders, notice, active check, suspension). Does nothing while the connector is switched off.
 */
#[AsCommand('nexus:billing:run', 'Reconcile with the billing provider when due, then run the dunning clock')]
final readonly class BillingRunCommand
{
    public function __construct(private BillingDunning $dunning, private \App\Module\Modules $modules)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->modules->enabled(\App\Module\Modules::BILLING)) {
            $io->writeln('Module switched off, nothing to do.'); // HP-10: a disabled module runs no background work

            return 0;
        }
        try {
            if ($this->dunning->reconcileDue()) {
                $io->writeln('reconcile '.json_encode($this->dunning->reconcile()));
            }
        } catch (BillingException $e) {
            $io->writeln('reconcile failed: '.$e->errorCode);
        } catch (\App\Api\ProblemException) {
            return 0; // connector off
        }
        $io->writeln('dunning '.json_encode($this->dunning->run()));

        return 0;
    }
}
