package app.baander.playback.service

import android.app.ForegroundServiceStartNotAllowedException
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Process
import androidx.annotation.RequiresApi
import androidx.annotation.StringRes
import androidx.media3.common.C
import androidx.media3.common.Player
import androidx.media3.session.CommandButton
import androidx.media3.session.DefaultMediaNotificationProvider
import androidx.media3.session.MediaLibraryService
import androidx.media3.session.MediaSession
import androidx.media3.session.MediaSession.ConnectionResult
import androidx.media3.session.MediaSession.ControllerInfo
import androidx.media3.session.MediaSession.MediaItemsWithStartPosition
import app.baander.playback.R
import com.google.common.util.concurrent.ListenableFuture
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.dropWhile
import kotlinx.coroutines.flow.filter
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch

/**
 * Keeps the app alive while music plays, with its notification and the controls of the lock screen, of a headset and of
 * a watch. What it shows and what it lets go of is the [PlaybackKeeper]'s decision, which the application has.
 */
class PlaybackService : MediaLibraryService() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private val keeper get() = (application as PlaybackHost).playback
    private lateinit var player: PresentedPlayer
    private lateinit var session: MediaLibrarySession

    override fun onCreate() {
        super.onCreate()
        player = PresentedPlayer(this, keeper, scope)
        session = MediaLibrarySession.Builder(this, player, Callback())
            .setBitmapLoader(Covers(this, scope, keeper::picture))
            .apply { pagesOfTheApp()?.let(::setSessionActivity) }
            .build()
        setMediaNotificationProvider(
            DefaultMediaNotificationProvider.Builder(this).setChannelName(R.string.playback_channel).build()
                .apply { setSmallIcon(R.drawable.playback_notification) },
        )
        setListener(object : Listener {
            @RequiresApi(31)
            override fun onForegroundServiceStartNotAllowedException() = keeper.staysInBackground()
        })
        // Without it Media3 would show nothing before another app or the system connects.
        addSession(session)
        scope.launch {
            keeper.shown.map { buttonsOf(it.music) }.distinctUntilChanged().collect { session.setMediaButtonPreferences(it) }
        }
        scope.launch {
            // A button can have started it, whose press has not come this far yet.
            keeper.shown.dropWhile { it.isNothing }.filter { it.isNothing }.collect { stopSelf() }
        }
    }

    private fun pagesOfTheApp(): PendingIntent? {
        val start = if (isTelevision) packageManager.getLeanbackLaunchIntentForPackage(packageName) else packageManager.getLaunchIntentForPackage(packageName)
        return start?.let { PendingIntent.getActivity(this, 0, it, PendingIntent.FLAG_IMMUTABLE) }
    }

    override fun onGetSession(controllerInfo: ControllerInfo): MediaLibrarySession = session

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        super.onStartCommand(intent, flags, startId)
        // Media3 sends such an intent when it brings the service to the foreground. That of a button has an action.
        if (intent != null && intent.action == null) keeper.cameToForeground()
        // Music that Android cut off waits for a person, so the service does not have to come back by itself.
        return START_NOT_STICKY
    }

    /** Media3 would ask the player here, and it knows neither a call nor an outage. */
    override fun onTaskRemoved(rootIntent: Intent?) {
        if (!keeper.shown.value.wants) keeper.putAway()
    }

    override fun onDestroy() {
        session.release()
        player.release()
        scope.cancel()
        super.onDestroy()
    }

    private inner class Callback : MediaLibrarySession.Callback {
        override fun onConnect(session: MediaSession, controller: ControllerInfo): ConnectionResult =
            if (mayControl(controller)) super.onConnect(session, controller) else ConnectionResult.reject()

        /** For the card that Android shows after a restart. Its play button comes to the player like any other. */
        override fun onPlaybackResumption(
            mediaSession: MediaSession, controller: ControllerInfo, isForPlayback: Boolean,
        ): ListenableFuture<MediaItemsWithStartPosition> = scope.future {
            MediaItemsWithStartPosition(listOfNotNull(keeper.lastMusic()?.let(player::itemFor)), 0, C.TIME_UNSET)
        }
    }
}

/**
 * Android trusts its own controls and those of a headset, a car or a watch that a person has allowed. Another app would
 * read here what the person listens to, and Media3 would let it.
 */
internal fun mayControl(controller: ControllerInfo): Boolean = controller.isTrusted || controller.uid == Process.myUid()

/**
 * The buttons of a book or an episode. The skips stand beside play, as in the app. The chapters stand at the ends where a
 * control has such places, and Android's own puts them behind the others. For music Android chooses the buttons itself, and
 * an episode whose file is on its way has play and pause alone.
 */
internal fun Context.buttonsOf(music: Playback?): List<CommandButton> {
    fun button(icon: Int, command: Int, @StringRes name: Int, slot: Int): CommandButton =
        CommandButton.Builder(icon).setPlayerCommand(command).setDisplayName(getString(name)).setSlots(slot, CommandButton.SLOT_OVERFLOW).build()

    if (music?.isSpoken != true || !music.canSeek) return emptyList()
    val skips = listOf(
        button(CommandButton.ICON_SKIP_BACK_15, Player.COMMAND_SEEK_BACK, R.string.playback_skip_back, CommandButton.SLOT_BACK),
        button(CommandButton.ICON_SKIP_FORWARD_30, Player.COMMAND_SEEK_FORWARD, R.string.playback_skip_forward, CommandButton.SLOT_FORWARD),
    )
    if (!music.canSkip) return skips
    return skips + listOf(
        button(CommandButton.ICON_PREVIOUS, Player.COMMAND_SEEK_TO_PREVIOUS, R.string.playback_previous_chapter, CommandButton.SLOT_BACK_SECONDARY),
        button(CommandButton.ICON_NEXT, Player.COMMAND_SEEK_TO_NEXT, R.string.playback_next_chapter, CommandButton.SLOT_FORWARD_SECONDARY),
    )
}
