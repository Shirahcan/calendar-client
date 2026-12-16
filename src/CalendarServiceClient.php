<?php

namespace Shirahcan\CalendarClient;

use DateTimeInterface;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Shirahcan\CalendarClient\Exceptions\CalendarNotFound;
use Shirahcan\CalendarClient\Exceptions\CalendarRequestRejected;
use Shirahcan\CalendarClient\Exceptions\CalendarServiceException;
use Shirahcan\CalendarClient\Exceptions\CalendarServiceUnavailable;
use Shirahcan\CalendarClient\Exceptions\HoldExpired;
use Shirahcan\CalendarClient\Exceptions\SlotUnavailable;

/**
 * Talks to calendar-service over loopback.
 *
 * ⚠ IT OWNS NO TIME. No slot engine, no busy cache, no calendar tokens "as a fallback".
 * A client that could book on its own when the service is down would recreate the three
 * engines this programme exists to end and double-book people across products. If the
 * service is unreachable that is an outage to report (CalendarServiceUnavailable).
 */
class CalendarServiceClient implements CalendarClient
{
    public function __construct(
        private string $baseUrl,
        private string $trustKey,
        private int $timeout = 10,
        private ?Guzzle $http = null,
    ) {
        $this->http ??= new Guzzle(['base_uri' => rtrim($this->baseUrl, '/').'/', 'timeout' => $this->timeout]);
    }

    /** A test walk's clock for this copy's calls (withClock); null = real time. */
    private ?int $clock = null;

    public function upsertHost(string $authId, ?string $name = null, ?string $zone = null, ?bool $isTest = null): array
    {
        return $this->send('PUT', 'api/v1/hosts/'.rawurlencode($authId), array_filter(['name' => $name, 'zone' => $zone, 'is_test' => $isTest], fn ($v) => $v !== null));
    }

    public function withClock(?int $unixSeconds): static
    {
        $copy = clone $this;
        $copy->clock = $unixSeconds;

        return $copy;
    }

    public function testSetBusy(int $connectionId, array $blocks, ?string $accountEmail = null): array
    {
        return $this->send('PUT', 'api/v1/test/connections/'.$connectionId.'/busy', array_filter(['blocks' => array_values($blocks), 'account_email' => $accountEmail], fn ($v) => $v !== null));
    }

    public function testConnection(int $connectionId): array
    {
        return $this->send('GET', 'api/v1/test/connections/'.$connectionId);
    }

    public function testAccess(int $connectionId, bool $lost): array
    {
        return $this->send('POST', 'api/v1/test/connections/'.$connectionId.'/access', ['lost' => $lost]);
    }

    public function testTick(int $to, array $hostIds = [], array $bookingIds = []): array
    {
        return $this->send('POST', 'api/v1/test/tick', array_filter(['to' => $to, 'host_ids' => array_values($hostIds), 'booking_ids' => array_values($bookingIds)], fn ($v) => $v !== []));
    }

    public function upsertSchedule(string $ref, ?string $hostAuthId, array $spec): array
    {
        return $this->send('PUT', 'api/v1/schedules/'.rawurlencode($ref), ['host' => $hostAuthId, 'spec' => $spec]);
    }

    public function schedule(string $ref): array
    {
        return $this->send('GET', 'api/v1/schedules/'.rawurlencode($ref));
    }

