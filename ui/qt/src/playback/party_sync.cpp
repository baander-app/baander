#include "playback/party_sync.h"

#include "core/bridge/qt_loop_host.h"

namespace baander::playback {

using core::toCore;
using core::toQt;

namespace {

/** A party's player with Qt's types as the client core uses it. */
class CorePartyPlayer final : public client::PartyPlayer
{
public:
    explicit CorePartyPlayer(playback::PartyPlayer *player) : player_(player) {}

    void silence() override { player_->silence(); }

    void load(const client::PartyMedia &media, double position) override
    {
        player_->load({
            .party = toQt(media.party),
            .kind = media.kind,
            .mediaId = toQt(media.mediaId),
            .title = toQt(media.title),
            .subtitle = toQt(media.subtitle),
            .duration = media.duration,
        }, position);
    }

    void play() override { player_->play(); }
    void pause() override { player_->pause(); }
    void seek(double position) override { player_->seek(position); }
    void setSpeed(double speed) override { player_->setSpeed(speed); }
    void setVolume(double volume) override { player_->setVolume(volume); }
    void release() override { player_->release(); }

    client::PartyPlayerState state() const override
    {
        const PartyPlayerState state = player_->state();
        return {
            .load = state.load,
            .refusal = toCore(state.refusal),
            .paused = state.paused,
            .ended = state.ended,
            .settling = state.settling,
            .buffering = state.buffering,
            .position = state.position,
        };
    }

private:
    playback::PartyPlayer *player_;
};

} // namespace

PartyPlayback::PartyPlayback(core::PartyClient *client, PartyPlayer *player, core::PlaybackAuthority *authority,
                             const QString &deviceId, QObject *parent)
    : QObject(parent)
    , client_(client->coreClient())
    , player_(std::make_unique<CorePartyPlayer>(player))
    , playback_(core::appLoop(), client_, *player_, authority->coreAuthority(), toCore(deviceId))
{
    connect(player, &PartyPlayer::changed, this, [this] { player_->changed(); });
    scope_.connect(playback_.changed, [this] {
        party_ = core::objectToQt(client_.state()).toVariantMap();
        emit changed();
    });
    scope_.connect(playback_.pendingStartChanged, [this] { emit pendingStartChanged(); });
    scope_.connect(playback_.message, [this](const std::string &text, client::PartyMessageKind kind) {
        emit message(toQt(text), kind == client::PartyMessageKind::Error ? QStringLiteral("error") : QStringLiteral("info"));
    });
    scope_.connect(playback_.playRequested, [this](const client::PlaybackIntent &intent) { emit playRequested(core::intentToQt(intent)); });
    scope_.connect(client_.noticeReceived, [this](const std::string &session, const std::string &notice) {
        emit noticeReceived(toQt(session), toQt(notice));
    });
    scope_.connect(client_.memberEvent, [this](const std::string &user, const std::string &action, const std::string &reason) {
        emit memberEvent(toQt(user), toQt(action), toQt(reason));
    });
    scope_.connect(client_.refused, [this](const std::string &reason, const std::string &text) { emit refused(toQt(reason), toQt(text)); });
}

QVariantMap PartyPlayback::pendingStart() const
{
    const auto start = playback_.pendingStart();
    if (!start) return {};
    return {
        {QStringLiteral("title"), toQt(start->title)},
        {QStringLiteral("kind"), toQt(start->kind)},
        {QStringLiteral("addable"), start->addable},
    };
}

void PartyPlayback::resolvePendingStart(const QString &choice)
{
    using Choice = client::PartyStartChoice;
    playback_.resolvePendingStart(choice == QStringLiteral("leave") ? Choice::Leave
                                  : choice == QStringLiteral("add") ? Choice::Add
                                                                    : Choice::Cancel);
}

} // namespace baander::playback
