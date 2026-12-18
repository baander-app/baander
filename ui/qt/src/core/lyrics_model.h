#pragma once

#include "core/api_client.h"

#include <QList>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QVariantList>

namespace baander::core {

/** One timed lyric line parsed from an LRC document. */
struct LyricLine
{
    double timestamp = 0;
    QString content;
};

/**
 * Parses LRC text into timestamp-ordered lines. The [offset:] tag, when present, shifts every
 * line by that many milliseconds; otherwise lines are shifted by defaultOffsetSeconds, matching
 * the web player's lyric synchronizer.
 */
QList<LyricLine> parseLrcLyrics(const QString &text, double defaultOffsetSeconds = -0.15);

/** Index of the last line at or before seconds, or -1 before the first line. */
int lyricLineIndexForPosition(const QList<LyricLine> &lines, double seconds);

/**
 * Cached lyrics for the song now playing. It fetches `/api/songs/{publicId}/lyrics` through
 * the member's ApiClient, exposes synced LRC lines and plain text, and tracks the active line
 * for the playback position the screen feeds it.
 */
class LyricsModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString songId READ songId NOTIFY songIdChanged)
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY stateChanged)
    Q_PROPERTY(QString plainLyrics READ plainLyrics NOTIFY lyricsChanged)
    Q_PROPERTY(QString syncedLyrics READ syncedLyrics NOTIFY lyricsChanged)
    Q_PROPERTY(QStringList plainLines READ plainLines NOTIFY lyricsChanged)
    Q_PROPERTY(QVariantList lines READ lines NOTIFY lyricsChanged)
    Q_PROPERTY(bool hasSyncedLyrics READ hasSyncedLyrics NOTIFY lyricsChanged)
    Q_PROPERTY(bool hasPlainLyrics READ hasPlainLyrics NOTIFY lyricsChanged)
    Q_PROPERTY(bool instrumental READ isInstrumental NOTIFY lyricsChanged)
    Q_PROPERTY(QString source READ source NOTIFY lyricsChanged)
    Q_PROPERTY(double position READ position WRITE setPosition NOTIFY positionChanged)
    Q_PROPERTY(int currentLine READ currentLine NOTIFY currentLineChanged)

public:
    explicit LyricsModel(QObject *parent = nullptr);
    explicit LyricsModel(ApiClient *api, QObject *parent = nullptr);

    void setApiClient(ApiClient *api);
    ApiClient *apiClient() const { return api_; }

    QString songId() const { return songId_; }
    QString state() const { return state_; }
    QString errorMessage() const { return errorMessage_; }
    QString plainLyrics() const { return plainLyrics_; }
    QString syncedLyrics() const { return syncedLyrics_; }
    QStringList plainLines() const { return plainLines_; }
    QVariantList lines() const { return lineVariants_; }
    bool hasSyncedLyrics() const { return !syncedLines_.isEmpty(); }
    bool hasPlainLyrics() const { return !plainLyrics_.trimmed().isEmpty(); }
    bool isInstrumental() const { return instrumental_; }
    QString source() const { return source_; }
    double position() const { return position_; }
    int currentLine() const { return currentLine_; }

    Q_INVOKABLE void load(const QString &songId);
    Q_INVOKABLE void reload();
    Q_INVOKABLE void clear();
    Q_INVOKABLE int lineIndexForPosition(double seconds) const;
    Q_INVOKABLE void setPosition(double position);

signals:
    void songIdChanged();
    void stateChanged();
    void lyricsChanged();
    void positionChanged();
    void currentLineChanged();

private:
    void setState(const QString &state);
    void setErrorMessage(const QString &message);
    void clearLyrics();
    void applyLyrics(const QString &plain, const QString &synced, bool instrumental,
                     const QString &source);
    void updateCurrentLine();

    ApiClient *api_ = nullptr;
    QString songId_;
    QString state_ = QStringLiteral("idle");
    QString errorMessage_;
    QString plainLyrics_;
    QString syncedLyrics_;
    QStringList plainLines_;
    QList<LyricLine> syncedLines_;
    QVariantList lineVariants_;
    bool instrumental_ = false;
    QString source_;
    double position_ = 0;
    int currentLine_ = -1;
    quint64 generation_ = 0;
};

} // namespace baander::core
