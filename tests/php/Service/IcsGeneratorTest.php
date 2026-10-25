<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Service;

use DateTime;
use DateTimeZone;
use SilverShop\Courses\Service\IcsGenerator;
use SilverStripe\Dev\SapphireTest;

/**
 * Pure (no-DB) coverage for the net-new iCalendar primitive: VEVENT assembly, the VCALENDAR envelope, RFC 5545
 * TEXT escaping, line folding and UTC timestamp formatting.
 */
class IcsGeneratorTest extends SapphireTest
{
    protected $usesDatabase = false;

    private IcsGenerator $ics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ics = new IcsGenerator();
    }

    public function testFormatUtcConvertsToZulu(): void
    {
        $dt = new DateTime('2026-11-12 19:00:00', new DateTimeZone('UTC'));
        $this->assertSame('20261112T190000Z', $this->ics->formatUtc($dt));
    }

    public function testFormatUtcConvertsFromOffsetZone(): void
    {
        // 19:00 in Amsterdam (UTC+1 in November) is 18:00 UTC.
        $dt = new DateTime('2026-11-12 19:00:00', new DateTimeZone('Europe/Amsterdam'));
        $this->assertSame('20261112T180000Z', $this->ics->formatUtc($dt));
    }

    public function testTextEscaping(): void
    {
        $this->assertSame('a\\,b\\;c', $this->ics->text('a,b;c'));
        $this->assertSame('line1\\nline2', $this->ics->text("line1\nline2"));
        $this->assertSame('back\\\\slash', $this->ics->text('back\\slash'));
    }

    public function testFoldWrapsLongLines(): void
    {
        $line = str_repeat('x', 200);
        $folded = $this->ics->fold($line);

        $this->assertStringContainsString("\r\n ", $folded);
        // Unfolding (strip CRLF + the single leading space) must restore the original octets.
        $this->assertSame($line, str_replace("\r\n ", '', $folded));
    }

    public function testFoldLeavesShortLinesUntouched(): void
    {
        $this->assertSame('SUMMARY:Short', $this->ics->fold('SUMMARY:Short'));
    }

    public function testGenerateEventContainsCoreProperties(): void
    {
        $event = $this->ics->generateEvent([
            'uid' => 'abc@example.com',
            'summary' => 'Pottery, beginners',
            'description' => 'Bring an apron',
            'location' => 'Studio 1',
            'start' => new DateTime('2026-11-12 19:00:00', new DateTimeZone('UTC')),
            'end' => new DateTime('2026-11-12 21:00:00', new DateTimeZone('UTC')),
            'timestamp' => new DateTime('2026-10-01 10:00:00', new DateTimeZone('UTC')),
        ]);

        $this->assertStringContainsString('BEGIN:VEVENT', $event);
        $this->assertStringContainsString('END:VEVENT', $event);
        $this->assertStringContainsString('UID:abc@example.com', $event);
        $this->assertStringContainsString('DTSTART:20261112T190000Z', $event);
        $this->assertStringContainsString('DTEND:20261112T210000Z', $event);
        $this->assertStringContainsString('DTSTAMP:20261001T100000Z', $event);
        // Comma in the summary must be escaped.
        $this->assertStringContainsString('SUMMARY:Pottery\\, beginners', $event);
        $this->assertStringContainsString('LOCATION:Studio 1', $event);
    }

    public function testGenerateEventRequiresStart(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ics->generateEvent(['summary' => 'No start']);
    }

    public function testGenerateEventOmitsOptionalProperties(): void
    {
        $event = $this->ics->generateEvent([
            'uid' => 'x',
            'summary' => 'Minimal',
            'start' => new DateTime('2026-01-01 09:00:00', new DateTimeZone('UTC')),
        ]);

        $this->assertStringNotContainsString('DTEND:', $event);
        $this->assertStringNotContainsString('LOCATION:', $event);
        $this->assertStringNotContainsString('URL:', $event);
    }

    public function testWrapProducesValidCalendarEnvelope(): void
    {
        $event = $this->ics->generateEvent([
            'uid' => 'x',
            'summary' => 'Wrapped',
            'start' => new DateTime('2026-01-01 09:00:00', new DateTimeZone('UTC')),
        ]);
        $cal = $this->ics->wrap($event);

        $this->assertStringStartsWith('BEGIN:VCALENDAR', $cal);
        $this->assertStringContainsString('VERSION:2.0', $cal);
        $this->assertStringContainsString('PRODID:', $cal);
        $this->assertStringContainsString('BEGIN:VEVENT', $cal);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $cal);
        // CRLF line endings throughout.
        $this->assertStringContainsString("\r\n", $cal);
    }
}
