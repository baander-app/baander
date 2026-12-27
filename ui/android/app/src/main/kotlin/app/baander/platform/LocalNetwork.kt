package app.baander.platform

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.net.ConnectivityManager
import android.os.Build
import java.net.Inet6Address
import java.net.InetAddress

/** The home network, which Android closes to an app until a person has allowed it "Nearby devices". */
class LocalNetwork(private val context: Context) {
    /** Android gives no error for it: a connection to a local address then just takes until its time is over. */
    val isClosed: Boolean
        get() = Build.VERSION.SDK_INT >= 37 &&
            context.checkSelfPermission(Manifest.permission.ACCESS_LOCAL_NETWORK) != PackageManager.PERMISSION_GRANTED

    /** Whether the address belongs to a device in the same network, also when the whole internet could reach it there. */
    fun holds(address: InetAddress): Boolean =
        address.isSiteLocalAddress || address.isLinkLocalAddress || address.isUniqueLocal || isDirectlyReached(address)

    /** Whether Android keeps the app away from this host, whose name leads to these [addresses]. */
    fun isClosedTo(host: String, addresses: List<InetAddress>): Boolean =
        // A name of the home network leads to nothing while that is closed.
        isClosed && (addresses.any(::holds) || (addresses.isEmpty() && host.endsWith(".local")))

    private fun isDirectlyReached(address: InetAddress): Boolean {
        val connectivity = context.getSystemService(ConnectivityManager::class.java)
        val routes = connectivity.getLinkProperties(connectivity.activeNetwork)?.routes.orEmpty()
        return routes.any { it.gateway?.isAnyLocalAddress != false && it.matches(address) }
    }
}

/** An address of `fc00::/7`, the private ones of IPv6. */
private val InetAddress.isUniqueLocal get() = this is Inet6Address && address[0].toInt() and 0xfe == 0xfc
