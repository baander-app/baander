#include "playback/radio_player.h"

#include "core/bridge/qt_loop_host.h"

#include <QJsonObject>

namespace baander::playback {

namespace {

QString failureOf(const std::expected<void, std::string> &outcome)
{
    return outcome ? QString() : core::toQt(outcome.error());
}

client::Json stationOf(const QVariantMap &station)
{
    return core::jsonToCore(QJsonObject::fromVariantMap(station));
}

} // namespace

RadioPlayer::RadioPlayer(client::MusicPlayback &playback, QObject *parent)
    : QObject(parent), player_(core::appLoop(), playback)
{
    scope_.connect(player_.changed, [this] { emit changed(); });
}

QVariant RadioPlayer::station() const
{
    if (player_.station().isNull()) return QVariant::fromValue(nullptr);
    return core::objectToQt(player_.station()).toVariantMap();
}

QString RadioPlayer::play(const QVariantMap &station)
{
    return failureOf(player_.play(stationOf(station)));
}

QString RadioPlayer::toggle(const QVariantMap &station)
{
    return failureOf(player_.toggle(stationOf(station)));
}

} // namespace baander::playback