    public function schedules(array $refs): array
    {
        if ($refs === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($refs)), 500) as $chunk) {
            foreach ($this->send('GET', 'api/v1/schedules', ['refs' => $chunk]) as $row) {
                $out[(string) $row['ref']] = $row;
            }
        }

        return $out;
    }

    public function deleteSchedule(string $ref): void
    {
        try {
            $this->send('DELETE', 'api/v1/schedules/'.rawurlencode($ref));
        } catch (CalendarNotFound) {
            // Already gone: the outcome the caller asked for.
        }
    }

    public function upsertBookingType(string $ref, array $definition): array
    {
        return $this->send('PUT', 'api/v1/booking-types/'.rawurlencode($ref), $definition);
    }

    public function retireBookingType(string $ref): void
    {
        try {
            $this->send('DELETE', 'api/v1/booking-types/'.rawurlencode($ref));
        } catch (CalendarNotFound) {
            // Never there: nothing offers it.
        }
    }

    public function links(string $hostAuthId): array
    {
        return array_values($this->send('GET', 'api/v1/hosts/'.rawurlencode($hostAuthId).'/links'));
    }

    public function linksFor(array $hostAuthIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($hostAuthIds)), 500) as $chunk) {
            $out += array_map('array_values', $this->send('GET', 'api/v1/links', ['hosts' => $chunk]));
        }

        return $out;
    }

    public function createLink(string $hostAuthId, array $fields): array
    {
        return $this->send('POST', 'api/v1/hosts/'.rawurlencode($hostAuthId).'/links', $fields);
    }

    public function updateLink(string $ref, array $fields): array
    {
        return $this->send('PATCH', 'api/v1/links/'.rawurlencode($ref), $fields);
    }

    public function linkByToken(string $token): array
    {
        return $this->send('GET', 'api/v1/links/by-token/'.rawurlencode($token));
    }

    public function seedLinks(string $hostAuthId, ?string $scheduleRef = null): array
    {
        return array_values($this->send('POST', 'api/v1/hosts/'.rawurlencode($hostAuthId).'/links/seed', array_filter(['schedule' => $scheduleRef], fn ($v) => $v !== null)));
    }

    public function setDefaultLink(string $ref): array
    {
        return $this->send('POST', 'api/v1/links/'.rawurlencode($ref).'/default');
    }

    public function deleteLink(string $ref): void
    {
        $this->send('DELETE', 'api/v1/links/'.rawurlencode($ref));
    }

    public function importBooking(array $meeting): Booking
    {
        return Booking::fromArray($this->send('POST', 'api/v1/bookings/import', $meeting));
    }

    public function searchBookings(array $query): array
    {
        $page = $this->send('POST', 'api/v1/bookings/search', $query);

        return [
            'data' => array_map(fn (array $b) => Booking::fromArray($b), (array) ($page['data'] ?? [])),
            'next' => isset($page['next']) ? (int) $page['next'] : null,
            'total' => (int) ($page['total'] ?? 0),
        ];
    }

    public function bookings(array $bookingIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($bookingIds)), 500) as $chunk) {
            foreach ($this->send('GET', 'api/v1/bookings', ['ids' => $chunk]) as $row) {
                $out[(string) $row['id']] = Booking::fromArray($row);
            }
        }

        return $out;
    }

    public function bookingTypes(array $refs): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($refs)), 200) as $chunk) {
            foreach ($this->send('GET', 'api/v1/booking-types', ['refs' => $chunk]) as $type) {
                $out[$type['ref']] = $type;
            }
        }

        return $out;
    }

    public function slots(string $bookingTypeRef, DateTimeInterface $from, DateTimeInterface $to, ?int $durationMinutes = null, ?array $since = null, ?array $alsoFree = null): array
    {
        return $this->slotsOpening($bookingTypeRef, $from, $to, $durationMinutes, $since, $alsoFree)['slots'];
    }

    public function slotsOpening(string $bookingTypeRef, DateTimeInterface $from, DateTimeInterface $to, ?int $durationMinutes = null, ?array $since = null, ?array $alsoFree = null): array
    {
        $data = $this->send('GET', 'api/v1/booking-types/'.rawurlencode($bookingTypeRef).'/slots', array_filter([
            'from' => $from->format(DATE_ATOM), 'to' => $to->format(DATE_ATOM), 'duration' => $durationMinutes,
            'since' => self::since($since),
            // Sent only when someone must also be free, so every older caller's request is unchanged.
            'also_free' => $alsoFree ? array_values(array_unique(array_map('strval', $alsoFree))) : null,
        ], fn ($v) => $v !== null));

        return [
            'slots' => array_map(fn (array $s) => Slot::fromArray($s), (array) ($data['slots'] ?? [])),
            'opens_at' => isset($data['opens_at']) ? new \DateTimeImmutable((string) $data['opens_at']) : null,
        ];
    }

    /**
     * Events as the service reads them: name => ISO 8601 instant, or {at, wait} when this booker's
     * event carries its own wait in minutes (it replaces the hosts' and the policy's for this
     * request). Null (send nothing) when none.
     *
     * @param  array<string, DateTimeInterface|string|array{at: DateTimeInterface|string|null, wait: int}|null>|null  $since
     * @return array<string, string|array{at: string, wait: int}>|null
     */
    public static function since(?array $since): ?array
    {
        $out = [];
        foreach ($since ?? [] as $event => $value) {
            $at = is_array($value) ? ($value['at'] ?? null) : $value;
            if ($at === null || $at === '') {
                continue;
            }
            $at = $at instanceof DateTimeInterface ? $at->format(DATE_ATOM) : (string) $at;
            $out[(string) $event] = is_array($value) && array_key_exists('wait', $value) ? ['at' => $at, 'wait' => $value['wait']] : $at;
        }

        return $out === [] ? null : $out;
    }

    public function previewSlots(array $spec, array $rules, DateTimeInterface $from, DateTimeInterface $to, ?string $hostAuthId = null): array
    {
        $data = $this->send('POST', 'api/v1/slots/preview', array_filter([
            'spec' => $spec, 'rules' => $rules, 'from' => $from->format(DATE_ATOM), 'to' => $to->format(DATE_ATOM), 'host' => $hostAuthId,
        ], fn ($v) => $v !== null));

        return array_map(fn (array $s) => Slot::fromArray($s), (array) ($data['slots'] ?? []));
    }

    public function hold(string $bookingTypeRef, DateTimeInterface $start, string $idempotencyKey, array $details = []): Booking
    {
        // `since`: events that may close the time for this booker (see slotsOpening).
        $details['since'] = self::since($details['since'] ?? null);
        if ($details['since'] === null) {
            unset($details['since']);
        }

        return Booking::fromArray($this->send('POST', 'api/v1/bookings', [
            'booking_type' => $bookingTypeRef, 'start' => $start->format(DATE_ATOM), 'idempotency_key' => $idempotencyKey,
        ] + $details));
    }

    public function extendHold(string $bookingId, int $seconds): Booking
    {
        return $this->bookingAction($bookingId, 'extend', ['seconds' => $seconds]);
    }

    public function release(string $bookingId, ?string $actor = null): Booking
    {
        return $this->bookingAction($bookingId, 'release', ['actor' => $actor]);
    }

    public function confirm(string $bookingId, ?string $actor = null): Booking
    {
        return $this->bookingAction($bookingId, 'confirm', ['actor' => $actor]);
    }

    public function approve(string $bookingId, ?string $actor = null): Booking
    {
        return $this->bookingAction($bookingId, 'approve', ['actor' => $actor]);
    }

    public function decline(string $bookingId, ?string $actor = null, ?string $reason = null): Booking
    {
        return $this->bookingAction($bookingId, 'decline', ['actor' => $actor, 'reason' => $reason]);
    }

    public function reschedule(string $bookingId, DateTimeInterface $start, ?string $actor = null, ?string $reason = null, ?DateTimeInterface $end = null, bool $hostOverride = false, ?string $by = null, ?array $since = null, bool $anyTime = false): Booking
    {
        return $this->bookingAction($bookingId, 'reschedule', [
            'start' => $start->format(DATE_ATOM), 'end' => $end?->format(DATE_ATOM),
            'host_override' => $hostOverride ?: null, 'any_time' => $anyTime ?: null, 'actor' => $actor, 'reason' => $reason, 'by' => $by,
            'since' => self::since($since),
        ]);
    }

    public function rebook(string $bookingId, DateTimeInterface $start, ?string $actor = null, ?string $by = null, ?DateTimeInterface $end = null, ?string $productRef = null, ?array $since = null): Booking
    {
        return $this->bookingAction($bookingId, 'rebook', [
            'start' => $start->format(DATE_ATOM), 'end' => $end?->format(DATE_ATOM),
            'actor' => $actor, 'by' => $by, 'product_ref' => $productRef, 'since' => self::since($since),
        ]);
    }

    public function updateDetails(string $bookingId, ?string $title = null, ?string $description = null, ?string $location = null, ?string $zone = null): Booking
    {
        return Booking::fromArray($this->send('PATCH', 'api/v1/bookings/'.rawurlencode($bookingId), array_filter(
            ['title' => $title, 'description' => $description, 'location' => $location, 'zone' => $zone], fn ($v) => $v !== null
        )));
    }

    public function writeTo(string $bookingId, ?array $hostAuthIds): Booking
    {
        return Booking::fromArray($this->send('PATCH', 'api/v1/bookings/'.rawurlencode($bookingId), [
            'write_hosts' => $hostAuthIds === null ? null : array_values($hostAuthIds),
        ]));
    }

    public function setHosts(string $bookingId, array $hostAuthIds, bool $checkBusy = true, ?string $actor = null): Booking
    {
        return Booking::fromArray($this->send('PUT', 'api/v1/bookings/'.rawurlencode($bookingId).'/hosts', array_filter([
            'hosts' => array_values($hostAuthIds), 'check_busy' => $checkBusy, 'actor' => $actor,
        ], fn ($v) => $v !== null)));
    }

    public function propose(string $bookingId, DateTimeInterface $start, string $proposedBy, ?string $actor = null, ?DateTimeInterface $expiresAt = null): array
    {
        return $this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/proposals', array_filter([
            'start' => $start->format(DATE_ATOM), 'proposed_by' => $proposedBy, 'actor' => $actor, 'expires_at' => $expiresAt?->format(DATE_ATOM),
        ], fn ($v) => $v !== null));
    }

    public function proposeTimes(string $bookingId, array $starts, string $proposedBy, ?string $actor = null, ?DateTimeInterface $expiresAt = null, bool $anyTime = false): array
    {
        return $this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/proposals', array_filter([
            'starts' => array_map(fn (DateTimeInterface $s) => $s->format(DATE_ATOM), array_values($starts)),
            'proposed_by' => $proposedBy, 'actor' => $actor, 'expires_at' => $expiresAt?->format(DATE_ATOM),
            'any_time' => $anyTime ?: null,
        ], fn ($v) => $v !== null));
    }

    public function acceptProposal(string $proposalId, ?string $actor = null): Booking
    {
        return Booking::fromArray($this->send('POST', 'api/v1/proposals/'.rawurlencode($proposalId).'/accept', array_filter(['actor' => $actor])));
    }

    public function declineProposal(string $proposalId, ?string $actor = null): array
    {
        return $this->send('POST', 'api/v1/proposals/'.rawurlencode($proposalId).'/decline', array_filter(['actor' => $actor]));
    }

    public function cancel(string $bookingId, string $by, ?string $actor = null, ?string $reason = null): Booking
    {
        return $this->bookingAction($bookingId, 'cancel', ['by' => $by, 'actor' => $actor, 'reason' => $reason]);
    }

    public function markAttendance(string $bookingId, int $participantId, string $status, ?string $actor = null): array
    {
        return $this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/attendance', array_filter([
            'participant_id' => $participantId, 'status' => $status, 'actor' => $actor,
        ], fn ($v) => $v !== null));
    }

    public function markAttendanceFor(string $bookingId, string $role, string $status, array $who = [], ?string $actor = null): array
    {
        return $this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/attendance', array_filter([
            'role' => $role, 'status' => $status, 'auth_id' => $who['auth_id'] ?? null, 'email' => $who['email'] ?? null,
            'name' => $who['name'] ?? null, 'actor' => $actor,
        ], fn ($v) => $v !== null));
    }

    public function markHostAttendance(string $bookingId, string $hostAuthId, string $status, ?string $actor = null): Booking
    {
        return Booking::fromArray($this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/attendance', array_filter([
            'host_auth_id' => $hostAuthId, 'status' => $status, 'actor' => $actor,
        ], fn ($v) => $v !== null)));
    }

    public function respond(string $bookingId, string $role, string $response, array $who = [], ?string $reason = null, ?string $actor = null): array
    {
        return $this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/respond', array_filter([
            'role' => $role, 'response' => $response, 'auth_id' => $who['auth_id'] ?? null, 'email' => $who['email'] ?? null,
            'name' => $who['name'] ?? null, 'reason' => $reason, 'actor' => $actor,
        ], fn ($v) => $v !== null));
    }

    public function addParticipant(string $bookingId, array $who, string $role = 'attendee', ?string $actor = null): Booking
    {
        return Booking::fromArray($this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/participants', array_filter([
            'auth_id' => $who['auth_id'] ?? null, 'email' => $who['email'] ?? null, 'name' => $who['name'] ?? null,
            'zone' => $who['zone'] ?? null, 'phone' => $who['phone'] ?? null, 'organization' => $who['organization'] ?? null,
            'role' => $role, 'actor' => $actor,
        ], fn ($v) => $v !== null)));
    }

    public function removeParticipant(string $bookingId, int $participantId, ?string $actor = null): Booking
    {
        return Booking::fromArray($this->send('DELETE', 'api/v1/bookings/'.rawurlencode($bookingId).'/participants/'.$participantId, array_filter(['actor' => $actor])));
    }

    public function updateParticipant(string $bookingId, int $participantId, array $fields, ?string $actor = null): Booking
    {
        return Booking::fromArray($this->send('PATCH', 'api/v1/bookings/'.rawurlencode($bookingId).'/participants/'.$participantId,
            array_intersect_key($fields, array_flip(['name', 'zone', 'phone', 'organization'])) + array_filter(['actor' => $actor])));
    }

    public function notes(string $bookingId, ?string $viewerAuthId = null): array
    {
        return array_values((array) $this->send('GET', 'api/v1/bookings/'.rawurlencode($bookingId).'/notes', array_filter(['viewer' => $viewerAuthId], fn ($v) => $v !== null)));
    }

    public function addNote(string $bookingId, string $authorAuthId, string $content, string $visibility = 'participants', ?string $sourceRef = null, ?array $meta = null, ?DateTimeInterface $createdAt = null): array
    {
        return $this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/notes', array_filter([
            'author_auth_id' => $authorAuthId, 'content' => $content, 'visibility' => $visibility, 'source_ref' => $sourceRef,
            'meta' => $meta, 'created_at' => $createdAt?->format(DATE_ATOM),
        ], fn ($v) => $v !== null));
    }

    public function updateNote(string $noteId, array $fields): array
    {
        return $this->send('PATCH', 'api/v1/notes/'.rawurlencode($noteId), array_intersect_key($fields, array_flip(['content', 'visibility', 'meta'])));
    }

    public function deleteNote(string $noteId): void
    {
        $this->send('DELETE', 'api/v1/notes/'.rawurlencode($noteId));
    }

    public function eraseBooking(string $bookingId): array
    {
        return array_map('intval', (array) ($this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/erase')['removed'] ?? []));
    }

    public function forgetPerson(?string $email, ?string $authId): array
    {
        return array_map('intval', (array) ($this->send('POST', 'api/v1/people/forget', array_filter([
            'email' => $email, 'auth_id' => $authId,
        ], fn ($v) => $v !== null && $v !== ''))['removed'] ?? []));
    }

    public function draft(string $bookingId, string $authorAuthId): array
    {
        return $this->send('GET', 'api/v1/bookings/'.rawurlencode($bookingId).'/drafts/'.rawurlencode($authorAuthId));
    }

    public function saveDraft(string $bookingId, string $authorAuthId, string $content): array
    {
        return $this->send('PUT', 'api/v1/bookings/'.rawurlencode($bookingId).'/drafts/'.rawurlencode($authorAuthId), ['content' => $content]);
    }

    public function discardDraft(string $bookingId, string $authorAuthId): void
    {
        $this->send('DELETE', 'api/v1/bookings/'.rawurlencode($bookingId).'/drafts/'.rawurlencode($authorAuthId));
    }

    public function pendingDrafts(string $authorAuthId): array
    {
        return array_values((array) $this->send('GET', 'api/v1/drafts', ['author' => $authorAuthId]));
    }

    public function complete(string $bookingId, ?string $actor = null): Booking
    {
        return $this->bookingAction($bookingId, 'complete', ['actor' => $actor]);
    }

    public function createMeeting(array $hostAuthIds, DateTimeInterface $start, DateTimeInterface $end, string $idempotencyKey, array $details = []): Booking
    {
        return Booking::fromArray($this->send('POST', 'api/v1/meetings', [
            'hosts' => array_values($hostAuthIds), 'start' => $start->format(DATE_ATOM), 'end' => $end->format(DATE_ATOM), 'idempotency_key' => $idempotencyKey,
        ] + $details));
    }

    public function booking(string $bookingId): Booking
    {
        return Booking::fromArray($this->send('GET', 'api/v1/bookings/'.rawurlencode($bookingId)));
    }

    public function history(string $bookingId): array
    {
        $raw = $this->send('GET', 'api/v1/bookings/'.rawurlencode($bookingId), ['history' => 1]);

        return array_values(array_map(fn (array $c) => $c + [
            'from_state' => null, 'to_state' => null, 'actor' => null, 'reason' => null, 'at' => null,
            'old_start_utc' => null, 'old_end_utc' => null, 'new_start_utc' => null, 'new_end_utc' => null,
        ], (array) ($raw['history'] ?? [])));
    }

    public function mirror(string $ref, array $hostAuthIds, DateTimeInterface $start, DateTimeInterface $end): array
    {
        return $this->send('PUT', 'api/v1/mirror/'.rawurlencode($ref), [
            'hosts' => array_values($hostAuthIds), 'start' => $start->format(DATE_ATOM), 'end' => $end->format(DATE_ATOM),
        ]);
    }

    public function removeMirror(string $ref): void
    {
        $this->send('DELETE', 'api/v1/mirror/'.rawurlencode($ref));
    }

    public function promoteMirror(string $ref, array $externalEvents = []): Booking
    {
        return Booking::fromArray($this->send('POST', 'api/v1/mirror/'.rawurlencode($ref).'/promote', ['external_events' => array_values($externalEvents)]));
    }

    public function events(string $hostAuthId, DateTimeInterface $from, DateTimeInterface $to): array
    {
        $data = $this->send('GET', 'api/v1/events', ['host' => $hostAuthId, 'from' => $from->format(DATE_ATOM), 'to' => $to->format(DATE_ATOM)]);

        return ['events' => (array) ($data['events'] ?? []), 'stale_external' => (bool) ($data['stale_external'] ?? false)];
    }

    public function connectUrl(string $hostAuthId, string $provider, string $returnUrl, ?string $thenUse = null, ?string $testConsentUrl = null): string
    {
        return (string) $this->send('POST', 'api/v1/connections/connect-url', array_filter([
            'host' => $hostAuthId, 'provider' => $provider, 'return_url' => $returnUrl, 'then_use' => $thenUse,
            'test_consent_url' => $testConsentUrl,
        ], fn ($v) => $v !== null))['url'];
    }

    public function connections(string $hostAuthId): array
    {
        return array_values($this->send('GET', 'api/v1/hosts/'.rawurlencode($hostAuthId).'/connections'));
    }

    public function updateConnection(int $connectionId, string $hostAuthId, ?array $busyCalendars = null, ?string $writeCalendar = null): array
    {
        return $this->send('PUT', "api/v1/connections/{$connectionId}", array_filter([
            'host' => $hostAuthId, 'busy_calendars' => $busyCalendars, 'write_calendar' => $writeCalendar,
        ], fn ($v) => $v !== null));
    }

    public function disconnect(int $connectionId, string $hostAuthId): array
    {
        return $this->send('DELETE', "api/v1/connections/{$connectionId}", ['host' => $hostAuthId]);
    }

    public function callTools(string $hostAuthId): array
    {
        return array_values($this->send('GET', 'api/v1/hosts/'.rawurlencode($hostAuthId).'/call-tools'));
    }

    public function disconnectCallTool(int $callToolId, string $hostAuthId): array
    {
        return $this->send('DELETE', "api/v1/call-tools/{$callToolId}", ['host' => $hostAuthId]);
    }

    public function callLink(string $bookingId, ?string $tool = null, ?string $hostAuthId = null): ?array
    {
        $data = $this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/call-link', array_filter(['tool' => $tool, 'host' => $hostAuthId], fn ($v) => $v !== null));

        return $data === [] ? null : $data;
    }

    public function backupAccount(): ?array
    {
        $data = $this->send('GET', 'api/v1/backup-account');

        return $data === [] ? null : $data;
    }

    public function backupAccountConnectUrl(string $returnUrl): string
    {
        return (string) $this->send('POST', 'api/v1/backup-account/connect-url', ['provider' => 'google', 'return_url' => $returnUrl])['url'];
    }

    public function disconnectBackupAccount(): array
    {
        return $this->send('DELETE', 'api/v1/backup-account');
    }

    public function makeBackupCall(string $bookingId, ?string $by = null, ?string $reason = null): array
    {
        return $this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/backup-call', array_filter(['by' => $by, 'reason' => $reason], fn ($v) => $v !== null));
    }

    public function hostPreferences(string $hostAuthId): array
    {
        return $this->send('GET', 'api/v1/hosts/'.rawurlencode($hostAuthId).'/preferences');
    }

    public function setHostPreferences(string $hostAuthId, array $preferences): array
    {
        return $this->send('PUT', 'api/v1/hosts/'.rawurlencode($hostAuthId).'/preferences', array_intersect_key($preferences, ['call_tool' => 1, 'requires_approval' => 1, 'booking_mode' => 1, 'wait_after' => 1, 'wait_limit' => 1]));
    }

    public function holidays(string $region, int $year, array $include = []): array
    {
        $query = ['year' => $year] + ($include === [] ? [] : ['include' => implode(',', $include)]);

        return array_values($this->send('GET', 'api/v1/holidays/'.rawurlencode($region), $query));
    }

    public function reminderPolicy(): array
    {
        return $this->send('GET', 'api/v1/reminders/policy');
    }

    public function setReminderPolicy(?array $offsetsMinutes, ?string $by = null): array
    {
        return $this->send('PUT', 'api/v1/reminders/policy', [
            'offsets_minutes' => $offsetsMinutes === null ? null : array_values(array_map('intval', $offsetsMinutes)),
        ] + ($by !== null ? ['updated_by' => $by] : []));
    }

    public function schedulingPolicy(): array
    {
        return $this->send('GET', 'api/v1/scheduling/policy');
    }

    public function setSchedulingPolicy(?array $policy, ?string $by = null): array
    {
        return $this->send('PUT', 'api/v1/scheduling/policy', ['policy' => $policy] + ($by !== null ? ['updated_by' => $by] : []));
    }

    public function bookableRefs(?array $refs = null): array
    {
        if ($refs === []) {
            return [];
        }
        if ($refs === null) {
            return array_values(array_map('strval', $this->send('GET', 'api/v1/schedules', ['bookable' => 1])));
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($refs)), 500) as $chunk) {
            array_push($out, ...array_map('strval', $this->send('GET', 'api/v1/schedules', ['bookable' => 1, 'refs' => $chunk])));
        }

        return $out;
    }

    public function holidayRegions(): array
    {
        return array_values($this->send('GET', 'api/v1/holidays/regions'));
    }

    public function putHolidayRegion(string $code, string $name, bool $active = true, ?string $by = null, array|null|false $research = false): array
    {
        $body = ['name' => $name, 'active' => $active] + ($by !== null ? ['updated_by' => $by] : []) + ($research !== false ? ['research' => $research] : []);

        return array_values($this->send('PUT', 'api/v1/holiday-regions/'.rawurlencode($code), $body));
    }

    public function holidayDefinitions(string $region): array
    {
        return array_values($this->send('GET', 'api/v1/holiday-definitions/'.rawurlencode($region)));
    }

    public function holidayPreview(string $region, int $year): array
    {
        return array_values($this->send('GET', 'api/v1/holiday-definitions/'.rawurlencode($region).'/preview', ['year' => $year]));
    }

    public function saveHolidayDefinition(string $region, ?int $id, array $definition, ?string $by = null): array
    {
        $path = 'api/v1/holiday-definitions/'.rawurlencode($region).($id !== null ? '/'.$id : '');
        $body = $definition + ($by !== null ? ['updated_by' => $by] : []);

        return array_values($this->send($id === null ? 'POST' : 'PUT', $path, $body));
    }

    public function deleteHolidayDefinition(string $region, int $id): array
    {
        return array_values($this->send('DELETE', 'api/v1/holiday-definitions/'.rawurlencode($region).'/'.$id));
    }

    public function putHoliday(string $region, string $date, string $name, ?string $by = null): array
    {
        return $this->send('PUT', $this->holidayPath($region, $date), array_filter(['name' => $name, 'by' => $by], fn ($v) => $v !== null));
    }

    public function removeHoliday(string $region, string $date, ?string $by = null): array
    {
        return $this->send('DELETE', $this->holidayPath($region, $date), array_filter(['by' => $by], fn ($v) => $v !== null));
    }

    public function proposeHoliday(string $region, string $date, string $name, bool $estimated = false, array $sources = [], string $source = 'research'): array
    {
        return $this->send('POST', $this->holidayPath($region, $date).'/propose', [
            'name' => $name, 'estimated' => $estimated, 'sources' => array_values($sources), 'source' => $source,
        ]);
    }

    public function confirmHoliday(string $region, string $date, ?string $by = null): array
    {
        return $this->send('POST', $this->holidayPath($region, $date).'/confirm', array_filter(['by' => $by], fn ($v) => $v !== null));
    }

    public function rejectHoliday(string $region, string $date, ?string $by = null): array
    {
        return $this->send('POST', $this->holidayPath($region, $date).'/reject', array_filter(['by' => $by], fn ($v) => $v !== null));
    }

    private function holidayPath(string $region, string $date): string
    {
        return 'api/v1/holidays/'.rawurlencode($region).'/'.rawurlencode($date);
    }

    private function bookingAction(string $bookingId, string $action, array $body): Booking
    {
        return Booking::fromArray($this->send('POST', 'api/v1/bookings/'.rawurlencode($bookingId).'/'.$action, array_filter($body, fn ($v) => $v !== null)));
    }

    public function adoptConnections(array $rows): array
    {
        return $this->send('POST', 'api/v1/connections/adopt', ['connections' => array_values($rows)]);
    }

    /** @return array<string, mixed> the response's `data` */
    private function send(string $method, string $path, array $body = []): array
    {
        $options = $method === 'GET' ? ['query' => $body] : ($body === [] ? [] : ['json' => $body]);
        $options['headers'] = ['Authorization' => 'Bearer '.$this->trustKey, 'Accept' => 'application/json']
            + ($this->clock !== null ? ['X-Qa-Clock' => (string) $this->clock] : []);
        $options['http_errors'] = false;

        try {
            $response = $this->http->request($method, $path, $options);
        } catch (ConnectException $e) {
            throw new CalendarServiceUnavailable('calendar-service is unreachable: '.$e->getMessage(), 'unreachable', 0);
        } catch (GuzzleException $e) {
            throw new CalendarServiceUnavailable('calendar-service request failed: '.$e->getMessage(), 'transport', 0);
        }

        $json = json_decode((string) $response->getBody(), true);
        $json = is_array($json) ? $json : [];

        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            return (array) ($json['data'] ?? []);
        }

        throw self::errorFor($response, $json);
    }

    /** ONE translation from the service's error envelope to the typed exceptions. */
    public static function errorFor(ResponseInterface $response, array $json): CalendarServiceException
    {
        $status = $response->getStatusCode();
        $errors = $json['errors'] ?? [];
        $code = is_array($errors) && is_string($errors['code'] ?? null) ? $errors['code'] : null;
        $message = (string) ($json['message'] ?? "calendar-service answered {$status}");
        $list = is_array($errors) && array_is_list($errors) ? $errors : [];
        $alternative = is_array($errors) && is_string($errors['alternative'] ?? null) ? $errors['alternative'] : null;

        return match (true) {
            $code === 'slot_unavailable' => new SlotUnavailable($message, $code, $status),
            $code === 'hold_expired' || $status === 410 => new HoldExpired($message, $code, $status),
            $status === 404 => new CalendarNotFound($message, $code, $status),
            $status >= 500 || $status === 429 => new CalendarServiceUnavailable($message, $code ?? 'server_error', $status),
            in_array($status, [409, 422], true) => new CalendarRequestRejected($message, $code, $status, $list, $alternative),
            // 401: this product's trust key is missing, wrong or revoked. A deployment fault.
            default => new CalendarServiceException($message, $code ?? 'unexpected', $status, $list),
        };
    }
}
