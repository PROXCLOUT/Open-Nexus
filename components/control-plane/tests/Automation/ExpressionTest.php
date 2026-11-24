<?php

declare(strict_types=1);

namespace App\Tests\Automation;

use App\Automation\Expression;
use App\Automation\Redact;
use App\Automation\Template;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Conditions only compare data, templates only look data up: nothing in them can run. */
final class ExpressionTest extends TestCase
{
    private const CONTEXT = [
        'trigger' => ['type' => 'event', 'eventKey' => 'service.health_failed', 'params' => ['service' => 'shop', 'count' => 3, 'tags' => ['a', 'b'], 'ok' => false, 'serviceId' => '01X']],
        'steps' => ['diagnose' => ['status' => 'succeeded', 'output' => ['severity' => 'critical', 'findings' => []]]],
    ];

    /** @return iterable<string, array{string, bool}> */
    public static function cases(): iterable
    {
        yield 'equality' => ["trigger.params.service == 'shop'", true];
        yield 'inequality' => ["trigger.params.service != 'shop'", false];
        yield 'numbers compare as numbers' => ['trigger.params.count > 2 and trigger.params.count <= 3', true];
        yield 'in list' => ["trigger.params.service in ['shop', 'blog']", true];
        yield 'in text' => ["'ealth' in trigger.eventKey", true];
        yield 'not and parentheses' => ["not (trigger.params.ok or trigger.params.count < 1)", true];
        yield 'step output' => ["steps.diagnose.output.severity == 'critical'", true];
        yield 'missing path is null' => ['steps.other.output.x == null', true];
        yield 'missing path is not greater' => ['steps.other.output.x > 1', false];
        yield 'empty list is false' => ['steps.diagnose.output.findings', false];
        yield 'or' => ["trigger.params.service == 'x' or trigger.params.count == 3", true];
    }

    #[DataProvider('cases')]
    public function testEvaluates(string $expression, bool $expected): void
    {
        self::assertSame($expected, Expression::evaluate($expression, self::CONTEXT));
    }

    /** @return iterable<string, array{string}> */
    public static function rejected(): iterable
    {
        yield 'function call' => ['system("id") == 1'];
        yield 'unknown root' => ['env.PATH == "x"'];
        yield 'assignment' => ['trigger.params.count = 1'];
        yield 'dollar variable' => ['$x == 1'];
        yield 'unterminated string' => ["trigger.params.service == 'shop"];
        yield 'missing paren' => ['(trigger.params.count == 1'];
        yield 'trailing token' => ['trigger.params.count == 1 2'];
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('trigger.params.a == 1 and ', 40).'true'];
        yield 'deep nesting' => [str_repeat('(', 40).'true'.str_repeat(')', 40)];
    }

    #[DataProvider('rejected')]
    public function testRejectsAnythingThatIsNotAComparison(string $expression): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Expression::validate($expression);
    }

    public function testTemplateKeepsTypeForAWholePlaceholderAndSubstitutesText(): void
    {
        $ctx = self::CONTEXT;
        self::assertSame(3, Template::resolve('{{trigger.params.count}}', $ctx));
        self::assertSame('Service shop failed 3 times', Template::resolve('Service {{ trigger.params.service }} failed {{trigger.params.count}} times', $ctx));
        self::assertSame(['id' => '01X', 'n' => 3], Template::resolve(['id' => '{{trigger.params.serviceId}}', 'n' => '{{trigger.params.count}}'], $ctx));
        self::assertNull(Template::resolve('{{trigger.params.nothing}}', $ctx)); // a whole placeholder of nothing is null
        self::assertSame('x--y', Template::resolve('x-{{trigger.params.nothing}}-{{steps.none.output}}y', $ctx)); // inside text it is empty
    }

    public function testTemplateNeverEvaluatesAnything(): void
    {
        $ctx = self::CONTEXT;
        foreach (['{{ system("id") }}', '{{ trigger.params.service . "x" }}', '{{ 1+1 }}', '${trigger.params.service}', '{{trigger.params.service | shell}}'] as $text) {
            self::assertSame($text, Template::resolve($text, $ctx), 'left as it is: '.$text);
        }
        self::assertSame(['placeholder_unknown'], Template::problems('{{ env.SECRET }}'));
        self::assertSame(['secret_unsupported'], Template::problems(['h' => '{{secret:TOKEN}}']));
        self::assertSame([], Template::problems('{{trigger.params.x}} and {{steps.a.output.b}}'));
    }

    public function testRunRecordsRedactSecrets(): void
    {
        $out = Redact::data(['url' => 'https://u:pw@example.com/x?token=abc123&a=1', 'headers' => ['Authorization' => 'Bearer abcdefghijkl', 'X-Api-Key' => 'k'], 'text' => 'key whsec_abcdef0123456789 ok', 'n' => 1]);
        self::assertSame('***', $out['headers']['Authorization']);
        self::assertSame('***', $out['headers']['X-Api-Key']);
        self::assertStringNotContainsString('pw@', $out['url']);
        self::assertStringNotContainsString('abc123', $out['url']);
        self::assertStringNotContainsString('whsec_abcdef', $out['text']);
        self::assertSame(1, $out['n']);
        self::assertTrue(Redact::data(['big' => str_repeat('x', 4000), 'more' => array_fill(0, 100, str_repeat('y', 4000))])['truncated'] ?? false);
    }
}
