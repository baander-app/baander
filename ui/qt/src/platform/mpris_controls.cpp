#include "platform/media_controls.h"

#include "core/identity.h"
#include "platform/media_player.h"

#include <QDBusAbstractAdaptor>
#include <QDBusConnection>
#include <QDBusError>
#include <QDBusMessage>
#include <QDBusObjectPath>
#include <QMetaProperty>
#include <QStringList>
#include <QUrl>
#include <QVariantMap>

#include <cmath>

namespace baander::platform {

namespace {

constexpr auto kService = "org.mpris.MediaPlayer2.baander";
constexpr auto kPath = "/org/mpris/MediaPlayer2";
constexpr auto kPlayerInterface = "org.mpris.MediaPlayer2.Player";

qlonglong microseconds(double seconds)
{
    return std::llround(seconds * 1'000'000);
}

/** The item's ID as an object path, whose elements hold only letters, digits and underscores. */
QDBusObjectPath trackPath(const QString &id)
{
    return QDBusObjectPath(QStringLiteral("/app/baander/track/") + QString::fromLatin1(id.toUtf8().toHex()));
}

/** The application itself, which a panel can raise or quit. */
class MprisApplication : public QDBusAbstractAdaptor
{
    Q_OBJECT
    Q_CLASSINFO("D-Bus Interface", "org.mpris.MediaPlayer2")
    Q_PROPERTY(bool CanQuit READ yes CONSTANT)
    Q_PROPERTY(bool CanRaise READ yes CONSTANT)
    Q_PROPERTY(bool HasTrackList READ no CONSTANT)
    Q_PROPERTY(QString Identity READ identity CONSTANT)
    Q_PROPERTY(QString DesktopEntry READ desktopEntry CONSTANT)
    Q_PROPERTY(QStringList SupportedUriSchemes READ none CONSTANT)
    Q_PROPERTY(QStringList SupportedMimeTypes READ none CONSTANT)

public:
    explicit MprisApplication(MediaControls *controls) : QDBusAbstractAdaptor(controls), controls_(controls) {}

    bool yes() const { return true; }
    bool no() const { return false; }
    QString identity() const { return core::identity::displayName.toString(); }
    QString desktopEntry() const { return core::identity::appId.toString(); }
    QStringList none() const { return {}; }

public slots:
    void Raise() { emit controls_->showRequested(); }
    void Quit() { emit controls_->quitRequested(); }

private:
    MediaControls *controls_;
};

class MprisPlayer : public QDBusAbstractAdaptor
{
    Q_OBJECT
    Q_CLASSINFO("D-Bus Interface", "org.mpris.MediaPlayer2.Player")
    Q_PROPERTY(QString PlaybackStatus READ playbackStatus)
    Q_PROPERTY(QVariantMap Metadata READ metadata)
    Q_PROPERTY(double Volume READ volume WRITE setVolume)
    Q_PROPERTY(qlonglong Position READ position)
    Q_PROPERTY(double Rate READ rate WRITE setRate)
    Q_PROPERTY(double MinimumRate READ minimumRate)
    Q_PROPERTY(double MaximumRate READ maximumRate)
    Q_PROPERTY(bool CanGoNext READ canSkip)
    Q_PROPERTY(bool CanGoPrevious READ canSkip)
    Q_PROPERTY(bool CanPlay READ hasItem)
    Q_PROPERTY(bool CanPause READ hasItem)
    Q_PROPERTY(bool CanSeek READ canSeek)
    Q_PROPERTY(bool CanControl READ canControl CONSTANT)

public:
    MprisPlayer(MediaPlayer *player, QObject *parent) : QDBusAbstractAdaptor(parent), player_(player)
    {
        connect(player, &MediaPlayer::positionJumped, this, [this] { emit Seeked(position()); });
    }

    QString playbackStatus() const
    {
        switch (player_->state().status) {
        case MediaState::Status::Playing: return QStringLiteral("Playing");
        case MediaState::Status::Paused: return QStringLiteral("Paused");
        case MediaState::Status::Stopped: break;
        }
        return QStringLiteral("Stopped");
    }

