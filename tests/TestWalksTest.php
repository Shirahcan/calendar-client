<?php

namespace Shirahcan\CalendarClient\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\CalendarClient\CalendarServiceClient;
use Shirahcan\CalendarClient\Exceptions\CalendarRequestRejected;
use Shirahcan\CalendarClient\FakeCalendarClient;

/** The test-walk calls (Portify plan simulated-calendar-video-2026-12-07, phase 09). */
class TestWalksTest extends TestCase
{
    private array $history = [];

    private function client(int $n = 1): CalendarServiceClient
    {
        $ok = fn () => new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => ['url' => 'https://x.test/c', 'ok' => true]]));
        $stack = HandlerStack::create(new MockHandler(array_map(fn () => $ok(), range(1, $n))));
        $stack->push(Middleware::history($this->history));

        return new CalendarServiceClient('http://127.0.0.1:8010', 'test-key', 10, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8010/']));
    }

    private function body(int $i): array
    {
        return (array) json_decode((string) $this->history[$i]['request']->getBody(), true);
    }

    public function test_a_clocked_copy_sends_the_walk_clock_and_the_original_does_not(): void
    {
        $client = $this->client(2);
        $client->withClock(1_800_000_000)->upsertHost('auth-1', 'Amelie', null, true);
        $client->upsertHost('auth-1');

        $this->assertSame('1800000000', $this->history[0]['request']->getHeaderLine('X-Qa-Clock'));
        $this->assertSame(['name' => 'Amelie', 'is_test' => true], $this->body(0));
        $this->assertFalse($this->history[1]['request']->hasHeader('X-Qa-Clock'));
        $this->assertSame([], $this->body(1), 'is_test is left alone unless given');
    }

    public function test_the_test_endpoints_are_called_as_the_service_expects(): void
    {
        $client = $this->client(5);
        $client->testSetBusy(7, [['start' => '2026-11-05T15:00:00Z', 'end' => '2026-11-05T16:00:00Z', 'zone' => 'America/Toronto']], 'amelie@test.invalid');
        $client->testConnection(7);
        $client->testAccess(7, true);
        $client->testTick(1_800_000_000, ['auth-1']);
        $client->connectUrl('auth-1', 'google', 'https://p.test/back', null, 'https://p.test/test-calendar-consent');

        $paths = array_map(fn ($h) => $h['request']->getMethod().' '.$h['request']->getUri()->getPath(), $this->history);
        $this->assertSame(['PUT /api/v1/test/connections/7/busy', 'GET /api/v1/test/connections/7', 'POST /api/v1/test/connections/7/access',
            'POST /api/v1/test/tick', 'POST /api/v1/connections/connect-url'], $paths);
        $this->assertSame('amelie@test.invalid', $this->body(0)['account_email']);
        $this->assertSame(['lost' => true], $this->body(2));
        $this->assertSame(['to' => 1_800_000_000, 'host_ids' => ['auth-1']], $this->body(3));
        $this->assertSame('https://p.test/test-calendar-consent', $this->body(4)['test_consent_url']);
    }

    public function test_the_fake_sends_a_test_person_to_the_test_consent_screen(): void
    {
        $fake = new FakeCalendarClient;
        $fake->upsertHost('auth-1', 'Amelie', null, true);

        $this->assertStringStartsWith('https://p.test/consent?provider=google&state=', $fake->connectUrl('auth-1', 'google', 'https://p.test/back', null, 'https://p.test/consent'));
        $this->expectException(CalendarRequestRejected::class);
        $fake->connectUrl('auth-1', 'google', 'https://p.test/back');
    }

    public function test_the_fake_keeps_simulated_busy_times_and_ticks(): void
    {
        $fake = new FakeCalendarClient;
        $fake->testSetBusy(3, [['start' => '2026-11-05T15:00:00Z', 'end' => '2026-11-05T16:00:00Z']]);
        $fake->testAccess(3, true);

        $this->assertTrue($fake->testConnection(3)['auth_lost']);
        $this->assertCount(1, $fake->testConnection(3)['busy']);
        $this->assertSame('2026-11-05T15:00:00Z', $fake->testTick(strtotime('2026-11-05T15:00:00Z'), ['auth-1'])['at']);
        $this->assertSame(['auth-1'], $fake->ticks[0]['host_ids']);
    }

    public function test_the_fake_keeps_a_frozen_carbon_clock_so_a_frozen_test_never_ages_out(): void
    {
        \Carbon\Carbon::setTestNow('2026-10-05 08:00:00');
        try {
            $fake = new FakeCalendarClient();
            // Past on the wall clock, still ahead on the test's frozen one.
            $link = $fake->createLink('auth-1', ['name' => 'Quick chat', 'duration' => 15, 'expires_at' => '2026-10-30T23:59:00Z']);
            $this->assertArrayHasKey('ref', $link);
            $this->assertNotSame('expired', $link['status'] ?? null);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }
}
