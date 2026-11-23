<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\EventCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** contracts/events.md, the catalog in code and the four dictionaries stay in step. */
final class EventCatalogTest extends TestCase
{
    private const DOC_ONLY = ['automation.message']; // sent by the automation engine (Phase 3), no catalog row yet

    /** @return list<string> event keys of the first column of the tables in events.md */
    private function documented(): array
    {
        // a row may name two events: | `mfa.enabled` / `mfa.disabled` |
        preg_match_all('/^\| `([a-z_]+\.[a-z_.]+)`(?: \/ `([a-z_]+\.[a-z_.]+)`)? \|/m', file_get_contents(dirname(__DIR__, 4).'/contracts/events.md'), $m);

        return array_values(array_unique(array_filter([...$m[1], ...$m[2]])));
    }

    public function testEveryDocumentedEventIsInTheCatalogAndViceVersa(): void
    {
        $documented = array_diff($this->documented(), self::DOC_ONLY);

        self::assertEqualsCanonicalizing($documented, EventCatalog::keys());
    }

    public function testEventsWithAnAudienceHaveATextInAllFourLanguages(): void
    {
        foreach (['de', 'en', 'fr', 'es'] as $locale) {
            $texts = Yaml::parseFile(dirname(__DIR__, 2)."/translations/messages.{$locale}.yaml");
            foreach (EventCatalog::keys() as $key) {
                if (EventCatalog::audiences($key) !== []) {
                    self::assertArrayHasKey("notification.{$key}.subject", $texts, "{$locale}: {$key}");
                    self::assertArrayHasKey("notification.{$key}.body", $texts, "{$locale}: {$key}");
                }
            }
        }
    }

    public function testGermanAndEnglishDictionariesHaveTheSameKeys(): void
    {
        $de = Yaml::parseFile(dirname(__DIR__, 2).'/translations/messages.de.yaml');
        $en = Yaml::parseFile(dirname(__DIR__, 2).'/translations/messages.en.yaml');

        self::assertSame([], array_diff_key($de, $en));
        self::assertSame([], array_diff_key($en, $de));
    }

    public function testLinksAreFilledFromTheIds(): void
    {
        self::assertSame('/services/01X', EventCatalog::link('service.deployed', ['serviceId' => '01X', 'subscriptionId' => '01Y']));
        self::assertSame('/system/updates', EventCatalog::link('update.available', []));
    }
}
