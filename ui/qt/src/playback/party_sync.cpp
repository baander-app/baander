#include "playback/party_sync.h"

#include "core/bridge/qt_loop_host.h"

namespace baander::playback {

using core::toCore;
using core::toQt;

PartyPlayback::PartyPlayback(core::PartyClient *client, client::PartyPlayer &player, core::PlaybackAuthority *authority,
                             const QString &deviceId, QObject *parent)
    : QObject(parent)
    , client_(client->coreClient())
    , playback_(core::appLoop(), client_, player, authority->coreAuthority(), toCore(deviceId))
{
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
