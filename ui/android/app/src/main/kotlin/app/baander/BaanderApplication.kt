package app.baander

import android.app.Application
import app.baander.core.ClientCore
import app.baander.core.RunningCore
import app.baander.platform.PlatformServices
import app.baander.platform.RunningClient
import app.baander.platform.httpClient

class BaanderApplication : Application() {
    val http by lazy(::httpClient)
    val services by lazy { PlatformServices(this, http) }

    /** The client of the person whose phone or tablet this is. It lives as long as the app, whatever becomes of its pages. */
    val core: ClientCore by lazy { RunningCore(RunningClient(this, services).client) }
}
