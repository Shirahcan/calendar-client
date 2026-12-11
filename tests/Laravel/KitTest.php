<?php

namespace Shirahcan\CalendarClient\Tests\Laravel;

use DateTimeImmutable;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Shirahcan\CalendarClient\CalendarClient;
use Shirahcan\CalendarClient\CalendarClientServiceProvider;
use Shirahcan\CalendarClient\Exceptions\CalendarServiceUnavailable;
use Shirahcan\CalendarClient\FakeCalendarClient;
use Shirahcan\CalendarClient\Laravel\CalendarKit;
use Shirahcan\CalendarClient\Laravel\Events\CalendarServiceEventReceived;
use Shirahcan\CalendarClient\Laravel\Models\CalendarServiceEvent;
use Shirahcan\CalendarClient\Laravel\Refusal;
use Shirahcan\CalendarClient\Laravel\RendersRefusals;
use Shirahcan\CalendarClient\Laravel\Models\SyncLedgerEntry;
use Shirahcan\CalendarClient\Laravel\Seam;
use Shirahcan\CalendarClient\Laravel\SyncLedger;

/** K3 + K4: the product-side kit inside a real Laravel app. */
class KitTest extends TestCase
{
    use RefreshDatabase;

    private FakeCalendarClient $fake;

    private const SECRET = 'czNjcmV0LXMzY3JldC1zM2NyZXQtczNjcmV0LXMzY3I=';

