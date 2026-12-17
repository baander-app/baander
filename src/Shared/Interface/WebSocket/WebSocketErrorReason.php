<?php

declare(strict_types=1);

namespace App\Shared\Interface\WebSocket;

/**
 * The `reason` of an `error` or `session.error` frame that the socket names itself. A refusal
 * whose ConflictException carries a `details.reason`, such as a PartyRefusal, sends that code
 * instead.
 */
enum WebSocketErrorReason: string
{
    case RateLimited = 'rate_limited';
    case InvalidJson = 'invalid_json';
    case InvalidMessage = 'invalid_message';
    case NotAuthenticated = 'not_authenticated';
    case InsufficientScope = 'insufficient_scope';
    case UnknownMessageType = 'unknown_message_type';
    case UnknownRoom = 'unknown_room';
    case PartyRoomRequiresPartyJoin = 'party_room_requires_party_join';
    case RoomLimitReached = 'room_limit_reached';
    case PartyNotFound = 'party_not_found';
    case PartyOperationRefused = 'party_operation_refused';
    case PartyJoinFailed = 'party_join_failed';
    case PartyLeaveFailed = 'party_leave_failed';
    case PartyOperationFailed = 'party_operation_failed';
    case PartyClockUnavailable = 'party_clock_unavailable';
    case IdentityLookupUnavailable = 'identity_lookup_unavailable';
    case TranscodeSessionNotFound = 'transcode_session_not_found';
    case TranscodePositionFailed = 'transcode_position_failed';
    case PlaybackRefused = 'playback_refused';
    case PlaybackFailed = 'playback_failed';
}
