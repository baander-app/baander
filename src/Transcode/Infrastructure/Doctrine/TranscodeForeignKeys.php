<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

/** Foreign keys for Transcode fields mapped as scalar identifiers. */
final class TranscodeForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_audio_rendition_runtime_requester_user_id', 'audio_rendition_runtime', 'requester_user_id', 'users', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_disc_menu_sessions_owner_user_id', 'disc_menu_sessions', 'owner_user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_disc_menu_sessions_video_id', 'disc_menu_sessions', 'video_id', 'videos', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_transcode_control_receipts_session_id', 'transcode_control_receipts', 'session_id', 'transcode_sessions', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_transcode_jobs_owner_user_id', 'transcode_jobs', 'owner_user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_transcode_runtime_state_job_id', 'transcode_runtime_state', 'job_id', 'transcode_jobs', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_transcode_runtime_state_session_id', 'transcode_runtime_state', 'session_id', 'transcode_sessions', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_transcode_sessions_user_id', 'transcode_sessions', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_transcode_jobs_video_id', 'transcode_jobs', 'video_id', 'videos', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_transcode_sessions_video_id', 'transcode_sessions', 'video_id', 'videos', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_transcode_jobs_party_id', 'transcode_jobs', 'party_id', 'party_sessions', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_transcode_jobs_party_item_id', 'transcode_jobs', 'party_item_id', 'party_items', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_transcode_sessions_party_id', 'transcode_sessions', 'party_id', 'party_sessions', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_transcode_sessions_party_item_id', 'transcode_sessions', 'party_item_id', 'party_items', 'id', 'SET NULL');
    }
}
