#pragma once

#include "core/api_client.h"
#include "core/bridge/convert.h"

#include "baander/client/library/lyrics.h"

#include <QObject>
#include <QString>
#include <QStringList>
#include <QVariantList>

namespace baander::core {

/** The client core's PlayingLyrics for QML: the lyrics of the song now playing. */
class LyricsModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString songId READ songId NOTIFY songIdChanged)
    /** `idle`, `loading`, `ready`, `empty` or `error`. */
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY stateChanged)
    Q_PROPERTY(QString plainLyrics READ plainLyrics NOTIFY lyricsChanged)
    Q_PROPERTY(QString syncedLyrics READ syncedLyrics NOTIFY lyricsChanged)
    Q_PROPERTY(QStringList plainLines READ plainLines NOTIFY lyricsChanged)
    /** The lines with a time, each `{timestamp, content}`. */
    Q_PROPERTY(QVariantList lines READ lines NOTIFY lyricsChanged)
    Q_PROPERTY(bool hasSyncedLyrics READ hasSyncedLyrics NOTIFY lyricsChanged)
    Q_PROPERTY(bool hasPlainLyrics READ hasPlainLyrics NOTIFY lyricsChanged)
    Q_PROPERTY(bool instrumental READ isInstrumental NOTIFY lyricsChanged)
    Q_PROPERTY(QString source READ source NOTIFY lyricsChanged)
    Q_PROPERTY(double position READ position WRITE setPosition NOTIFY positionChanged)
    Q_PROPERTY(int currentLine READ currentLine NOTIFY currentLineChanged)

public:
    explicit LyricsModel(QObject *parent = nullptr) : LyricsModel(nullptr, parent) {}
    explicit LyricsModel(ApiClient *api, QObject *parent = nullptr);

    void setApiClient(ApiClient *api);
    ApiClient *apiClient() const { return api_; }

    QString songId() const { return songId_; }
    QString state() const { return state_; }
    QString errorMessage() const { return errorMessage_; }
    QString plainLyrics() const { return plainLyrics_; }
    QString syncedLyrics() const { return syncedLyrics_; }
    QStringList plainLines() const;
    QVariantList lines() const { return lines_; }
    bool hasSyncedLyrics() const { return !lines_.isEmpty(); }
    bool hasPlainLyrics() const { return !plainLyrics_.trimmed().isEmpty(); }
    bool isInstrumental() const { return lyrics_.isInstrumental(); }
    QString source() const { return toQt(lyrics_.source()); }
    double position() const { return lyrics_.position(); }
    int currentLine() const { return currentLine_; }

    Q_INVOKABLE void load(const QString &songId) { lyrics_.load(toCore(songId)); }
    Q_INVOKABLE void reload() { lyrics_.reload(); }
    Q_INVOKABLE void clear() { lyrics_.clear(); }
    Q_INVOKABLE int lineIndexForPosition(double seconds) const { return client::lyricLineAt(lyrics_.lines(), seconds); }
    Q_INVOKABLE void setPosition(double position);

signals:
    void songIdChanged();
    void stateChanged();
    void lyricsChanged();
    void positionChanged();
    void currentLineChanged();

private:
    void show();
    void showCurrentLine();

    ApiClient *api_ = nullptr;
    client::PlayingLyrics lyrics_;
    QString songId_;
    QString state_;
    QString errorMessage_;
    QString plainLyrics_;
    QString syncedLyrics_;
    QVariantList lines_;
    int currentLine_ = -1;
    client::Scope scope_;
};

} // namespace baander::core
