package app.baander.playback.service

import android.annotation.SuppressLint
import android.app.Activity
import android.app.Application
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.net.ConnectivityManager
import android.net.ConnectivityManager.NetworkCallback
import android.net.Network
import android.net.NetworkCapabilities
import android.net.NetworkCapabilities.NET_CAPABILITY_NOT_METERED
import android.net.NetworkCapabilities.NET_CAPABILITY_TEMPORARILY_NOT_METERED
import android.net.wifi.WifiManager
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.PowerManager

/** A TV has no pocket: it is seen or switched off. */
internal val Context.isTelevision get() = packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK)

/** Tells on the main thread when the screen goes on or off. The one of a TV goes off with the device, and stays on for a screen saver. */
internal class Screen(private val context: Context, private val changed: (isOn: Boolean) -> Unit) {
    private val receiver = object : BroadcastReceiver() {
        override fun onReceive(context: Context, intent: Intent) = changed(intent.action == Intent.ACTION_SCREEN_ON)
    }

    init {
        context.registerReceiver(receiver, IntentFilter(Intent.ACTION_SCREEN_OFF).apply { addAction(Intent.ACTION_SCREEN_ON) })
    }

    fun close() = context.unregisterReceiver(receiver)
}

/** Keeps the processor and the Wi-Fi of a device awake whose screen is off. */
internal class Wakefulness(context: Context) {
    private val processor = context.getSystemService(PowerManager::class.java).newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "baander:playback")

    // Its successor works only while the screen is on. Since Android 14 it is the same one. A TV can be without Wi-Fi.
    @Suppress("DEPRECATION")
    private val wifi: WifiManager.WifiLock? = context.applicationContext.getSystemService(WifiManager::class.java)
        ?.createWifiLock(WifiManager.WIFI_MODE_FULL_HIGH_PERF, "baander:playback")

    var isHeld = false
        // Nobody knows how long a person will listen.
        @SuppressLint("WakelockTimeout")
        set(held) {
            if (field == held) return
            field = held
            if (held) {
                processor.acquire()
                wifi?.acquire()
            } else {
                processor.release()
                wifi?.release()
            }
        }
}

/** Tells on the main thread whether the device has a connection that costs something, first the present one and then each change. */
internal class NetworkWatch(context: Context, private val changed: (isMetered: Boolean) -> Unit) {
    private val connectivity = context.getSystemService(ConnectivityManager::class.java)

    /** One of them is enough. */
    private val unmetered = listOfNotNull(
        NET_CAPABILITY_NOT_METERED, if (Build.VERSION.SDK_INT >= 30) NET_CAPABILITY_TEMPORARILY_NOT_METERED else null,
    )

    /** The connection as it was told last; null without any. */
    private var told: Pair<Network, Boolean>? = null

    private val callback = object : NetworkCallback() {
        override fun onCapabilitiesChanged(network: Network, networkCapabilities: NetworkCapabilities) = tell(network, networkCapabilities)

        override fun onLost(network: Network) {
            told = null
        }
    }

    init {
        connectivity.activeNetwork?.let { network -> connectivity.getNetworkCapabilities(network)?.let { tell(network, it) } }
        connectivity.registerDefaultNetworkCallback(callback, Handler(Looper.getMainLooper()))
    }

    private fun tell(network: Network, capabilities: NetworkCapabilities) {
        val now = network to unmetered.none(capabilities::hasCapability)
        if (now == told) return
        told = now
        changed(now.second)
    }

    fun close() = connectivity.unregisterNetworkCallback(callback)
}

/** Tells whether a person sees the app. Its window that is only made anew, for a turned screen, was not gone. */
internal class Visibility(private val app: Application, private val changed: (isVisible: Boolean) -> Unit) : Application.ActivityLifecycleCallbacks {
    private val shown = mutableSetOf<Activity>()

    init {
        app.registerActivityLifecycleCallbacks(this)
    }

    override fun onActivityStarted(activity: Activity) {
        shown += activity
        if (shown.size == 1) changed(true)
    }

    override fun onActivityStopped(activity: Activity) {
        shown -= activity
        if (shown.isEmpty() && !activity.isChangingConfigurations) changed(false)
    }

    override fun onActivityCreated(activity: Activity, savedInstanceState: Bundle?) {}
    override fun onActivityResumed(activity: Activity) {}
    override fun onActivityPaused(activity: Activity) {}
    override fun onActivitySaveInstanceState(activity: Activity, outState: Bundle) {}
    override fun onActivityDestroyed(activity: Activity) {}

    fun close() = app.unregisterActivityLifecycleCallbacks(this)
}
