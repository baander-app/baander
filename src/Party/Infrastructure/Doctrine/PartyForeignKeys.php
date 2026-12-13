<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

/**
 * Constraints on party columns mapped as scalar IDs.
 *
 * Deleting a user, a video or a song never deletes a party: the party loses its host, and a
 * queued item its media or its adder, while the user's own participation, invitation, bar and
 * join request go with the user. A party room goes with its owner, and the people it remembers
 * with the room or their own account; a party outlives its room without one.
 */
final class PartyForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_party_sessions_host_user_id', 'party_sessions', 'host_user_id', 'users', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_party_sessions_current_item_id', 'party_sessions', 'current_item_id', 'party_items', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_party_items_session_id', 'party_items', 'session_id', 'party_sessions', 'id', 'CASCADE');
        // An item without its media is unavailable; chk_party_items_media allows only that reference to go.
        yield new ForeignKeyDeclaration('fk_party_items_video_id', 'party_items', 'video_id', 'videos', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_party_items_song_id', 'party_items', 'song_id', 'songs', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_party_items_added_by', 'party_items', 'added_by', 'users', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_party_participants_session_id', 'party_participants', 'session_id', 'party_sessions', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_participants_user_id', 'party_participants', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_invitations_user_id', 'party_invitations', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_bars_session_id', 'party_bars', 'session_id', 'party_sessions', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_bars_user_id', 'party_bars', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_join_requests_session_id', 'party_join_requests', 'session_id', 'party_sessions', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_join_requests_user_id', 'party_join_requests', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_command_receipts_session_id', 'party_command_receipts', 'session_id', 'party_sessions', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_events_session_id', 'party_events', 'session_id', 'party_sessions', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_events_user_id', 'party_events', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_sessions_room_id', 'party_sessions', 'room_id', 'party_rooms', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_party_rooms_owner_user_id', 'party_rooms', 'owner_user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_room_members_room_id', 'party_room_members', 'room_id', 'party_rooms', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_party_room_members_user_id', 'party_room_members', 'user_id', 'users', 'id', 'CASCADE');
    }
}
