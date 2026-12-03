<?php

declare(strict_types=1);

namespace App\Tests\Job;

use App\Entity\Job;
use App\Job\JobAction;
use App\Job\RunJobHandler;
use PHPUnit\Framework\TestCase;

/**
 * Real VPS 2026-12-03: one job action could not be created (its constructor threw), the handler kept the half-built map
 * and every later job failed with "No action for job type ...". The map is kept only when it is complete.
 */
final class RunJobHandlerActionsTest extends TestCase
{
    public function testABrokenActionDoesNotLeaveAHalfMap(): void
    {
        $broken = true;
        $actions = (function () use (&$broken) {
            yield new FirstAction();
            $broken && throw new \LogicException('NEXUS_UPDATE_PUBKEY is not set');
            yield new ProvisionAction();
        });
        $handler = (new \ReflectionClass(RunJobHandler::class))->newInstanceWithoutConstructor();
        \Closure::bind(function () use ($actions) {
            $this->actions = new class($actions) implements \IteratorAggregate {
                public function __construct(private \Closure $make)
                {
                }

                public function getIterator(): \Generator
                {
                    return ($this->make)();
                }
            };
        }, $handler, RunJobHandler::class)();
        $action = fn (string $type) => \Closure::bind(fn () => $this->action($type), $handler, RunJobHandler::class)();

        try {
            $action('subscription.provision');
            self::fail('the broken action must surface');
        } catch (\LogicException $e) {
            self::assertStringContainsString('NEXUS_UPDATE_PUBKEY', $e->getMessage());
        }
        $broken = false; // e.g. the key is set now, or the action no longer throws
        self::assertInstanceOf(ProvisionAction::class, $action('subscription.provision'));
    }
}

abstract class TestAction implements JobAction
{
    public function run(Job $job): ?array
    {
        return null;
    }

    public function failed(Job $job): void
    {
    }
}

final class FirstAction extends TestAction
{
    public static function types(): array
    {
        return ['first.type'];
    }
}

final class ProvisionAction extends TestAction
{
    public static function types(): array
    {
        return ['subscription.provision'];
    }
}
