#include "core/lyrics_model.h"

#include "core/bridge/convert.h"

#include <QJsonObject>
#include <QPointer>

#include <cmath>

namespace baander::core {

LyricsModel::LyricsModel(QObject *parent)
    : QObject(parent)
{
}

LyricsModel::LyricsModel(ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void LyricsModel::setApiClient(ApiClient *api)
{
    if (api_ == api) return;
    api_ = api;
    ++generation_;
}

void LyricsModel::setState(const QString &state)
{
    if (state_ == state) return;
    state_ = state;
    emit stateChanged();
}

void LyricsModel::setErrorMessage(const QString &message)
{
    if (errorMessage_ == message) return;
    errorMessage_ = message;
    emit stateChanged();
}

void LyricsModel::clearLyrics()
{
    plainLyrics_.clear();
    syncedLyrics_.clear();
    plainLines_.clear();
    syncedLines_.clear();
    lineVariants_.clear();
    instrumental_ = false;
    source_.clear();
    emit lyricsChanged();
    updateCurrentLine();
}

void LyricsModel::applyLyrics(const QString &plain, const QString &synced, bool instrumental,
                              const QString &source)
{
    plainLyrics_ = plain;
    syncedLyrics_ = synced;
    instrumental_ = instrumental;
    source_ = source;

    plainLines_.clear();
    if (!plain.isEmpty()) {
        const std::string text = toCore(plain);
        for (const std::string_view line : client::textLines(text)) plainLines_.append(toQt(line));
    }

    syncedLines_ = client::parseLrc(toCore(synced));
    lineVariants_.clear();
    for (const client::LyricLine &line : syncedLines_) {
        lineVariants_.append(QVariantMap{
            {QStringLiteral("timestamp"), line.timestamp},
            {QStringLiteral("content"), toQt(line.text)},
        });
    }
    emit lyricsChanged();
    updateCurrentLine();
}

void LyricsModel::updateCurrentLine()
{
    const int line = lineIndexForPosition(position_);
    if (line == currentLine_) return;
    currentLine_ = line;
    emit currentLineChanged();
}

void LyricsModel::load(const QString &songId)
{
    const QString requested = songId.trimmed();
    if (requested.isEmpty()) {
        clear();
        return;
    }
    const quint64 generation = ++generation_;
    if (songId_ != requested) {
        songId_ = requested;
        emit songIdChanged();
    }
    clearLyrics();
    setErrorMessage({});
    setState(QStringLiteral("loading"));
    if (api_ == nullptr) {
        setErrorMessage(QStringLiteral("No API client is available."));
        setState(QStringLiteral("error"));
        return;
    }

    QPointer<LyricsModel> self(this);
    api_->get(QStringLiteral("/api/songs/") + requested + QStringLiteral("/lyrics"),
              [self, generation](const ApiResponse &response) {
                  if (!self || self->generation_ != generation) return;
                  if (!response.ok) {
                      if (response.status == 404) {
                          self->setErrorMessage({});
                          self->setState(QStringLiteral("empty"));
                          return;
                      }
                      self->setErrorMessage(response.failure.explained ? toQt(response.failure.message)
                                                                       : QStringLiteral("The lyrics could not be loaded."));
                      self->setState(QStringLiteral("error"));
                      return;
                  }
                  const QJsonValue data = response.json.object().value(QStringLiteral("data"));
                  if (!data.isObject()) {
                      self->setErrorMessage({});
                      self->setState(QStringLiteral("empty"));
                      return;
                  }
                  const QJsonObject object = data.toObject();
                  const QString plain = object.value(QStringLiteral("plainLyrics")).toString();
                  const QString synced = object.value(QStringLiteral("syncedLyrics")).toString();
                  const bool instrumental = object.value(QStringLiteral("isInstrumental")).toBool(false);
                  const QString source = object.value(QStringLiteral("source")).toString();
                  self->applyLyrics(plain, synced, instrumental, source);
                  self->setErrorMessage({});
                  const bool hasLyrics = !plain.trimmed().isEmpty() || !synced.trimmed().isEmpty();
                  self->setState(hasLyrics || instrumental ? QStringLiteral("ready")
                                                           : QStringLiteral("empty"));
              });
}

void LyricsModel::reload()
{
    if (!songId_.isEmpty()) load(songId_);
}

void LyricsModel::clear()
{
    ++generation_;
    const bool hadSong = !songId_.isEmpty();
    songId_.clear();
    if (hadSong) emit songIdChanged();
    clearLyrics();
    setErrorMessage({});
    setState(QStringLiteral("idle"));
}

int LyricsModel::lineIndexForPosition(double seconds) const
{
    return client::lyricLineAt(syncedLines_, seconds);
}

void LyricsModel::setPosition(double position)
{
    if (!std::isfinite(position)) return;
    if (position_ == position) return;
    position_ = position;
    emit positionChanged();
    updateCurrentLine();
}

} // namespace baander::core
