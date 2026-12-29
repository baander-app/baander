#pragma once

#include "playback/media_backend.h"

#include <QList>
#include <QMap>
#include <QMetaObject>
#include <QPair>
#include <QString>
#include <QStringList>
#include <QVariant>
#include <QVariantMap>

#include <algorithm>
#include <utility>

/**
 * Plays nothing, but keeps a playlist and reports it as mpv does: entries are numbered, an event
 * carries its entry's number, and it arrives after the call that caused it has returned.
 */
class FakeMusicBackend : public baander::playback::MediaBackend
{
public:
    struct LoadCall
    {
        QString url;
        double start = 0;
        bool paused = false;
        QString audioFilter;
    };

    struct Entry
    {
        qint64 id = -1;
        QString url;
        /** The `af` that this entry names. */
        QString audioFilter;
    };

    explicit FakeMusicBackend(double duration = 0) : duration_(duration) {}

    bool isAvailable() const override { return true; }

    bool initialize(const QMap<QString, QString> &options, QString *error) override
    {
        initializedOptions = options;
        ++initializeCount;
        properties.insert(QStringLiteral("volume"), 100.0);
        properties.insert(QStringLiteral("mute"), false);
        properties.insert(QStringLiteral("replaygain"), QStringLiteral("no"));
        properties.insert(QStringLiteral("audio-exclusive"), options.value(QStringLiteral("audio-exclusive")));
        if (error) error->clear();
        return true;
    }

    void setStreamOpener(baander::playback::MediaStreamOpener opener) override { streamOpener = std::move(opener); }

    bool load(const QString &url, double startSeconds, bool paused, const QString &audioFilter) override
    {
        loads.append(LoadCall{url, startSeconds, paused, audioFilter});
        ++loadCount;
        loadedUrl = url;
        endCurrent();
        playlist = {Entry{++lastEntryId_, url, audioFilter}};
        position_ = startSeconds;
        paused_ = paused;
        begin(0);
        return true;
    }

    void stop() override
    {
        ++stopCount;
        endCurrent();
        playlist.clear();
        position_ = 0;
        paused_ = false;
    }

    void setPaused(bool paused) override
    {
        if (paused_ == paused) return;
        paused_ = paused;
        emit pauseChanged(paused_);
    }

    void seek(double seconds) override
    {
        seeks.append(seconds);
        position_ = seconds;
        emit positionChanged(position_);
        later([this] { emit playbackRestarted(); });
    }

    bool selectTrackByStreamIndex(const QString &, int) override { return true; }
    bool selectSubtitleTrack(int) override { return true; }
    double position() const override { return position_; }
    double duration() const override { return duration_; }
    bool isPaused() const override { return paused_; }
    QVariantList tracks() const override { return {}; }
    qint64 lastEntryId() const override { return lastEntryId_; }
    QString propertyString(const QString &name) const override { return properties.value(name).toString(); }

    double propertyDouble(const QString &name, double fallback) const override
    {
        bool ok = false;
        const double value = properties.value(name).toDouble(&ok);
        return ok ? value : fallback;
    }

    bool setPropertyString(const QString &name, const QString &value) override
    {
        propertyWrites.append({name, value});
        if (name == QStringLiteral("volume")) properties.insert(name, value.toDouble());
        else properties.insert(name, value);
        emit propertyChanged(name, properties.value(name));
        return true;
    }

    bool command(const QStringList &arguments, QString *error) override
    {
        commands.append(arguments);
        if (error) error->clear();
        if (arguments.value(0) == QStringLiteral("loadfile") && arguments.value(2).startsWith(QStringLiteral("append"))) {
            const QString options = arguments.value(4);
            const qsizetype filter = options.indexOf(QStringLiteral(",af=%"));
            playlist.append(Entry{++lastEntryId_, arguments.value(1), filter < 0 ? QString() : options.section(QLatin1Char('%'), 2)});
            if (current < 0 && arguments.value(2) == QStringLiteral("append-play")) begin(playlist.size() - 1);
            return true;
        }
        if (arguments.value(0) == QStringLiteral("playlist-clear")) {
            const QList<Entry> kept = current < 0 ? QList<Entry>{} : QList<Entry>{playlist.at(current)};
            playlist = kept;
            current = kept.isEmpty() ? -1 : 0;
            return true;
        }
        return commandsSucceed;
    }

    bool observeProperty(const QString &) override { return true; }
    QVariant property(const QString &name) const override { return properties.value(name); }

    double volume() const { return properties.value(QStringLiteral("volume")).toDouble(); }

    QStringList playlistUrls() const
    {
        QStringList urls;
        for (const Entry &entry : playlist) urls.append(entry.url);
        return urls;
    }

    void emitDuration(double duration)
    {
        duration_ = duration;
        emit durationChanged(duration_);
    }

    void emitPosition(double position)
    {
        position_ = position;
        emit positionChanged(position_);
    }