    protected function getPackageProviders($app): array
    {
        return [CalendarClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('calendar-client.callback_secret', self::SECRET);
    }

    protected function defineRoutes($router): void
    {
        $router->prefix('api')->group(function () {
            CalendarKit::webhookRoute('/webhooks/calendar-service');
            Route::get('/refuse', fn () => throw (new Seam())->refusal(new \Shirahcan\CalendarClient\Exceptions\SlotUnavailable('taken', 'slot_unavailable', 409)));
            Route::get('/outage', fn () => throw new \Shirahcan\CalendarClient\Exceptions\CalendarServiceUnavailable('cURL error 7: connection refused'));
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = (new FakeCalendarClient())->travelTo(new DateTimeImmutable('2026-10-05T08:00:00Z'));
        $this->app->instance(CalendarClient::class, $this->fake);
    }

    private function meeting(string $key = 'booking:a', array $hosts = ['emp', 'cand']): \Shirahcan\CalendarClient\Booking
    {
        return (new Seam())->createMeeting($hosts, new DateTimeImmutable('2026-10-07T15:00:00Z'), new DateTimeImmutable('2026-10-07T15:30:00Z'), $key);
    }

    public function test_a_taken_time_is_a_409_refusal_with_a_message_a_person_can_act_on(): void
    {
        $this->meeting();

        try {
            $this->meeting('booking:b', ['emp']);
            $this->fail('A clash was booked.');
        } catch (Refusal $e) {
            $this->assertTrue($e->isRace());
            $this->assertSame(409, $e->status());
            $this->assertSame(Seam::TAKEN, $e->getMessage());
            $this->assertSame('slot_unavailable', $e->code());
        }
    }

    public function test_an_unreachable_service_is_a_503_refusal_never_a_fallback(): void
    {
        $this->fake->failNext(new CalendarServiceUnavailable('down'));

        $this->expectExceptionObject(new Refusal(Seam::UNAVAILABLE, new CalendarServiceUnavailable('down')));
        $this->meeting();
    }

    public function test_ending_is_idempotent_and_the_copy_goes_only_to_hosts(): void
    {
        $b = $this->meeting();
        $seam = new Seam();
        $seam->cancel($b->id);
        $seam->cancel($b->id);   // already cancelled: the outcome asked for
        $this->assertSame('cancelled', $this->fake->bookings[$b->id]['state']);

        $c = $this->meeting('booking:c');
        $seam->describe($c->id, 'Interview', 'Notes', 'https://x.test/room', ['emp', 'stranger']);
        $this->assertSame(['emp'], $this->fake->bookings[$c->id]['write_hosts'], 'a non-host is never written to');
        $this->assertNull($seam->promote('booking:none'), 'no mirror: nothing to promote');
    }

    public function test_a_move_keeps_who_and_why_on_the_history(): void
    {
        $b = $this->meeting();
        (new Seam())->reschedule($b->id, new DateTimeImmutable('2026-10-08T15:00:00Z'), new DateTimeImmutable('2026-10-08T15:30:00Z'), true, 'app:user:7', 'host', 'A clash');

        $moved = collect($this->fake->history($b->id))->firstWhere('event', 'rescheduled');
        $this->assertSame(['app:user:7', 'A clash'], [$moved['actor'], $moved['reason']]);
        $this->assertSame('2026-10-07T15:00:00Z', $moved['old_start_utc']);
    }

    public function test_a_refusal_on_an_api_route_answers_with_its_status_and_reason(): void
    {
        RendersRefusals::register(new Exceptions($this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)));

        $this->getJson('/api/refuse')->assertStatus(409)->assertExactJson(['success' => false, 'message' => Seam::TAKEN]);

        // An outage on a read is a plain 503 a person can read, never the transport text.
        $this->getJson('/api/outage')->assertStatus(503)->assertJsonPath('code', 'calendar_unavailable')
            ->assertJsonMissing(['message' => 'cURL error 7: connection refused']);
    }

    private function deliver(array $body, ?string $signature = null): \Illuminate\Testing\TestResponse
    {
        $raw = json_encode($body);
        $ts = (string) time();
        $sig = $signature ?? base64_encode(hash_hmac('sha256', $ts.'.'.$raw, base64_decode(self::SECRET), true));

        return $this->call('POST', '/api/webhooks/calendar-service', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CALENDAR_SIGNATURE' => $sig, 'HTTP_X_CALENDAR_TIMESTAMP' => $ts,
        ], $raw);
    }

    public function test_a_signed_event_is_recorded_and_announced_once_and_a_bad_one_refused(): void
    {
        Event::fake([CalendarServiceEventReceived::class]);
        $body = ['event' => 'booking.cancelled', 'event_id' => 'e1', 'booking' => ['id' => 'b-1', 'product_ref' => 'booking:abc']];

        $this->deliver($body)->assertOk();
        $this->deliver($body)->assertOk();   // a redelivery
        $this->deliver($body, 'nope')->assertStatus(401);
        $this->deliver(['event' => 'x'])->assertStatus(422);

        $this->assertSame(1, CalendarServiceEvent::where('event_id', 'e1')->count());
        $row = CalendarServiceEvent::first();
        $this->assertSame(['b-1', 'booking:abc'], [$row->bookingId(), $row->productRef()]);
        Event::assertDispatchedTimes(CalendarServiceEventReceived::class, 1);
    }

    public function test_the_ledger_sends_once_records_refusals_and_failures_and_never_throws(): void
    {
        $sent = 0;
        $send = function (CalendarClient $c) use (&$sent) {
            $sent++;
            $c->upsertHost('emp', 'Emp', 'UTC');
        };

        $this->assertSame(SyncLedger::SYNCED, SyncLedger::sync('person', 'emp', ['v' => 1], [], $send));
        $this->assertSame(SyncLedger::UNCHANGED, SyncLedger::sync('person', 'emp', ['v' => 1], ['mixed_durations:30,60'], $send));
        $this->assertSame(1, $sent);
        $this->assertSame(['mixed_durations:30,60'], SyncLedgerEntry::for('person', 'emp')->notes, 'notes are kept current without a call');
        $this->assertTrue(SyncLedger::isCurrent('person', 'emp'));

        $this->fake->failNext(new CalendarServiceUnavailable('down'));
        $this->assertSame(SyncLedger::FAILED, SyncLedger::sync('person', 'emp', ['v' => 2], [], $send));
        $this->assertFalse(SyncLedger::isCurrent('person', 'emp'));
        $this->assertSame(SyncLedger::SYNCED, SyncLedger::sync('person', 'emp', ['v' => 2], [], $send), 'a failure is retried');

        $this->assertSame(SyncLedger::REFUSED, SyncLedger::refuse('person', 'emp', ['mixed_zones:A,B']));
        $this->assertSame('mixed_zones:A,B', SyncLedgerEntry::for('person', 'emp')->problem);
        $this->assertSame(SyncLedger::SYNCED, SyncLedger::sync('person', 'emp', ['v' => 2], [], $send), 'a refused subject is sent again once fixed');

        // The service rejects a payload (4xx): remembered against it, not re-sent while it stays the same.
        $before = $sent;
        $this->fake->failNext(new \Shirahcan\CalendarClient\Exceptions\CalendarRequestRejected('already has bookings'));
        $this->assertSame(SyncLedger::REFUSED, SyncLedger::sync('person', 'emp', ['v' => 3], [], $send));
        $this->assertSame(SyncLedger::REFUSED, SyncLedger::sync('person', 'emp', ['v' => 3], [], $send));
        $this->assertSame($before + 1, $sent, 'the rejected payload was sent once, not a second time');
        $this->assertStringContainsString('already has bookings', (string) SyncLedgerEntry::for('person', 'emp')->problem);
        $this->assertFalse(SyncLedger::isCurrent('person', 'emp'));
        $this->assertSame(SyncLedger::SYNCED, SyncLedger::sync('person', 'emp', ['v' => 4], [], $send), 'a changed payload is sent again');
        $this->assertSame(SyncLedger::SYNCED, SyncLedger::sync('person', 'emp', ['v' => 3], [], $send, true), 'force always sends');
    }

    public function test_a_processed_event_keeps_only_ids_and_an_erased_booking_takes_its_events(): void
    {
        Event::fake([CalendarServiceEventReceived::class]);
        $person = ['id' => 7, 'auth_id' => 'u-1', 'name' => 'Maria Garcia', 'email' => 'maria@example.com', 'zone' => 'Africa/Lagos'];
        $this->deliver(['event' => 'booking.reminder_due', 'event_id' => 'r1', 'occurred_at' => '2026-10-05T08:00:00Z',
            'booking' => ['id' => 'b-9', 'product_ref' => 'meeting:9', 'title' => 'Call with Maria', 'participants' => [$person]],
            'reminder' => ['offset_minutes' => 60]])->assertOk();
        $this->deliver(['event' => 'booking.responded', 'event_id' => 'r2', 'booking' => ['id' => 'b-9', 'participants' => [$person]]])->assertOk();
        $this->deliver(['event' => 'booking.responded', 'event_id' => 'r3', 'booking' => ['id' => 'b-other']])->assertOk();

        $row = CalendarServiceEvent::where('event_id', 'r1')->first();
        $row->markProcessed();
        $row->refresh();

        $this->assertNotNull($row->processed_at);
        $this->assertSame(['id' => 'b-9', 'product_ref' => 'meeting:9'], $row->payload['booking']);
        $this->assertSame(60, $row->payload['reminder']['offset_minutes']);
        $this->assertStringNotContainsString('maria', strtolower(json_encode($row->payload)));

        // A row a product stamped itself is slimmed by the tidy command; an untouched one is not.
        CalendarServiceEvent::where('event_id', 'r2')->update(['processed_at' => now()]);
        $this->artisan('calendar-client:tidy-events')->assertSuccessful();
        $this->assertStringNotContainsString('maria', strtolower(json_encode(CalendarServiceEvent::where('event_id', 'r2')->value('payload'))));

        $this->assertSame(2, CalendarServiceEvent::forgetBooking('b-9'));
        $this->assertSame(['r3'], CalendarServiceEvent::pluck('event_id')->all());
        $this->assertSame(0, CalendarServiceEvent::forgetBooking(null));
    }

    public function test_events_past_the_retention_are_deleted(): void
    {
        Event::fake([CalendarServiceEventReceived::class]);
        $this->deliver(['event' => 'booking.cancelled', 'event_id' => 'old'])->assertOk();
        $this->deliver(['event' => 'booking.cancelled', 'event_id' => 'new'])->assertOk();
        CalendarServiceEvent::where('event_id', 'old')->update(['created_at' => now()->subDays(CalendarServiceEvent::RETENTION_DAYS + 1)]);

        $this->artisan('calendar-client:tidy-events')->assertSuccessful();

        $this->assertSame(['new'], CalendarServiceEvent::pluck('event_id')->all());
    }

    public function test_no_secret_refuses_everything(): void
    {
        config(['calendar-client.callback_secret' => '']);

        $this->deliver(['event' => 'booking.cancelled', 'event_id' => 'e2'])->assertStatus(401);
        $this->assertSame(0, CalendarServiceEvent::count());
    }
}
