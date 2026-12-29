#pragma once

#include <QMap>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QVariant>
#include <QVariantList>

#include <functional>
#include <memory>

struct mpv_render_param;

namespace baander::playback {

/** Bytes the client fetches itself, which a backend reads on a thread of its own. */
class MediaByteStream
{
public:
    virtual ~MediaByteStream() = default;
    /** Blocks until bytes arrive. Returns 0 at the end and -1 after a failure or cancel(). */
    virtual qint64 read(char *buffer, qint64 capacity) = 0;
    /** Returns the new offset, or -1 where the stream does not reach it. */
    virtual qint64 seek(qint64 offset) = 0;
    /** Returns -1 while the size is unknown. */
    virtual qint64 size() = 0;
    /** Ends every current and future read; called from another thread than read(). */
    virtual void cancel() = 0;
};

/** Opens a `baander://` URL, or returns null; called on a backend thread. */
using MediaStreamOpener = std::function<std::shared_ptr<MediaByteStream>(const QString &url)>;

/**
 * The playback process behind the video engine: libmpv in production, a deterministic fake
 * in tests. Tracks are selected by their FFmpeg stream index so delivery selections map to
 * the file's streams.
 */
class MediaBackend : public QObject
{
    Q_OBJECT

public:
    explicit MediaBackend(QObject *parent = nullptr) : QObject(parent) {}
    ~MediaBackend() override = default;

    virtual bool isAvailable() const = 0;
    virtual bool initialize(const QMap<QString, QString> &options, QString *error = nullptr) = 0;
    /** `audioFilter` is mpv's `af` while this entry plays. A null string leaves the option as it is, and an empty one clears it. */
    virtual bool load(const QString &url, double startSeconds, bool paused, const QString &audioFilter = {}) = 0;
    virtual void stop() = 0;
    virtual void setPaused(bool paused) = 0;
    virtual void seek(double seconds) = 0;
    virtual bool selectTrackByStreamIndex(const QString &type, int streamIndex) = 0;
    virtual bool selectSubtitleTrack(int trackId) = 0;
    /** Adds and selects an external subtitle file (for example a fetched sidecar asset). */
    virtual bool addSubtitleFile(const QString &filePath, const QString &title = {},
                                 const QString &language = {})
    {
        Q_UNUSED(filePath);
        Q_UNUSED(title);
        Q_UNUSED(language);
        return false;
    }
    /** Removes every external subtitle track added through addSubtitleFile. */
    virtual bool removeExternalSubtitles() { return true; }
    virtual double position() const = 0;
    virtual double duration() const = 0;
    virtual bool isPaused() const = 0;
    virtual QVariantList tracks() const = 0;
    virtual QString propertyString(const QString &name) const = 0;
    virtual double propertyDouble(const QString &name, double fallback = 0.0) const = 0;

    /** Optional libmpv render-context hooks used when the video is drawn into a Qt Quick item. */
    virtual bool createRenderContext(mpv_render_param *) { return false; }
    virtual bool renderFrame(mpv_render_param *) { return false; }
    virtual void reportFlip() {}
    virtual void destroyRenderContext() {}

    /** Serves `baander://` URLs from the client. Takes effect when set before initialize(). */
    virtual void setStreamOpener(MediaStreamOpener opener) { Q_UNUSED(opener); }
    /**
     * The playlist entry the latest load() or `loadfile` command added; -1 before the first. The
     * same number comes back in fileLoaded and endFile, which can arrive after the playlist moved on.
     */
    virtual qint64 lastEntryId() const { return -1; }

    /** Optional mpv stdin-like command interface used by the music engine's playlist and filters. */
    virtual bool command(const QStringList &arguments, QString *error = nullptr)
    {
        Q_UNUSED(arguments);
        if (error != nullptr) *error = QStringLiteral("Command is not supported by this backend.");
        return false;
    }
    virtual bool setPropertyString(const QString &name, const QString &value)
    {
        Q_UNUSED(name);
        Q_UNUSED(value);
        return false;
    }
    virtual bool observeProperty(const QString &name)
    {
        Q_UNUSED(name);
        return false;
    }
    virtual QVariant property(const QString &name) const
    {
        const QString text = propertyString(name);
        return text.isEmpty() ? QVariant() : QVariant(text);
    }

signals:
    void positionChanged(double position);
    void durationChanged(double duration);
    void pauseChanged(bool paused);
    void fileLoaded(qint64 entryId = -1);
    /** The picture moves again, or stands on its new frame when paused, after a load or a seek. */
    void playbackRestarted();
    /** `reason` is `eof`, `stop`, `error`, or `no-output` when no sound output could be opened for a file of sound. */
    void endFile(const QString &reason, qint64 entryId = -1);
    /**
     * The address of the entry was that of a playlist, whose `count` entries, numbered from `firstId` on, play in
     * its place. None come when the playlist is empty. The end of the entry follows, for the reason `redirect`.
     */
    void entryReplaced(qint64 entryId, qint64 firstId, int count);
    void tracksChanged(const QVariantList &tracks);
    void propertyChanged(const QString &name, const QVariant &value);
    void clientMessage(const QString &name, const QStringList &args);
    void renderUpdate();
};

/** Maps an FFmpeg stream index to mpv's track id in a `track-list` value; -1 when absent. */
int mpvTrackIdForStreamIndex(const QVariantList &trackList, const QString &type, int streamIndex);
int mpvStreamIndexForTrackId(const QVariantList &trackList, const QString &type, int trackId);
/** Normalizes mpv's `track-list` maps into the fields a player screen shows, without the pictures attached to a file. */
QVariantList normalizeTrackList(const QVariantList &raw);

} // namespace baander::playback
