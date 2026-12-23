#include "core/lyrics_model.h"

#include "core/bridge/qt_loop_host.h"

#include <utility>

namespace baander::core {

namespace {

QString nameOf(client::PlayingLyrics::State state)
{
    using enum client::PlayingLyrics::State;
    switch (state) {
    case Idle: return QStringLiteral("idle");
    case Loading: return QStringLiteral("loading");
    case Ready: return QStringLiteral("ready");
    case Empty: return QStringLiteral("empty");
    case Error: return QStringLiteral("error");
    }
    return {};
}

} // namespace

LyricsModel::LyricsModel(ApiClient *api, QObject *parent)
    : QObject(parent)
    , lyrics_(appLoop())
    , state_(nameOf(lyrics_.state()))
{
    scope_.connect(lyrics_.changed, [this] { show(); });
    setApiClient(api);
}

void LyricsModel::setApiClient(ApiClient *api)
{
    if (std::exchange(api_, api) != api) lyrics_.setApiClient(api == nullptr ? nullptr : &api->coreClient());
}

QStringList LyricsModel::plainLines() const
{
    if (lyrics_.plain().empty()) return {};
    return listToQt(client::textLines(lyrics_.plain()), [](std::string_view line) { return toQt(line); });
}

void LyricsModel::setPosition(double position)
{
    const double before = lyrics_.position();
    lyrics_.setPosition(position);
    if (lyrics_.position() == before) return;
    emit positionChanged();
    showCurrentLine();
}

void LyricsModel::show()
{
    const bool otherSong = std::exchange(songId_, toQt(lyrics_.song())) != songId_;
    plainLyrics_ = toQt(lyrics_.plain());
    syncedLyrics_ = toQt(lyrics_.synced());
    lines_.clear();
    for (const client::LyricLine &line : lyrics_.lines()) {
        lines_.append(QVariantMap{{QStringLiteral("timestamp"), line.timestamp}, {QStringLiteral("content"), toQt(line.text)}});
    }
    const bool otherError = std::exchange(errorMessage_, toQt(lyrics_.errorMessage())) != errorMessage_;
    const bool otherState = std::exchange(state_, nameOf(lyrics_.state())) != state_;
    if (otherSong) emit songIdChanged();
    emit lyricsChanged();
    showCurrentLine();
    if (otherState || otherError) emit stateChanged();
}

void LyricsModel::showCurrentLine()
{
    if (std::exchange(currentLine_, lyrics_.currentLine()) != currentLine_) emit currentLineChanged();
}

} // namespace baander::core
