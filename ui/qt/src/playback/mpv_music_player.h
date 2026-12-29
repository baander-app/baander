#pragma once

#include "playback/audio_analysis.h"
#include "playback/encoded_track_streams.h"
#include "playback/media_backend.h"
#include "playback/sound_filter.h"

#include "baander/client/platform/player.h"

#include <QHash>
#include <QMap>
#include <QObject>
#include <QString>

#include <functional>
#include <map>
#include <memory>
#include <optional>
#include <utility>
#include <vector>

namespace baander::playback {

/**
 * Plays the client core's music on libmpv. The playlist of the main handle holds the current item and
 * those that follow it, which mpv opens ahead of time and joins without a gap. A second handle plays
 * the item beside them, and becomes the main one when the current item is closed.
 */
class MpvMusicPlayer final : public QObject, public client::Player
{
    Q_OBJECT

public:
    using BackendFactory = std::function<std::unique_ptr<MediaBackend>()>;

    explicit MpvMusicPlayer(QObject *parent = nullptr);
    ~MpvMusicPlayer() override;

    void setBackendFactory(BackendFactory factory) { factory_ = std::move(factory); }
    void setBackend(std::unique_ptr<MediaBackend> backend) { main_ = {.backend = std::move(backend)}; }
    void setSecondBackend(std::unique_ptr<MediaBackend> backend) { second_ = {.backend = std::move(backend)}; }
    /** These replace the options a handle starts with. */
    void setOptionOverrides(const QMap<QString, QString> &overrides) { optionOverrides_ = overrides; }
    /** The mpv audio driver, whose devices are the outputs to choose from. Without one mpv decides, and there is no choice. */
    void setAudioDriver(const QString &driver) { audioDriver_ = driver; }

    AudioAnalysis &analysis() { return analysis_; }

    void setHandlers(client::PlayerHandlers handlers) override { handlers_ = std::move(handlers); }
    client::PlayerAbilities abilities() const override;
    std::expected<void, std::string> open(const client::PlayerItem &item, bool paused) override;
    bool append(const client::PlayerItem &item) override;
    void dropFollowing() override;
    bool openBeside(const client::PlayerItem &item) override;
    void close(client::ItemId id) override;
    void setPaused(client::ItemId id, bool paused) override;
    void seek(client::ItemId id, double seconds) override;
    double position(client::ItemId id) const override;
    void setLevel(client::ItemId id, double level) override;
    void setSound(client::ItemId id, const std::vector<client::SoundStage> &sound) override;
    void setAudioDelay(client::ItemId id, double seconds) override;
    bool isExact(client::ItemId id) const override;
    void setVolume(double volume) override;
    void setMuted(bool muted) override;
    void setSpeed(double speed) override;
    void setExclusive(bool exclusive) override;
    void setOutput(const std::string &name) override;
    void followOutputs() override;
    std::shared_ptr<client::HttpSink> fillBuffer(client::BufferId id) override { return buffers_.fill(id); }
    void endBuffer(client::BufferId id, bool whole) override { buffers_.end(id, whole); }
    void dropBuffer(client::BufferId id) override { buffers_.drop(id); }

private:
    /** One mpv instance and what it plays. */
    struct Handle
    {
        std::unique_ptr<MediaBackend> backend;
        bool initialized = false;
        /** The items by the number mpv gave their playlist entry. An item whose address is a playlist has several. */
        QHash<qint64, client::ItemId> items;
        /** The item that was opened last or that mpv has moved on to; 0 without one. */
        client::ItemId current = 0;
        /** mpv has opened it, so that positions and pauses are its own. */
        bool opened = false;
        /** What the core wants, or was told of. */
        bool paused = false;
        bool waiting = false;
        double level = 1;
        std::shared_ptr<SoundLine> line = std::make_shared<SoundLine>();
        /** The `af` of an entry has changed while it played. */
        bool writesFilters = false;
    };

    /** The sound of an item and the `af` of its playlist entry. */
    struct Filter
    {
        EntrySound sound;
        QString added;
        /** Nothing when it is not certain. */
        std::optional<QString> running;
    };

    std::expected<void, std::string> initialize(Handle &handle);
    QMap<QString, QString> options(const Handle &handle) const;
    void listen(MediaBackend *backend);
    /** The URL mpv opens for the item. */
    QString urlOf(const client::PlayerItem &item);
    void take(Handle &handle, client::ItemId id);
    void release(Handle &handle);
    const Handle *find(client::ItemId id) const;
    Handle *find(client::ItemId id) { return const_cast<Handle *>(std::as_const(*this).find(id)); }

    /** Sends an event on, unless a command of the core made it. */
    template<class... Arguments, class... Values>
    void tell(const std::function<void(Arguments...)> &handler, Values &&...values);
    /** The handle of an event, by its backend, which moves between the two. */
    Handle &handleOf(const MediaBackend *backend) { return backend == main_.backend.get() ? main_ : second_; }
    void fileLoaded(Handle &handle, qint64 entry);
    void fileEnded(Handle &handle, const QString &reason, qint64 entry);
    void entryReplaced(Handle &handle, qint64 entry, qint64 first, int count);
    void pauseChanged(Handle &handle);
    void propertyChanged(Handle &handle, const QString &name, const QVariant &value);
    /** `devices` is mpv's `audio-device-list`. */
    void reportOutputs(const QVariant &devices);

    void setEach(const QString &property, const QString &value);
    void writeVolume(Handle &handle);
    /** The analysis is that of the main handle. */
    void analyseMain();
    /** The `af` for an entry that is about to be added. */
    QString addFilter(const Handle &handle, const client::PlayerItem &item);
    QString wantedFilter(const Filter &filter) const;
    /** Brings the `af` of the entry that plays to the present mode. */
    void writeFilter(Handle &handle);

    client::PlayerHandlers handlers_;
    // The handles read from it on threads of their own, so it outlives them.
    EncodedTrackStreams buffers_;
    AudioAnalysis analysis_;
    BackendFactory factory_;
    QMap<QString, QString> optionOverrides_;
    QString audioDriver_;
    Handle main_;
    Handle second_;
    /** Of the items that play or may play. */
    std::map<client::ItemId, Filter> filters_;
    /** The core is inside a command. */
    bool commanded_ = false;

    double volume_ = 1;
    bool muted_ = false;
    double speed_ = 1;
    bool exclusive_ = false;
    QString output_;
    bool followingOutputs_ = false;
};

} // namespace baander::playback
