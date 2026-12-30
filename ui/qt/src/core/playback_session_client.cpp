#include "core/playback_session_client.h"

#include "core/api_client.h"
#include "core/bridge/qt_loop_host.h"
#include "core/device_identity.h"
#include "core/live_socket.h"
#include "core/playback_endpoint_client.h"

#include <QDir>
#include <QSysInfo>
#include <QVariantMap>

#include <utility>

namespace baander::core {

namespace {

client::PlaybackDevice thisDevice(const QString &deviceId)
{
    const QString host = QSysInfo::machineHostName();
    // The members in TV mode have no controls for books and episodes.
    std::vector<std::string> capabilities = playbackCapabilities();
    capabilities.emplace_back("spoken");
    return {
        .id = toCore(deviceId),
        .name = toCore(host.isEmpty() ? QStringLiteral("Bånder desktop") : host.left(128)),
        .kind = "browser",
        .capabilities = std::move(capabilities),
        .pageId = toCore(processPageIdentity()),
    };
}

} // namespace

PlaybackSessionClient::PlaybackSessionClient(PlaybackAuthority *authority, client::PlaybackAdapter &player, SongLookup *songs,
                                             const QString &directory, const PlaybackSessionTimings &timings,
                                             QObject *parent)
    : PlaybackSessionClient(nullptr, &player, authority, songs, directory, timings, parent)
{
}

PlaybackSessionClient::PlaybackSessionClient(PlaybackAuthority *authority, PlaybackAdapter *player, SongLookup *songs,
                                             const QString &directory, const PlaybackSessionTimings &timings,
                                             QObject *parent)
    : PlaybackSessionClient(std::make_unique<CorePlaybackAdapter>(player), nullptr, authority, songs, directory, timings, parent)
{
}

PlaybackSessionClient::PlaybackSessionClient(std::unique_ptr<CorePlaybackAdapter> own, client::PlaybackAdapter *player,
                                             PlaybackAuthority *authority, SongLookup *songs, const QString &directory,
                                             const PlaybackSessionTimings &timings, QObject *parent)
    : QObject(parent)
    , player_(std::move(own))
    , storage_(directory)
    , lock_(QDir(directory).filePath(QStringLiteral("playback-recovery/instance.lock")))
    , deviceId_(DeviceIdentity(directory).id())
    , store_(appLoop(), storage_, log_, lock_, toCore(deviceId_))
    , session_(appLoop(), log_, authority->coreAuthority(), player_ != nullptr ? *player_ : *player, songs->coreLookup(), store_, thisDevice(deviceId_), timings)
{
    scope_.connect(session_.changed, [this] { emit changed(); });
    scope_.connect(session_.positionChanged, [this] { emit positionChanged(); });
    scope_.connect(session_.failed, [this](const std::string &message) { emit failed(toQt(message)); });
    scope_.connect(session_.mirrorRequested, [this](const client::Json::Array &tracks, int index, bool playing) {
        emit mirrorRequested(tracksToQt(tracks), index, playing);
    });
    scope_.connect(session_.mirrorEnded, [this](bool keepQueue) { emit mirrorEnded(keepQueue); });
    scope_.connect(session_.releaseRequested, [this] { emit releaseRequested(); });
    scope_.connect(session_.playRequested, [this](const client::PlaybackIntent &intent) { emit playRequested(intentToQt(intent)); });
}

void PlaybackSessionClient::attach(ApiClient *api, const QString &account, LiveSocket *socket)
{
    if (api == nullptr || socket == nullptr || account.isEmpty()) return leave();
    attached_ = std::make_unique<QObject>();
    connect(api, &QObject::destroyed, attached_.get(), [this] { session_.detach(); });
    connect(socket, &QObject::destroyed, attached_.get(), [this] { session_.detach(); });
    session_.attach(api->coreClient(), toCore(account), socket->coreSocket());
}

QVariantList PlaybackSessionClient::destinations() const
{
    QVariantList result;
    for (const client::PlaybackDestination &destination : session_.destinations()) {
        result.append(QVariantMap{
            {QStringLiteral("incarnationId"), toQt(destination.incarnationId)},
            {QStringLiteral("name"), toQt(destination.name)},
            {QStringLiteral("kind"), toQt(destination.kind)},
            {QStringLiteral("local"), destination.local},
            {QStringLiteral("active"), destination.active},
            {QStringLiteral("compatible"), destination.compatible},
        });
    }
    return result;
}

} // namespace baander::core
