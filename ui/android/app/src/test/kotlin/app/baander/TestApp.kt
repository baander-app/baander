package app.baander

import android.Manifest
import android.app.Activity
import android.app.Application
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.Bundle
import androidx.activity.compose.LocalActivityResultRegistryOwner
import androidx.activity.result.ActivityResultRegistry
import androidx.activity.result.ActivityResultRegistryOwner
import androidx.activity.result.contract.ActivityResultContract
import androidx.activity.result.contract.ActivityResultContracts.RequestPermission
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.core.app.ActivityOptionsCompat
import androidx.lifecycle.SavedStateHandle
import androidx.test.core.app.ApplicationProvider
import app.baander.client.KeyStoreState
import app.baander.client.SigningKey
import app.baander.client.SigningKeyStore
import app.baander.library.pictureMemory
import app.baander.platform.LocalNetwork
import app.baander.platform.ServerSearch
import app.baander.settings.AppearanceModel
import app.baander.settings.LookStore
import app.baander.start.StartModel
import app.baander.tv.HouseholdModel
import app.baander.tv.TvApp
import java.net.InetAddress
import java.net.UnknownHostException
import okhttp3.Dns
import org.robolectric.Shadows.shadowOf

/** The app of one person on a fake client core, a fake name service and an Android that a test answers for. */
class TestApp {
    private val context = ApplicationProvider.getApplicationContext<Application>()
    val core = FakeCore()

    /** The addresses of each host. */
    val hosts = mutableMapOf<String, String>()
    var keyStore = KeyStoreState("test", "Works")

    /** What the person answers when Android asks, null while they think about it, and what it has asked for. */
    var allowsNetwork: Boolean? = false
    val asked = mutableListOf<String>()

    /** How the app has opened Android's chooser for documents. */
    val choosers = mutableListOf<Intent>()
    private var chooserCode = 0
    var hasChooser = true

    /** What Android has kept of the start pages while the app was away. */
    var saved = SavedStateHandle()

