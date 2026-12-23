#pragma once

#include "baander/client/playback/playback_adapter.h"

#include <QDateTime>
#include <QJsonObject>
#include <QString>
#include <QStringList>

#include <functional>
#include <optional>

namespace baander::core {

/** The client core's PlaybackCommand in Qt's types. */
struct PlaybackCommand
{
    QString id;
    QString attemptId;
    int revision = 0;
    QString incarnationId;
    int epoch = 0;
    QString type;
    QJsonObject payload;
    QDateTime expiresAt;
};

PlaybackCommand commandToQt(const client::PlaybackCommand &command);

struct PlaybackObservation
{
    QString observedState = QStringLiteral("stopped");
    double position = 0.0;
    std::optional<double> volume;
};

/** What a player holds, in the playback protocol's terms. */
struct PlaybackContent
{
    /** Empty when nothing here could play on another device, as with a radio stream or a disc menu. */
    QJsonObject media;
    /** The queued songs behind a song; empty for a video. */
    QStringList queue;
    int index = 0;
    /** `media` is loaded; otherwise it is the queued track that would play next. */
    bool loaded = false;
    /** The player is in use, by `media` or by something only this device can play. */
    bool busy = false;
};

/** The outcome of one adapter step. `rejectionReason` is one of the server's. */
struct PlaybackAdapterResult
{
    bool ok = true;
    PlaybackObservation observation;
    QString rejectionReason;
    QString error;
};

using PlaybackAdapterCallback = std::function<void(const PlaybackAdapterResult &)>;

/**
 * The player behind a playback endpoint. The core delivers commands asynchronously; the player
 * reports what it observed and, for a refused prepare, why using one of the server's rejection
 * reasons. An empty reason on a refused prepare becomes `unknown`, never a silent rejection.
 */
class PlaybackAdapter
{
public:
    virtual ~PlaybackAdapter() = default;

    virtual void prepare(const PlaybackCommand &command, PlaybackAdapterCallback done);
    virtual void quiesce(PlaybackAdapterCallback done);
    virtual void execute(const PlaybackCommand &command, PlaybackAdapterCallback done);
    virtual void stop(PlaybackAdapterCallback done);
    virtual PlaybackObservation observe();
    virtual PlaybackContent content();

    /** Drops media only prepared for a transfer the session no longer names. */
    virtual void dropPreparation();
    /** Silences media still playing after the session stopped naming this page. */
    virtual void silenceLostPlayback();
};

/**
 * Lets an endpoint reach a player only while `open` holds. A closed gate refuses media as busy and
 * answers everything that silences or observes as already stopped, so an endpoint that no longer
 * owns the player cannot stop what it plays for somebody else.
 */
class GatedPlaybackAdapter : public PlaybackAdapter
{
public:
    GatedPlaybackAdapter(PlaybackAdapter *player, std::function<bool()> open);

    void prepare(const PlaybackCommand &command, PlaybackAdapterCallback done) override;
    void quiesce(PlaybackAdapterCallback done) override;
    void execute(const PlaybackCommand &command, PlaybackAdapterCallback done) override;
    void stop(PlaybackAdapterCallback done) override;
    PlaybackObservation observe() override;
    void dropPreparation() override;
    void silenceLostPlayback() override;

private:
    PlaybackAdapter *player_;
    std::function<bool()> open_;
};

/** A player with Qt's types as the client core uses it. The player has to outlive it. */
class CorePlaybackAdapter final : public client::PlaybackAdapter
{
public:
    explicit CorePlaybackAdapter(core::PlaybackAdapter *player) : player_(player) {}

    core::PlaybackAdapter *player() const { return player_; }

    void prepare(const client::PlaybackCommand &command, Done done) override;
    void quiesce(Done done) override;
    void execute(const client::PlaybackCommand &command, Done done) override;
    void stop(Done done) override;
    client::PlaybackObservation observe() override;
    client::PlaybackContent content() override;
    void dropPreparation() override { player_->dropPreparation(); }
    void silenceLostPlayback() override { player_->silenceLostPlayback(); }

private:
    core::PlaybackAdapter *player_;
};

/** A rejected prepare always names a reason; an unknown reason string becomes `unknown`. */
QString normalizedRejectionReason(const QString &reason);

} // namespace baander::core
