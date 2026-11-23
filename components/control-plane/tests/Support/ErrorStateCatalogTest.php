<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Diagnosis\Diagnoser;
use PHPUnit\Framework\TestCase;

/** N13: every error state of the code is in contracts/error-states.md, every code maps to a state or to `unknown`. */
final class ErrorStateCatalogTest extends TestCase
{
    public function testEveryStateIsDocumentedAndTheOnesOfThisModulesAreMapped(): void
    {
        preg_match_all('/^\| `([a-z_]+\.[a-z_.]+|unknown)` \|/m', file_get_contents(dirname(__DIR__, 4).'/contracts/error-states.md'), $m);
        $documented = array_diff($m[1], ['unknown']);
        $known = array_diff(Diagnoser::states(), ['unknown']);

        self::assertSame([], array_diff($known, $documented), 'states in code but not in the contract');
        // states of other areas (audit, quarantine, ai) arrive with their modules; deployment, service, domain, backup and egress must be there
        foreach ($documented as $state) {
            if (preg_match('/^(deployment|service|domain|backup|egress|node|subscription)\./', $state)) {
                self::assertContains($state, $known, "{$state} has no mapping");
            }
        }
    }

    public function testADiagnosisHasCauseEvidenceAndANextStepWithARealCall(): void
    {
        $d = Diagnoser::diagnose('deployment.restart_loop', ['restarts' => 5, 'seconds' => 60], [['source' => 'service:logs', 'time' => '2026-01-01T00:00:00Z', 'text' => 'boom']], ['serviceId' => 'S1'], ['deploymentId' => 'D1']);
        self::assertSame('error_state.deployment.restart_loop.cause', $d['causeKey']);
        self::assertSame(['rollbackService', 'POST', '/services/S1/rollback', ['deploymentId' => 'D1']], [$d['nextStep']['call']['operationId'], $d['nextStep']['call']['method'], $d['nextStep']['call']['path'], $d['nextStep']['call']['body']]);

        $unknown = Diagnoser::diagnose('something.new');
        self::assertSame(['unknown', 'help.create', null], [$unknown['state'], $unknown['nextStep']['actionId'], $unknown['nextStep']['call']]);
        self::assertSame('something.new', $unknown['evidence'][0]['text']);
    }
}