    init {
        core.show("session", session())
        core.show("servers.nearby", """{"servers":[]}""")
        core.show("library.libraries", """{"rows":[],"loading":true}""")
        core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":null}}""")
        core.show("settings.themeMood", """{"value":{"mood":"dark"}}""")
        core.show("settings.accentColor", """{"value":{"color":"violet"}}""")
        core.show("settings.audio", """{"payload":$FLAT_SOUND,"loaded":true}""")
        core.show("devices.signedIn", """{"rows":[]}""")
        core.serve("notifications.unreadCount") { """{"value":{"count":0}}""" }
        core.answer("server.check") { """{"address":${it["address"]},"name":"","localNetwork":false,"encrypted":true,"notice":""}""" }
        core.answer("server.set") {
            core.show("session", session(server = "${it["address"]}".trim('"')))
            """{"message":"Server address saved."}"""
        }
        hosts["music.baander.app"] = "203.0.113.5"
    }

    private val dns = Dns { host -> listOf(InetAddress.getByAddress(host, bytesOf(hosts[host] ?: host))) }
    val start by lazy { StartModel(core, keys(), LocalNetwork(context), ServerSearch { emptyList() }, dns, saved) }
    private val appearance by lazy { AppearanceModel(core, LookStore(context)) }
    private val personal by lazy { PersonalModels(core, context.pictureMemory) }

    /** The same device as the TV of a household. */
    val household by lazy { HouseholdModel(core, keys(), LocalNetwork(context), ServerSearch { emptyList() }, dns) }
    private val members by lazy { PersonalModels(core, context.pictureMemory, isShared = true) }

    /** What the pages of Grethe use while she has the TV. */
    val gretheOnTv get() = members.of("user_grethe", "grethe" to household.turn)

    /** What the pages of Grethe's account use. */
    val grethe get() = personal.of("user_1")

    /** As when Android has ended the app and the person opens it again. Only what Android keeps is still there. */
    fun reopened() = TestApp().also { it.saved = SavedStateHandle.createHandle(keptByAndroid(), null) }

    fun keptByAndroid(): Bundle = saved.savedStateProvider().saveState()

    /** The person picks a [document] in the chooser, or leaves it without one. */
    fun pick(document: Uri?) {
        android.activityResultRegistry.dispatchResult(chooserCode, if (document == null) Activity.RESULT_CANCELED else Activity.RESULT_OK, Intent().setData(document))
    }

    /** Android has ended the app [before] while its chooser was open, and the answer comes to this one. */
    fun awaitChooserOf(before: TestApp) {
        val kept = Bundle().also(before.android.activityResultRegistry::onSaveInstanceState)
        android.activityResultRegistry.onRestoreInstanceState(kept)
        chooserCode = before.chooserCode
    }

    /** The person had refused it at an earlier question. */
    fun refuseNetwork() = shadowOf(context.packageManager).setShouldShowRequestPermissionRationale(Manifest.permission.ACCESS_LOCAL_NETWORK, true)

    fun allowNetwork() = shadowOf(context).grantPermissions(Manifest.permission.ACCESS_LOCAL_NETWORK)

    @Composable
    fun Content() = CompositionLocalProvider(LocalActivityResultRegistryOwner provides android) {
        App(start, appearance, personal, picture)
    }

    private val picture: FilmPicture = { modifier, covered -> Box(modifier.testTag("film below $covered").background(Color(0xFF12355B))) }

    @Composable
    fun OnTv(onCaughtUp: () -> Unit = {}) =
        CompositionLocalProvider(LocalActivityResultRegistryOwner provides android) { TvApp(household, members, onCaughtUp, picture) }

    private val android = object : ActivityResultRegistryOwner {
        override val activityResultRegistry = object : ActivityResultRegistry() {
            override fun <I, O> onLaunch(requestCode: Int, contract: ActivityResultContract<I, O>, input: I, options: ActivityOptionsCompat?) {
                if (contract !is RequestPermission) {
                    if (!hasChooser) throw ActivityNotFoundException()
                    choosers += contract.createIntent(context, input)
                    chooserCode = requestCode
                    return
                }
                asked += "$input"
                val answer = allowsNetwork ?: return
                if (answer) allowNetwork()
                dispatchResult(requestCode, answer)
            }
        }
    }

    private fun keys() = object : SigningKeyStore {
        override val state get() = keyStore
        override fun create(name: String): SigningKey = error("The core is a fake.")
        override fun load(name: String): SigningKey? = null
        override fun remove(name: String) = Unit
    }

    private fun bytesOf(address: String): ByteArray =
        if (address.all { it.isDigit() || it == '.' }) InetAddress.getByName(address).address else throw UnknownHostException(address)
}

/** The state of somebody who is signed in, or of nobody. */
fun session(server: String = "", account: String? = null, failure: String? = null) =
    """{"server":"$server","signedIn":${account != null},"account":${account ?: "null"},"failure":${failure?.let { """{"message":"$it","code":""}""" }}}"""

const val GRETHE = """{"id":"user_1","name":"Grethe","email":"grethe@baander.app"}"""
const val HOME_SERVER = "http://192.168.1.20:8080"
const val PUBLIC_SERVER = "https://music.baander.app"
const val HOME_NOTICE = "This address works only in your home network. For use on the way, enter the server's public address or use a VPN."

/** What the client core says of a private address. */
fun homeServer(name: String = "") =
    """{"address":"$HOME_SERVER","name":"$name","localNetwork":true,"encrypted":false,"notice":"$HOME_NOTICE","noticeAbout":"network"}"""

/** The sound settings of an account that has changed none. */
const val FLAT_SOUND = """{"enabled":true,"eqMode":"graphic","preset":"FLAT","bands":[{"gain":0,"q":0.7},{"gain":0,"q":0.7}],"normalizationEnabled":false}"""

const val LIMIT = """{"on":true,"video":720,"music":160,
    "videoChoices":[{"value":360,"label":"360p"},{"value":480,"label":"480p"},{"value":720,"label":"720p"},{"value":1080,"label":"1080p"}],
    "musicChoices":[{"value":64,"label":"64 kbps"},{"value":96,"label":"96 kbps"},{"value":128,"label":"128 kbps"},{"value":160,"label":"160 kbps"},
        {"value":192,"label":"192 kbps"},{"value":256,"label":"256 kbps"}]}"""
