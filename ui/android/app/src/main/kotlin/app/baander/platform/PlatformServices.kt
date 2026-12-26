package app.baander.platform

import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.provider.Settings
import android.util.Log
import app.baander.client.ClientServices
import app.baander.client.DeviceDescription
import java.io.File
import okhttp3.OkHttpClient

/** What Android offers to the client core. The entries of each client are in a [folder] of its own. */
class PlatformServices(context: Context, http: OkHttpClient, folder: String = "client") : ClientServices {
    override val networking = OkHttpNetworking(http, LocalNetwork(context))

    /** Neither a backup nor the transfer to a new device takes files from this place. */
    override val storage = FileStorage(File(context.noBackupFilesDir, folder))
    override val keyStores = listOf(AndroidKeys())
    override val device = describe(context)

    override fun log(line: String) {
        Log.w("Baander", line)
    }
}

private fun describe(context: Context) = DeviceDescription(
    name = Settings.Global.getString(context.contentResolver, Settings.Global.DEVICE_NAME).orEmpty().ifBlank { Build.MODEL },
    kind = if (context.packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK)) DeviceDescription.Kind.TELEVISION else DeviceDescription.Kind.MOBILE,
)
