package app.baander

import android.app.Application
import android.content.pm.PackageManager
import app.baander.client.Argon2
import app.baander.client.Household
import app.baander.core.ClientCore
import app.baander.core.RunningCore
import app.baander.platform.PlatformServices
import app.baander.platform.RunningClient
import app.baander.platform.clientThread
import app.baander.platform.httpClient
import app.baander.playback.Media3Player
import app.baander.playback.service.ClientPlaybackCore
import app.baander.playback.service.PlaybackHost
import app.baander.playback.service.PlaybackKeeper
import app.baander.playback.sound.SoundProcessor

class BaanderApplication : Application(), PlaybackHost {
    val http by lazy(::httpClient)
    private val thread by lazy(::clientThread)
    val services by lazy {
        val sound = SoundProcessor()
        PlatformServices(this, http, player = Media3Player(this, thread.looper, http, sound), sound = sound)
    }

    /** A TV belongs to a household, and any other device to one person. */
    val isTv by lazy { packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK) }

    /** It lives as long as the app, whatever becomes of its pages and its service. */
    private val client by lazy { RunningClient(this, services, if (isTv) Household(pins = Argon2) else null, thread).client }
    val core: ClientCore by lazy { RunningCore(client) }

    /** Whoever opens a page or the service first asks for it, on the main thread, so that it sees that page appear. */
    override val playback by lazy { PlaybackKeeper(this, ClientPlaybackCore(client)) }
}
