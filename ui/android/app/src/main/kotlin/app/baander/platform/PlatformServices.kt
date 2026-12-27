package app.baander.platform

import android.content.Context
import android.content.pm.PackageManager
import android.net.ConnectivityManager
import android.os.Build
import android.provider.Settings
import android.util.Log
import app.baander.client.ClientServices
import app.baander.client.DeviceDescription
import app.baander.client.LoudnessMeasuring
import app.baander.client.MediaPlaying
import app.baander.playback.playableMusic
import app.baander.playback.sound.LoudnessService
import app.baander.playback.sound.SoundProcessor
import app.baander.playback.video.playableVideo
import java.io.File
import okhttp3.OkHttpClient

/**
 * What Android offers to the client core. The entries of each client are in a [folder] of its own. A client that plays
 * has a [player] and the [sound] that this one processes.
 */
class PlatformServices(
    context: Context, http: OkHttpClient, folder: String = "client", override val player: MediaPlaying? = null, sound: SoundProcessor? = null,
) : ClientServices {
    override val networking = OkHttpNetworking(http, LocalNetwork(context))

    /** Neither a backup nor the transfer to a new device takes files from this place. */
    override val storage = FileStorage(File(context.noBackupFilesDir, folder))
    override val keyStores = listOf(AndroidKeys())
    override val loudnessMeter: LoudnessMeasuring? = sound?.let {
        val connectivity = context.getSystemService(ConnectivityManager::class.java)
        LoudnessService(http, connectivity::isActiveNetworkMetered, it::isNormalizing)
    }

    /** Android takes a while to list its decoders, and only the client asks for them. */
    override val device by lazy { describe(context, plays = player != null) }

    override fun log(line: String) {
        Log.w("Baander", line)
    }
}

private fun describe(context: Context, plays: Boolean) = DeviceDescription(
    name = Settings.Global.getString(context.contentResolver, Settings.Global.DEVICE_NAME).orEmpty().ifBlank { Build.MODEL },
    kind = if (context.packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK)) DeviceDescription.Kind.TELEVISION else DeviceDescription.Kind.MOBILE,
    music = if (plays) playableMusic() else null,
    video = if (plays) playableVideo(context) else null,
)
