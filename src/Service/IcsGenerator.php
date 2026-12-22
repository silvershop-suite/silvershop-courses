<?php

declare(strict_types=1);

namespace SilverShop\Courses\Service;

use DateTime;
use DateTimeInterface;
use DateTimeZone;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Builds RFC 5545 iCalendar (.ics) text for course bookings — the one genuinely new primitive in the module
 * (nothing in the suite emits iCalendar). Pure and side-effect free, so the VEVENT assembly is unit-tested
 * directly; the ORM-facing helpers read the session snapshot frozen onto the order line.
 *
 * Times are emitted in UTC (the `...Z` form), which every calendar client reads unambiguously.
 */
class IcsGenerator
{
    use Injectable;
    use Configurable;

    private static string $prodid = '-//SilverShop//Courses//EN';

    /**
     * Build a complete VCALENDAR for one booked order line, or null when the line carries no session snapshot.
     */
    public function forOrderItem(OrderItem $item): ?string
    {
        $event = $this->eventDataForItem($item, $item->hasMethod('PaidJoinLink') ? $item->PaidJoinLink() : '');
        if ($event === null) {
            return null;
        }

        return $this->wrap($this->generateEvent($event));
    }

    /**
     * Build a VCALENDAR containing one VEVENT per course line on the order (so a multi-course booking yields one
     * downloadable calendar with every date). Returns null when the order books no sessions.
     */
    public function forOrder(Order $order): ?string
    {
        $events = [];
        // Asked of this order: while it is being paid, the one in the database (that a line would ask) isn't yet.
        $isPaid = $order->IsPaid();
        foreach ($order->Items() as $item) {
            $joinLink = $isPaid && $item->hasMethod('CurrentJoinLink') ? $item->CurrentJoinLink() : '';
            $event = $this->eventDataForItem($item, $joinLink);
            if ($event !== null) {
                $events[] = $this->generateEvent($event);
            }
        }

        if ($events === []) {
            return null;
        }

        return $this->wrap(implode("\r\n", $events));
    }

    /**
     * Assemble one VEVENT from a plain event array. Keys: uid, summary, start (DateTimeInterface), and optionally
     * end (DateTimeInterface), description, location, url, timestamp (DateTimeInterface for DTSTAMP).
     *
     * @param array<string, mixed> $event
     */
    public function generateEvent(array $event): string
    {
        $start = $event['start'] ?? null;
        if (!$start instanceof DateTimeInterface) {
            throw new \InvalidArgumentException('An .ics event requires a DateTimeInterface "start".');
        }

        $stamp = ($event['timestamp'] ?? null) instanceof DateTimeInterface ? $event['timestamp'] : new DateTime();

        $lines = ['BEGIN:VEVENT'];
        $lines[] = 'UID:' . $this->text((string) ($event['uid'] ?? uniqid('course-', true)));
        $lines[] = 'DTSTAMP:' . $this->formatUtc($stamp);
        $lines[] = 'DTSTART:' . $this->formatUtc($start);

        if (($event['end'] ?? null) instanceof DateTimeInterface) {
            $lines[] = 'DTEND:' . $this->formatUtc($event['end']);
        }

        $lines[] = 'SUMMARY:' . $this->text((string) ($event['summary'] ?? ''));

        if (!empty($event['description'])) {
            $lines[] = 'DESCRIPTION:' . $this->text((string) $event['description']);
        }
        if (!empty($event['location'])) {
            $lines[] = 'LOCATION:' . $this->text((string) $event['location']);
        }
        if (!empty($event['url'])) {
            $lines[] = 'URL:' . $this->text((string) $event['url']);
        }

        $lines[] = 'END:VEVENT';

        return implode("\r\n", array_map([$this, 'fold'], $lines));
    }

