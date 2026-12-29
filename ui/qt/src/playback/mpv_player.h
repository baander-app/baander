#pragma once

#include "playback/media_backend.h"

#include <QMap>
#include <QString>
#include <QStringList>
#include <QVariant>
#include <QVariantList>

#include <memory>

namespace baander::playback {

/**
 * One in-process libmpv handle. In native-window mode mpv owns its own fullscreen video
 * output window (Wayland app id and title carry Bånder's identity) with the QML interface
 * above it; in render-context mode MpvVideoSurface draws libmpv frames into Qt Quick.
 * Built without the pinned libmpv the handle is unavailable and every call fails cleanly,
 * so the client still builds and its non-mpv tests run.
 */
class MpvPlayer : public MediaBackend
{
    Q_OBJECT

public:
    explicit MpvPlayer(QObject *parent = nullptr);
    ~MpvPlayer() override;

    static bool available();
    static QString libraryVersion();

    bool isAvailable() const override { return available(); }
    bool initialize(const QMap<QString, QString> &options, QString *error = nullptr) override;
    bool load(const QString &url, double startSeconds, bool paused, const QString &audioFilter = {}) override;
    void stop() override;
    void setPaused(bool paused) override;
    void seek(double seconds) override;
    bool selectTrackByStreamIndex(const QString &type, int streamIndex) override;
    bool selectSubtitleTrack(int trackId) override;
    bool addSubtitleFile(const QString &filePath, const QString &title = {},
                         const QString &language = {}) override;
    bool removeExternalSubtitles() override;
    double position() const override;
    double duration() const override;
    bool isPaused() const override;
    QVariantList tracks() const override;
    QString propertyString(const QString &name) const override;
    double propertyDouble(const QString &name, double fallback = 0.0) const override;
    bool command(const QStringList &arguments, QString *error = nullptr) override;
    bool setPropertyString(const QString &name, const QString &value) override;
    bool observeProperty(const QString &name) override;
    QVariant property(const QString &name) const override;
    qint64 propertyInt64(const QString &name, qint64 fallback = 0) const;
    bool createRenderContext(mpv_render_param *params) override;
    bool renderFrame(mpv_render_param *params) override;
    void reportFlip() override;
    void destroyRenderContext() override;
    void setStreamOpener(MediaStreamOpener opener) override;
    qint64 lastEntryId() const override;
    void processRenderUpdate();

    void togglePaused();
    void seekRelative(double seconds);
    QString lastError() const;

    /** mpv's loadfile option string, including `start=` for a resume position. */
    static QString loadOptions(double startSeconds, const QString &audioFilter = {});

public slots:
    void processEvents();

private:
    void publishPosition(double position);
    void flushPendingPosition();

    struct Impl;
    std::unique_ptr<Impl> impl_;
};

} // namespace baander::playback
