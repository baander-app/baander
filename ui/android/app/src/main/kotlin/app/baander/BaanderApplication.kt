package app.baander

import android.app.Application
import app.baander.platform.httpClient

class BaanderApplication : Application() {
    val http by lazy(::httpClient)
}
