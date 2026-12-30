#include "platform/media_controls.h"

#include "platform/media_player.h"

#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#include <unknwn.h>

#include <systemmediatransportcontrolsinterop.h>
#include <winrt/Windows.Foundation.h>
#include <winrt/Windows.Media.h>
#include <winrt/Windows.Storage.h>
#include <winrt/Windows.Storage.Streams.h>

#include <QDir>
#include <QPointer>
#include <QTimer>
#include <QWindow>

#include <chrono>

namespace baander::platform {

namespace {

namespace foundation = winrt::Windows::Foundation;
namespace media = winrt::Windows::Media;
namespace storage = winrt::Windows::Storage;

using Controls = media::SystemMediaTransportControls;
using Seconds = std::chrono::duration<double>;

foundation::TimeSpan timeSpan(double seconds)
{
    return std::chrono::duration_cast<foundation::TimeSpan>(Seconds(seconds));
}

winrt::hstring text(const QString &value)
{
    return winrt::hstring(value.toStdWString());
}

Controls controlsFor(HWND window)
{
    const auto interop = winrt::get_activation_factory<Controls, ISystemMediaTransportControlsInterop>();
    Controls controls{nullptr};
    winrt::check_hresult(interop->GetForWindow(window, winrt::guid_of<Controls>(), winrt::put_abi(controls)));
    return controls;
}

/** The player in the media flyout of Windows, which also hands on the media keys. */
class TransportControls : public MediaControls
{
public:
    explicit TransportControls(MediaPlayer *player)
        : player_(player)
        , controls_(controlsFor(reinterpret_cast<HWND>(window_.winId())))
    {
        // Windows raises both events on threads of its own.
        buttonPressed_ = controls_.ButtonPressed(
            winrt::auto_revoke, [this](const Controls &, const media::SystemMediaTransportControlsButtonPressedEventArgs &event) {
                QMetaObject::invokeMethod(this, [this, button = event.Button()] { press(button); }, Qt::QueuedConnection);
            });
        positionRequested_ = controls_.PlaybackPositionChangeRequested(
            winrt::auto_revoke, [this](const Controls &, const media::PlaybackPositionChangeRequestedEventArgs &event) {
                const double seconds = Seconds(event.RequestedPlaybackPosition()).count();
                QMetaObject::invokeMethod(player_, [player = player_, seconds] { player->seek(seconds); }, Qt::QueuedConnection);
            });
        // The flyout does not move the position on by itself.
        positionTimer_.setInterval(std::chrono::seconds(5));
        connect(&positionTimer_, &QTimer::timeout, this, &TransportControls::showPosition);
        connect(player, &MediaPlayer::positionJumped, this, &TransportControls::showPosition);
        connect(player, &MediaPlayer::stateChanged, this, &TransportControls::show);
        show();
    }

private:
    void press(media::SystemMediaTransportControlsButton button)
    {
        switch (button) {
        case media::SystemMediaTransportControlsButton::Play: return player_->play();
        case media::SystemMediaTransportControlsButton::Pause:
        // Stopping for good would drop the place in the item, so this pauses, as the web app does.
        case media::SystemMediaTransportControlsButton::Stop: return player_->pause();
        case media::SystemMediaTransportControlsButton::Next: return player_->next();
        case media::SystemMediaTransportControlsButton::Previous: return player_->previous();
        default: return;
        }
    }

    void show()
    {
        const MediaState &state = player_->state();
        const bool playing = state.status == MediaState::Status::Playing;
        const bool hasItem = !state.id.isEmpty();
        controls_.IsEnabled(hasItem);
        controls_.IsPlayEnabled(hasItem);
        controls_.IsPauseEnabled(hasItem);
        controls_.IsStopEnabled(hasItem);
        controls_.IsNextEnabled(state.canSkip);
        controls_.IsPreviousEnabled(state.canSkip);
        controls_.PlaybackStatus(!hasItem ? media::MediaPlaybackStatus::Stopped
                                 : playing ? media::MediaPlaybackStatus::Playing : media::MediaPlaybackStatus::Paused);
        controls_.PlaybackRate(state.rate);

        const auto updater = controls_.DisplayUpdater();
        updater.ClearAll();
        if (hasItem) {
            updater.Type(media::MediaPlaybackType::Music);
            const auto properties = updater.MusicProperties();
            properties.Title(text(state.title));
            properties.Artist(text(state.artist));
            properties.AlbumTitle(text(state.album));
            if (!state.artwork.isEmpty()) showArtwork(this, state.artwork);
        }
        updater.Update();

        showPosition();
        if (playing) positionTimer_.start();
        else positionTimer_.stop();
    }

    void showPosition()
    {
        const MediaState &state = player_->state();
        media::SystemMediaTransportControlsTimelineProperties timeline;
        timeline.StartTime(timeSpan(0));
        timeline.EndTime(timeSpan(state.duration));
        timeline.MinSeekTime(timeSpan(0));
        timeline.MaxSeekTime(timeSpan(state.canSeek ? state.duration : 0));
        timeline.Position(timeSpan(player_->position()));
        controls_.UpdateTimelineProperties(timeline);
    }

    static winrt::fire_and_forget showArtwork(QPointer<TransportControls> self, QString path)
    {
        try {
            const auto file = co_await storage::StorageFile::GetFileFromPathAsync(text(QDir::toNativeSeparators(path)));
            if (!self || self->player_->state().artwork != path) co_return;
            const auto updater = self->controls_.DisplayUpdater();
            updater.Thumbnail(storage::Streams::RandomAccessStreamReference::CreateFromFile(file));
            updater.Update();
        } catch (const winrt::hresult_error &error) {
            qWarning("The media flyout cannot show the artwork: %s", winrt::to_string(error.message()).c_str());
        }
    }

    MediaPlayer *player_;
    /** The controls belong to a window, which may stay hidden. */
    QWindow window_;
    Controls controls_;
    Controls::ButtonPressed_revoker buttonPressed_;
    Controls::PlaybackPositionChangeRequested_revoker positionRequested_;
    QTimer positionTimer_;
};

} // namespace

std::unique_ptr<MediaControls> createMediaControls(MediaPlayer *player)
{
    try {
        return std::make_unique<TransportControls>(player);
    } catch (const winrt::hresult_error &error) {
        // Editions of Windows without the media features lack the class.
        qWarning("The media flyout cannot show playback: %s", winrt::to_string(error.message()).c_str());
        return nullptr;
    }
}

} // namespace baander::platform
