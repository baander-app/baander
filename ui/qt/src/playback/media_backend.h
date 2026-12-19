#pragma once

#include <QMap>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QVariant>
#include <QVariantList>

struct mpv_render_param;

namespace baander::playback {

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
    virtual bool load(const QString &url, double startSeconds, bool paused) = 0;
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
    void fileLoaded();
    void endFile(const QString &reason);
    void tracksChanged(const QVariantList &tracks);
    void propertyChanged(const QString &name, const QVariant &value);
    void clientMessage(const QString &name, const QStringList &args);
    void renderUpdate();
};

/** Maps an FFmpeg stream index to mpv's track id in a `track-list` value; -1 when absent. */
int mpvTrackIdForStreamIndex(const QVariantList &trackList, const QString &type, int streamIndex);
int mpvStreamIndexForTrackId(const QVariantList &trackList, const QString &type, int trackId);
/** Normalizes mpv's `track-list` maps into the fields a player screen shows. */
QVariantList normalizeTrackList(const QVariantList &raw);

} // namespace baander::playback
