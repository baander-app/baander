#include "playback/radio_player.h"

#include "core/bridge/qt_loop_host.h"

namespace baander::playback {

namespace {

QString failureOf(const std::expected<void, std::string> &outcome)
{
    return outcome ? QString() : core::toQt(outcome.error());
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
    return core::mapToQt(player_.station());
}

QString RadioPlayer::play(const QVariantMap &station)
{
    return failureOf(player_.play(core::mapToCore(station)));
}

QString RadioPlayer::toggle(const QVariantMap &station)
{
    return failureOf(player_.toggle(core::mapToCore(station)));
}

} // namespace baander::playback
