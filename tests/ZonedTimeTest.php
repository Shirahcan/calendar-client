<?php

namespace Shirahcan\CalendarClient\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Shirahcan\CalendarClient\ZonedTime;

class ZonedTimeTest extends TestCase
{
    public function test_every_time_names_its_zone_on_the_recipients_clock(): void
    {
        $booked = new DateTimeImmutable('2026-09-28T19:25:00Z');

        $this->assertSame('8:25 PM WAT', ZonedTime::time($booked, 'Africa/Lagos'));
        $this->assertSame('PHT', ZonedTime::label($booked, 'Asia/Manila'));
        $this->assertSame('West Africa Standard Time', ZonedTime::longName($booked, 'Africa/Lagos'));
        $this->assertSame('BST', ZonedTime::label(new \DateTimeImmutable('2026-07-01T12:00:00Z'), 'Europe/London'));
        $this->assertSame('GMT', ZonedTime::label(new \DateTimeImmutable('2026-12-01T12:00:00Z'), 'Europe/London'));
        $this->assertSame('CEST', ZonedTime::label(new \DateTimeImmutable('2026-07-01T12:00:00Z'), 'Europe/Paris'));
        $this->assertSame('AEDT', ZonedTime::label(new \DateTimeImmutable('2026-01-15T12:00:00Z'), 'Australia/Sydney'));
        $this->assertSame('GMT', ZonedTime::label($booked, 'Africa/Accra'));
        $this->assertSame('Monday, September 28, 2026 at 3:25 PM EDT', ZonedTime::dateTime($booked, 'America/Toronto'));
        $this->assertSame('8:25 PM - 8:55 PM WAT', ZonedTime::timeRange($booked, $booked->modify('+30 minutes'), 'Africa/Lagos'));
        $this->assertSame('Tuesday, September 29, 2026', ZonedTime::date($booked, 'Asia/Manila'));
    }

    public function test_the_label_always_names_the_clock_the_hour_was_read_from(): void
    {
        // British Columbia: permanent UTC-7 since 2026-11-01 (tzdata 2026a). ICU may still
        // hold the old rules and call it PST; whatever the data, label and hour must agree.
        $call = new DateTimeImmutable('2026-11-16T18:00:00Z');
        $local = $call->setTimezone(new \DateTimeZone('America/Vancouver'));
        $label = ZonedTime::label($call, 'America/Vancouver');

        $offsetOfLabel = ['PST' => '-08:00', 'PDT' => '-07:00', 'MST' => '-07:00', 'PCT' => '-07:00'][$label] ?? null;
        $this->assertNotNull($offsetOfLabel, "unexpected label {$label}");
        $this->assertSame($local->format('P'), $offsetOfLabel, ZonedTime::time($call, 'America/Vancouver'));
    }

    public function test_a_province_that_named_its_permanent_time_is_called_by_that_name(): void
    {
        $call = new DateTimeImmutable('2026-12-15T18:00:00Z');
        $vancouver = $call->setTimezone(new \DateTimeZone('America/Vancouver'));
        if ($vancouver->format('P') !== '-07:00') {
            $this->markTestSkipped('This PHP carries zone data from before British Columbia stopped changing clocks.');
        }

        $this->assertSame('11:00 AM PCT', ZonedTime::time($call, 'America/Vancouver'));
        $this->assertSame('Pacific Time', ZonedTime::longName($call, 'America/Vancouver'));
        $this->assertSame('12:00 PM ABT', ZonedTime::time($call, 'America/Edmonton'));
        $this->assertSame('Alberta Time', ZonedTime::longName($call, 'America/Edmonton'));
        // Before the change the old seasonal names stand.
        $this->assertSame('PST', ZonedTime::label(new DateTimeImmutable('2025-12-15T18:00:00Z'), 'America/Vancouver'));
        $this->assertSame('MST', ZonedTime::label(new DateTimeImmutable('2025-12-15T18:00:00Z'), 'America/Edmonton'));
        // Summer 2026 was still called daylight time by the people living it.
        $this->assertSame('PDT', ZonedTime::label(new DateTimeImmutable('2026-07-31T16:35:00Z'), 'America/Vancouver'));
        $this->assertSame('MDT', ZonedTime::label(new DateTimeImmutable('2026-07-31T16:35:00Z'), 'America/Edmonton'));
    }
}