    QVariantMap metadata() const
    {
        if (!hasItem()) return {};
        const MediaState &state = player_->state();
        QVariantMap map{
            {QStringLiteral("mpris:trackid"), QVariant::fromValue(trackPath(state.id))},
            {QStringLiteral("xesam:title"), state.title},
        };
        if (state.duration > 0) map.insert(QStringLiteral("mpris:length"), microseconds(state.duration));
        if (!state.artist.isEmpty()) map.insert(QStringLiteral("xesam:artist"), QStringList{state.artist});
        if (!state.album.isEmpty()) map.insert(QStringLiteral("xesam:album"), state.album);
        if (!state.artwork.isEmpty()) {
            map.insert(QStringLiteral("mpris:artUrl"), QUrl::fromLocalFile(state.artwork).toString(QUrl::FullyEncoded));
        }
        return map;
    }

    double volume() const { return player_->state().volume; }
    void setVolume(double volume) { player_->setVolume(volume); }
    qlonglong position() const { return microseconds(player_->position()); }
    double rate() const { return player_->state().rate; }
    /** A panel that sets 0 wants a pause, as the specification has it. */
    void setRate(double rate)
    {
        if (rate == 0) player_->pause();
        else if (rate >= minimumRate() && rate <= maximumRate()) player_->setRate(rate);
    }
    double minimumRate() const { return player_->state().slowest; }
    double maximumRate() const { return player_->state().fastest; }
    bool canSkip() const { return player_->state().canSkip; }
    bool hasItem() const { return !player_->state().id.isEmpty(); }
    bool canSeek() const { return player_->state().canSeek; }
    bool canControl() const { return true; }

public slots:
    void Play() { player_->play(); }
    void Pause() { player_->pause(); }
    void PlayPause() { player_->togglePause(); }
    /** Stopping for good would drop the place in the item, so this pauses, as the web app does. */
    void Stop() { player_->pause(); }
    void Next() { player_->next(); }
    void Previous() { player_->previous(); }
    void Seek(qlonglong offset) { player_->seekBy(offset / 1e6); }
    /** Ignores a position in an item that has gone since the client read it, and one outside this item. */
    void SetPosition(const QDBusObjectPath &track, qlonglong position)
    {
        const MediaState &state = player_->state();
        if (track == trackPath(state.id) && position >= 0 && position <= microseconds(state.duration)) {
            player_->seek(position / 1e6);
        }
    }

signals:
    void Seeked(qlonglong position);

private:
    MediaPlayer *player_;
};

/**
 * The player on the session bus as `org.mpris.MediaPlayer2.baander`, which desktop shells list in
 * their media panel and send the media keys to.
 */
class MprisControls : public MediaControls
{
    Q_OBJECT

public:
    explicit MprisControls(MediaPlayer *player)
        : mpris_(new MprisPlayer(player, this))
    {
        new MprisApplication(this);
        if (!bus_.isConnected()) return;
        announceChanges();
        connect(player, &MediaPlayer::stateChanged, this, &MprisControls::announceChanges);
        if (!bus_.registerObject(QLatin1String(kPath), this) || !bus_.registerService(QLatin1String(kService))) {
            qWarning("The media panel cannot show playback: %s", qPrintable(bus_.lastError().message()));
        }
    }

    ~MprisControls() override
    {
        bus_.unregisterService(QLatin1String(kService));
        bus_.unregisterObject(QLatin1String(kPath));
    }

private:
    void announceChanges();

    QDBusConnection bus_ = QDBusConnection::sessionBus();
    MprisPlayer *mpris_;
    /** The properties as the bus last heard them. */
    QVariantMap announced_;
};

void MprisControls::announceChanges()
{
    const QMetaObject *type = mpris_->metaObject();
    QVariantMap changed;
    for (int i = type->propertyOffset(); i < type->propertyCount(); ++i) {
        const QString name = QString::fromLatin1(type->property(i).name());
        // The specification keeps Position out of this signal; Seeked reports it.
        if (name == QStringLiteral("Position")) continue;
        const QVariant value = type->property(i).read(mpris_);
        if (announced_.value(name) != value) changed.insert(name, value);
    }
    if (changed.isEmpty()) return;
    announced_.insert(changed);
    QDBusMessage signal = QDBusMessage::createSignal(QLatin1String(kPath),
                                                     QStringLiteral("org.freedesktop.DBus.Properties"),
                                                     QStringLiteral("PropertiesChanged"));
    signal << QLatin1String(kPlayerInterface) << changed << QStringList();
    bus_.send(signal);
}

} // namespace

std::unique_ptr<MediaControls> createMediaControls(MediaPlayer *player)
{
    return std::make_unique<MprisControls>(player);
}

} // namespace baander::platform

#include "mpris_controls.moc"
