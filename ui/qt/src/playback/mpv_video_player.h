#pragma once

#include "playback/media_backend.h"
#include "playback/sound_output_watch.h"

#include "baander/client/platform/player.h"

#include <QMap>
#include <QObject>
#include <QQueue>
#include <QString>
#include <QVariantList>

#include <functional>
#include <memory>
#include <optional>

class QTemporaryDir;

namespace baander::playback {

/**
 * Plays the client core's video on libmpv, one item at a time. mpv draws into a window of its own or
 * into the render context of its owner, who also chooses mpv's options and the display mode.
 */
class MpvVideoPlayer final : public QObject, public client::Player
{
    Q_OBJECT

public:
    using BackendFactory = std::function<std::unique_ptr<MediaBackend>()>;
    using Options = std::function<QMap<QString, QString>()>;

    /** The options are asked for before each video and by changeOutput(). */
    explicit MpvVideoPlayer(Options options, QObject *parent = nullptr);
    ~MpvVideoPlayer() override;

    void setBackendFactory(BackendFactory factory) { factory_ = std::move(factory); }
    void setBackend(std::unique_ptr<MediaBackend> backend);
    /** Null before the first video. */
    MediaBackend *backend() const { return backend_.get(); }

    /** mpv has a handle, for which a render context can be made. */
    bool isPrepared() const { return prepared_; }
    /**
     * Asks for the options again and takes those that say where the picture goes. An open video goes on
     * with its tracks, delays, speed and pause at the position it had.
     */
    void changeOutput();
    /** The display whose name this is, for a window of mpv's own. */
    void setScreen(const QString &name) { write(QStringLiteral("fs-screen-name"), name); }
    /** Styles text subtitles: `size` is small, normal or large, `background` a black box behind them. */
    void setSubtitleAppearance(const QString &size, bool background);
    /** Gives subtitles back the look they had before setSubtitleAppearance(). */
    void resetSubtitleAppearance();
    /**
     * Lifts subtitles by a share of the picture's height, above what covers its lower edge. Signs that a script puts in a
     * place of their own stay there, and so do pictures in the upper half.
     */
    void raiseSubtitles(double share);

    /** The tracks as normalizeTrackList() describes them. */
    QVariantList tracks() const { return tracks_; }
    /** mpv's `chapter-list`: maps of `time` and `title`. */
    QVariantList chapters() const;
    QString decoder() const { return decoder_; }
    int droppedFrames() const { return droppedFrames_; }

    void setHandlers(client::PlayerHandlers handlers) override { handlers_ = std::move(handlers); }
    client::PlayerAbilities abilities() const override;
    std::expected<void, std::string> prepare() override;
    std::expected<void, std::string> open(const client::PlayerItem &item, bool paused) override;
    void close(client::ItemId id) override;
    void setPaused(client::ItemId id, bool paused) override;
    void seek(client::ItemId id, double seconds) override;
    double position(client::ItemId id) const override;
    /** A video has the player's volume. */
    void setLevel(client::ItemId, double) override {}
    void setAudioDelay(client::ItemId id, double seconds) override;
    bool selectTrack(client::ItemId id, const client::TrackChoice &choice) override;
    bool showSubtitleFile(client::ItemId id, const client::SubtitleFile &file) override;
    void hideSubtitleFile(client::ItemId id) override;
    void setSubtitleDelay(client::ItemId id, double seconds) override;
    void setVolume(double volume) override;
    void setMuted(bool muted) override;
    void setSpeed(double speed) override;
    /** Every video has an address, so there are no buffers. */
    std::shared_ptr<client::HttpSink> fillBuffer(client::BufferId) override { return nullptr; }
    void endBuffer(client::BufferId, bool) override {}
    void dropBuffer(client::BufferId) override {}

signals:
    /** There is a handle, for the first time or after setBackend(). */
    void prepared();
    /** An item is about to be opened. The frame rate is 0 when it is unknown. */
    void opening(double frameRate);
    /** The frame rate of an item that was opened without one, once. */
    void frameRateFound(double frameRate);
    void closed();
    void tracksChanged();
    /** The decoder or the number of dropped frames. */
    void statisticsChanged();
    void clientMessage(const QString &name, const QStringList &args);
    void renderUpdateRequested();

private:
    void listen();
    /** Writes the property now and to each handle that is still to come. */
    void write(const QString &property, const QString &value);
    void writeOutput(const QMap<QString, QString> &options);
    void applySubtitleAppearance();
    /** Sends an event of the current item on. One that a command causes waits for the next turn of the event loop. */
    template<class... Arguments, class... Values>
    void tell(std::function<void(client::ItemId, Arguments...)> client::PlayerHandlers::*handler, Values... values);
    /** Hands on what mpv reported since the last event. */
    void deliver();
    void fileLoaded(qint64 entry);
    void fileEnded(const QString &reason, qint64 entry);
    void propertyChanged(const QString &name, const QVariant &value);
    void reportContents();
    void refreshStatistics();
    bool isCurrent(client::ItemId id) const { return id != 0 && id == item_; }

    Options options_;
    BackendFactory factory_;
    std::unique_ptr<MediaBackend> backend_;
    bool prepared_ = false;
    /** The value of mpv's `vo`. */
    QString output_;
    client::PlayerHandlers handlers_;
    QMap<QString, QString> properties_;
    // The mpv properties of the chosen look, and the values they replaced.
    QMap<QString, QString> subtitleStyle_;
    QMap<QString, QString> ownSubtitleStyle_;

    client::ItemId item_ = 0;
    /** The number mpv gave the item's playlist entry. */
    qint64 entry_ = -1;
    /** mpv has opened the item, so that positions and pauses are its own. */
    bool opened_ = false;
    /** Where a load or a seek under way will arrive. */
    std::optional<double> target_;
    bool loops_ = false;
    /** The item came with a frame rate, and mpv has found one in its file. */
    bool frameRateGiven_ = false;
    bool frameRateSeen_ = false;
    /** The video is in HDR, and so is what the output sends to the screen. */
    bool sourceHdr_ = false;
    bool targetHdr_ = false;
    /** What the core wants, or was told of. */
    bool paused_ = false;
    std::unique_ptr<QTemporaryDir> subtitle_;
    SoundOutputWatch sound_;

    QVariantList tracks_;
    QString decoder_;
    int droppedFrames_ = 0;

    /** The core is inside a command. */
    bool commanded_ = false;
    QQueue<std::function<void()>> events_;
};

} // namespace baander::playback
