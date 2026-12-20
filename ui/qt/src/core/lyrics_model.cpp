#include "core/lyrics_model.h"

#include "core/catalog_util.h"

#include <QJsonArray>
#include <QJsonObject>
#include <QPointer>
#include <QRegularExpression>

#include <algorithm>
#include <cmath>

namespace baander::core {

namespace {

const QStringList splitLines(const QString &text)
{
    return text.split(QRegularExpression(QStringLiteral("\r\n|\n|\r")));
}

} // namespace

QList<LyricLine> parseLrcLyrics(const QString &text, double defaultOffsetSeconds)
{
    static const QRegularExpression tagPattern(QStringLiteral("\\[([^\\]]*)\\]"));
    static const QRegularExpression timePattern(
        QStringLiteral("^\\s*(\\d+)\\s*:\\s*(\\d+(?:\\s*[.:]\\s*\\d+)?)\\s*$"));
    static const QRegularExpression infoPattern(QStringLiteral("^\\s*(\\w+)\\s*:(.*)$"));
    static const QRegularExpression leadingTags(QStringLiteral("^((?:\\[[^\\]]*\\])+)(.*)$"));

    QList<LyricLine> lines;
    double offsetSeconds = defaultOffsetSeconds;

    for (const QString &rawLine : splitLines(text)) {
        const QString line = rawLine.trimmed();
        if (line.isEmpty()) continue;
        const QRegularExpressionMatch leading = leadingTags.match(line);
        if (!leading.hasMatch()) continue;
        const QString tagsText = leading.captured(1);
        const QString content = leading.captured(2).trimmed();

        QList<double> timestamps;
        QRegularExpressionMatchIterator iterator = tagPattern.globalMatch(tagsText);
        while (iterator.hasNext()) {
            const QString tag = iterator.next().captured(1).trimmed();
            const QRegularExpressionMatch timeMatch = timePattern.match(tag);
            if (timeMatch.hasMatch()) {
                const double minutes = timeMatch.captured(1).toDouble();
                QString secondsText = timeMatch.captured(2);
                secondsText.replace(QLatin1Char(':'), QLatin1Char('.'));
                secondsText.remove(QLatin1Char(' '));
                timestamps.append(minutes * 60.0 + secondsText.toDouble());
                continue;
            }
            const QRegularExpressionMatch infoMatch = infoPattern.match(tag);
            if (infoMatch.hasMatch()
                && infoMatch.captured(1).compare(QStringLiteral("offset"), Qt::CaseInsensitive) == 0) {
                bool ok = false;
                const double milliseconds = infoMatch.captured(2).trimmed().toDouble(&ok);
                if (ok) offsetSeconds = milliseconds / 1000.0;
            }
        }
        for (const double timestamp : timestamps) {
            LyricLine lineEntry;
            lineEntry.timestamp = timestamp;
            lineEntry.content = content;
            lines.append(lineEntry);
        }
    }

    for (LyricLine &line : lines) {
        line.timestamp = std::max(0.0, line.timestamp + offsetSeconds);
    }
    std::stable_sort(lines.begin(), lines.end(), [](const LyricLine &left, const LyricLine &right) {
        return left.timestamp < right.timestamp;
    });
    return lines;
}

int lyricLineIndexForPosition(const QList<LyricLine> &lines, double seconds)
{
    if (lines.isEmpty() || !std::isfinite(seconds)) return -1;
    int low = 0;
    int high = static_cast<int>(lines.size()) - 1;
    int found = -1;
    while (low <= high) {
        const int middle = (low + high) / 2;
        if (lines.at(middle).timestamp <= seconds) {
            found = middle;
            low = middle + 1;
        } else {
            high = middle - 1;
        }
    }
    return found;
}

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
        for (QString line : splitLines(plain)) {
            if (line.endsWith(QLatin1Char('\r'))) line.chop(1);
            plainLines_.append(line);
        }
    }

    syncedLines_ = parseLrcLyrics(synced);
    lineVariants_.clear();
    lineVariants_.reserve(syncedLines_.size());
    for (const LyricLine &line : syncedLines_) {
        lineVariants_.append(QVariantMap{
            {QStringLiteral("timestamp"), line.timestamp},
            {QStringLiteral("content"), line.content},
        });
    }
    emit lyricsChanged();
    updateCurrentLine();
}

void LyricsModel::updateCurrentLine()
{
    if (syncedLines_.isEmpty()) {
        if (currentLine_ != -1) {
            currentLine_ = -1;
            emit currentLineChanged();
        }
        return;
    }
    const int line = lyricLineIndexForPosition(syncedLines_, position_);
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
                      self->setErrorMessage(apiErrorMessage(
                          response, QStringLiteral("The lyrics could not be loaded.")));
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
    return lyricLineIndexForPosition(syncedLines_, seconds);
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