    /**
     * Wrap one or more VEVENT blocks in a VCALENDAR envelope.
     */
    public function wrap(string $veventBody): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:' . $this->text((string) static::config()->get('prodid')),
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
        ];
        $head = implode("\r\n", array_map([$this, 'fold'], $lines));

        return $head . "\r\n" . $veventBody . "\r\n" . 'END:VCALENDAR' . "\r\n";
    }

    /**
     * Derive the event array from a placed order line's frozen session snapshot. Null when the line is not a
     * course booking or has no start time.
     *
     * @param string $joinLink of an online session, empty when whoever gets the file may not have it (yet)
     * @return array<string, mixed>|null
     */
    protected function eventDataForItem(OrderItem $item, string $joinLink = ''): ?array
    {
        if (!$item->hasMethod('getIsCourseLine') || !$item->getIsCourseLine()) {
            return null;
        }

        $startValue = (string) $item->getField('SessionStartsAt');
        if ($startValue === '') {
            return null;
        }

        $start = $this->parse($startValue);
        if (!$start instanceof DateTimeInterface) {
            return null;
        }

        $endValue = (string) $item->getField('SessionEndsAt');
        $end = $endValue !== '' ? $this->parse($endValue) : null;

        $location = $joinLink !== '' ? $joinLink : (string) $item->getField('SessionVenue');

        $uid = sprintf(
            'course-item-%d-%s@%s',
            (int) $item->ID,
            (string) ($item->getField('CalendarToken') ?: $item->ID),
            $this->uidHost()
        );

        return [
            'uid' => $uid,
            'summary' => $this->courseTitle($item),
            'description' => $this->buildDescription($item, $joinLink),
            'location' => $location,
            'url' => $joinLink,
            'start' => $start,
            'end' => $end,
        ];
    }

    /**
     * What the customer sees in the calendar: the name of the course. The date is already the date of the event.
     */
    protected function courseTitle(OrderItem $item): string
    {
        $product = $item->hasMethod('Product') ? $item->Product() : null;
        $title = $product ? trim((string) $product->Title) : '';

        return $title !== '' ? $title : (string) ($item->getField('SessionTitle') ?: $item->Title);
    }

    protected function buildDescription(OrderItem $item, string $joinLink = ''): string
    {
        $parts = [];
        if ($item->hasMethod('AttendeeList')) {
            $names = [];
            foreach ($item->AttendeeList() as $attendee) {
                $name = trim((string) $attendee->Name);
                if ($name !== '') {
                    $names[] = $name;
                }
            }
            if ($names !== []) {
                $parts[] = _t(self::class . '.Attendees', 'Attendees') . ': ' . implode(', ', $names);
            }
        }
        if ($joinLink !== '') {
            $parts[] = $joinLink;
        }

        return implode("\n", $parts);
    }

    /**
     * Parse a stored datetime (app timezone) into a DateTime, or null when unparseable.
     */
    protected function parse(string $value): ?DateTimeInterface
    {
        try {
            return new DateTime($value, new DateTimeZone(date_default_timezone_get()));
        } catch (\Throwable) {
            return null;
        }
    }

    protected function uidHost(): string
    {
        try {
            $host = parse_url(Director::absoluteBaseURL(), PHP_URL_HOST);

            return is_string($host) && $host !== '' ? $host : 'silvershop';
        } catch (\Throwable) {
            return 'silvershop';
        }
    }

    /**
     * Format a datetime as a UTC iCalendar timestamp (YYYYMMDDTHHMMSSZ).
     */
    public function formatUtc(DateTimeInterface $dateTime): string
    {
        $utc = (clone $this->asMutable($dateTime))->setTimezone(new DateTimeZone('UTC'));

        return $utc->format('Ymd\THis\Z');
    }

    private function asMutable(DateTimeInterface $dateTime): DateTime
    {
        if ($dateTime instanceof DateTime) {
            return $dateTime;
        }

        return DateTime::createFromInterface($dateTime);
    }

    /**
     * Escape a TEXT value per RFC 5545 §3.3.11 (backslash, newline, comma, semicolon).
     */
    public function text(string $value): string
    {
        $value = str_replace('\\', '\\\\', $value);
        $value = str_replace("\r\n", '\\n', $value);
        $value = str_replace(["\r", "\n"], '\\n', $value);
        $value = str_replace(',', '\\,', $value);

        return str_replace(';', '\\;', $value);
    }

    /**
     * Fold a content line to 75 octets with CRLF + single-space continuation (RFC 5545 §3.1), between characters: the
     * bytes of one character stay together.
     */
    public function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $folded = '';
        $current = '';
        foreach (mb_str_split($line, 1, 'UTF-8') as $char) {
            // The space that a next line starts with counts too.
            if (strlen($current . $char) > ($folded === '' ? 75 : 74)) {
                $folded .= ($folded === '' ? '' : "\r\n ") . $current;
                $current = '';
            }
            $current .= $char;
        }

        return $folded . ($folded === '' ? '' : "\r\n ") . $current;
    }
}
