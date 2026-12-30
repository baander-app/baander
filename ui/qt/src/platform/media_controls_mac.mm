#include "platform/media_controls.h"

#include "platform/media_player.h"

#import <AppKit/NSImage.h>
#import <MediaPlayer/MediaPlayer.h>

#include <QList>

#include <functional>
#include <utility>

namespace baander::platform {

namespace {

/** The player in the Now Playing panel of macOS, which also hands on the media keys. */
class NowPlayingCenter : public MediaControls
{
public:
    explicit NowPlayingCenter(MediaPlayer *player)
        : player_(player)
    {
        MPRemoteCommandCenter *center = MPRemoteCommandCenter.sharedCommandCenter;
        handle(center.playCommand, [player](MPRemoteCommandEvent *) { player->play(); });
        handle(center.pauseCommand, [player](MPRemoteCommandEvent *) { player->pause(); });
        handle(center.togglePlayPauseCommand, [player](MPRemoteCommandEvent *) { player->togglePause(); });
        // Stopping for good would drop the place in the item, so this pauses, as the web app does.
        handle(center.stopCommand, [player](MPRemoteCommandEvent *) { player->pause(); });
        handle(center.nextTrackCommand, [player](MPRemoteCommandEvent *) { player->next(); });
        handle(center.previousTrackCommand, [player](MPRemoteCommandEvent *) { player->previous(); });
        handle(center.skipForwardCommand, [player](MPRemoteCommandEvent *) { player->seekBy(player->state().skipForward); });
        handle(center.skipBackwardCommand, [player](MPRemoteCommandEvent *) { player->seekBy(-player->state().skipBack); });
        handle(center.changePlaybackPositionCommand, [player](MPRemoteCommandEvent *event) {
            player->seek(static_cast<MPChangePlaybackPositionCommandEvent *>(event).positionTime);
        });
        connect(player, &MediaPlayer::stateChanged, this, &NowPlayingCenter::show);
        connect(player, &MediaPlayer::positionJumped, this, &NowPlayingCenter::show);
        show();
    }

    ~NowPlayingCenter() override
    {
        for (const auto &[command, target] : std::as_const(targets_)) [command removeTarget:target];
        MPNowPlayingInfoCenter *center = MPNowPlayingInfoCenter.defaultCenter;
        center.nowPlayingInfo = nil;
        center.playbackState = MPNowPlayingPlaybackStateStopped;
    }

private:
    void handle(MPRemoteCommand *command, std::function<void(MPRemoteCommandEvent *)> action)
    {
        const id target = [command addTargetWithHandler:^MPRemoteCommandHandlerStatus(MPRemoteCommandEvent *event) {
            // The system does not say which thread it calls on.
            QMetaObject::invokeMethod(this, [action, event] { action(event); }, Qt::QueuedConnection);
            return MPRemoteCommandHandlerStatusSuccess;
        }];
        targets_.append({command, target});
    }

    /** The panel moves the position on by itself, from the last one it was given. */
    void show()
    {
        const MediaState &state = player_->state();
        const bool playing = state.status == MediaState::Status::Playing;
        const bool hasItem = !state.id.isEmpty();
        MPRemoteCommandCenter *commands = MPRemoteCommandCenter.sharedCommandCenter;
        commands.playCommand.enabled = hasItem;
        commands.pauseCommand.enabled = hasItem;
        commands.togglePlayPauseCommand.enabled = hasItem;
        commands.stopCommand.enabled = hasItem;
        commands.nextTrackCommand.enabled = state.canSkip;
        commands.previousTrackCommand.enabled = state.canSkip;
        // The panel has room for one pair of buttons, and a queue needs Next and Previous.
        commands.skipForwardCommand.enabled = state.canSeek && !state.canSkip;
        commands.skipBackwardCommand.enabled = state.canSeek && !state.canSkip;
        commands.skipForwardCommand.preferredIntervals = @[ @(state.skipForward) ];
        commands.skipBackwardCommand.preferredIntervals = @[ @(state.skipBack) ];
        commands.changePlaybackPositionCommand.enabled = state.canSeek;

        MPNowPlayingInfoCenter *center = MPNowPlayingInfoCenter.defaultCenter;
        if (!hasItem) {
            center.nowPlayingInfo = nil;
            center.playbackState = MPNowPlayingPlaybackStateStopped;
            return;
        }
        NSMutableDictionary<NSString *, id> *info = [NSMutableDictionary dictionary];
        info[MPMediaItemPropertyTitle] = state.title.toNSString();
        info[MPMediaItemPropertyArtist] = state.artist.toNSString();
        info[MPMediaItemPropertyAlbumTitle] = state.album.toNSString();
        info[MPMediaItemPropertyPlaybackDuration] = @(state.duration);
        info[MPNowPlayingInfoPropertyIsLiveStream] = @(state.duration <= 0);
        info[MPNowPlayingInfoPropertyElapsedPlaybackTime] = @(player_->position());
        info[MPNowPlayingInfoPropertyPlaybackRate] = @(playing ? state.rate : 0.0);
        info[MPNowPlayingInfoPropertyDefaultPlaybackRate] = @(state.rate);
        NSImage *image = state.artwork.isEmpty()
            ? nil : [[NSImage alloc] initWithContentsOfFile:state.artwork.toNSString()];
        if (image != nil) {
            info[MPMediaItemPropertyArtwork] = [[MPMediaItemArtwork alloc] initWithBoundsSize:image.size
                requestHandler:^NSImage *(CGSize) { return image; }];
        }
        center.nowPlayingInfo = info;
        center.playbackState = playing ? MPNowPlayingPlaybackStatePlaying : MPNowPlayingPlaybackStatePaused;
    }

    MediaPlayer *player_;
    QList<std::pair<MPRemoteCommand *, id>> targets_;
};

} // namespace

std::unique_ptr<MediaControls> createMediaControls(MediaPlayer *player)
{
    return std::make_unique<NowPlayingCenter>(player);
}

} // namespace baander::platform