    /** Ends the current entry and opens the one behind it. */
    void emitAdvance(double nextDuration = 0)
    {
        if (current < 0 || current + 1 >= playlist.size()) return;
        emit endFile(QStringLiteral("eof"), playlist.at(current++).id);
        position_ = 0;
        const qint64 id = playlist.at(current).id;
        properties.insert(QStringLiteral("af"), playlist.at(current).audioFilter);
        if (nextDuration > 0) emitDuration(nextDuration);
        emit fileLoaded(id);
    }

    /** Ends the current entry with nothing behind it. */
    void emitFinished(const QString &reason = QStringLiteral("eof"))
    {
        if (current >= 0) emit endFile(reason, playlist.at(std::exchange(current, -1)).id);
    }

    /** The address of the current entry turns out to be a playlist of these. */
    void emitRedirect(const QStringList &urls)
    {
        const Entry replaced = playlist.takeAt(current);
        for (qsizetype i = 0; i < urls.size(); ++i) playlist.insert(current + i, Entry{++lastEntryId_, urls.at(i), replaced.audioFilter});
        emit entryReplaced(replaced.id, lastEntryId_ - urls.size() + 1, static_cast<int>(urls.size()));
        emit endFile(QStringLiteral("redirect"), replaced.id);
        if (current < playlist.size()) begin(current);
        else current = -1;
    }

    void setAudioFormat(const QString &format, int sampleRate = 48000, int channels = 2,
                        const QString &outputFormat = QString(), int outputRate = 0, int outputChannels = 0)
    {
        const auto params = [](const QString &sampleFormat, int rate, int count) {
            return QVariantMap{
                {QStringLiteral("format"), sampleFormat},
                {QStringLiteral("samplerate"), rate},
                {QStringLiteral("channels"), count == 2 ? QStringLiteral("stereo") : QStringLiteral("mono")},
                {QStringLiteral("channel-count"), count},
            };
        };
        const QVariantMap input = params(format, sampleRate, channels);
        const QVariantMap output = params(outputFormat.isEmpty() ? format : outputFormat,
                                          outputRate > 0 ? outputRate : sampleRate,
                                          outputChannels > 0 ? outputChannels : channels);
        properties.insert(QStringLiteral("audio-params"), input);
        properties.insert(QStringLiteral("audio-out-params"), output);
        emit propertyChanged(QStringLiteral("audio-params"), input);
        emit propertyChanged(QStringLiteral("audio-out-params"), output);
    }

    void setVolume(double volume)
    {
        properties.insert(QStringLiteral("volume"), volume);
        emit propertyChanged(QStringLiteral("volume"), volume);
    }

    void setPausedForCache(bool waiting)
    {
        properties.insert(QStringLiteral("paused-for-cache"), waiting);
        emit propertyChanged(QStringLiteral("paused-for-cache"), waiting);
    }

    QList<double> volumeHistory() const
    {
        QList<double> history;
        for (const auto &write : propertyWrites) {
            if (write.first == QStringLiteral("volume")) history.append(write.second.toDouble());
        }
        return history;
    }

    /** The `af` of the entry that plays. */
    QString audioFilter() const { return properties.value(QStringLiteral("af")).toString(); }

    QMap<QString, QString> initializedOptions;
    baander::playback::MediaStreamOpener streamOpener;
    int initializeCount = 0;
    int stopCount = 0;
    int loadCount = 0;
    QString loadedUrl;
    bool commandsSucceed = true;
    /** What the next entries do: `loaded`, `error`, or nothing at all, as with a silent server. */
    QString outcome = QStringLiteral("loaded");
    QList<LoadCall> loads;
    QList<double> seeks;
    QList<QStringList> commands;
    QList<QPair<QString, QString>> propertyWrites;
    QList<Entry> playlist;
    /** The position of the playing entry in `playlist`; -1 while idle. */
    qsizetype current = -1;
    QMap<QString, QVariant> properties;

private:
    void begin(qsizetype index)
    {
        current = index;
        properties.insert(QStringLiteral("af"), playlist.at(index).audioFilter);
        later([this, id = playlist.at(index).id] {
            if (outcome == QStringLiteral("loaded")) {
                if (duration_ > 0) emit durationChanged(duration_);
                emit fileLoaded(id);
                emit playbackRestarted();
            } else if (outcome == QStringLiteral("error")) {
                current = -1;
                emit endFile(QStringLiteral("error"), id);
            }
        });
    }

    void endCurrent()
    {
        if (current < 0) return;
        later([this, id = playlist.at(current).id] { emit endFile(QStringLiteral("stop"), id); });
        current = -1;
    }

    template <typename Function>
    void later(Function function)
    {
        QMetaObject::invokeMethod(this, std::move(function), Qt::QueuedConnection);
    }

    qint64 lastEntryId_ = 0;
    double position_ = 0;
    double duration_ = 0;
    bool paused_ = false;
};
