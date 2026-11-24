<?php

declare(strict_types=1);

namespace App\Automation;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class AdvanceRunHandler
{
    public function __construct(private Engine $engine)
    {
    }

    public function __invoke(AdvanceRun $message): void
    {
        $this->engine->advance($message->runId);
    }
}
