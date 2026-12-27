package app.baander.start

import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.call
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.core.watch
import app.baander.platform.LocalNetwork
import app.baander.platform.ServerSearch
import java.io.IOException
import java.net.InetAddress
import java.net.UnknownHostException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.catch
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable
import okhttp3.Dns
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull

/** The pages between the first start and the library. */
enum class StartPage {
    /** Says what the home network is for, before Android asks for it. */
    FindServer,
    Servers,

    /** The server is at home, and Android keeps the app out of there. */
    NetworkBlocked,
    SignIn,
    Code,
}

@Serializable
data class NearbyServer(val name: String, val url: String)

@Serializable
private data class Nearby(val servers: List<NearbyServer>)

/** What `server.check` says of an address. */
@Serializable
data class CheckedServer(val address: String, val name: String, val localNetwork: Boolean, val notice: String, val noticeAbout: String = "") {
    /** That somebody can use the server only at home is worth a word once, and that nothing encrypts the password each time. */
    val isAboutNetwork get() = noticeAbout == "network"
}

/**
 * Finds a server and makes it that of this device, which [onConnected] hears before anybody can press something else.
 * The last of the [pages] is on the screen.
 */
@Stable
class ServerFinder(
    private val core: ClientCore,
    private val network: LocalNetwork,
    private val search: ServerSearch,
    private val dns: Dns,
    private val scope: CoroutineScope,
    val pages: MutableList<StartPage>,
    private val onConnected: suspend (CheckedServer) -> Unit,
) {
    val address = TextFieldState()
    var isNetworkClosed by mutableStateOf(network.isClosed)
        private set

    /** Android has to be asked for the home network now. */
    var isAskingForNetwork by mutableStateOf(false)
        private set
    val nearby: StateFlow<List<NearbyServer>> = core.watch<Nearby>("servers.nearby").map { it.servers }
        .stateIn(scope, SharingStarted.WhileSubscribed(5000), emptyList())
    var isConnecting by mutableStateOf(false)
        private set
    private var connecting: Job? = null
    var problem by mutableStateOf<String?>(null)
        private set

    fun firstPage() = if (network.isClosed) StartPage.FindServer else StartPage.Servers

    /** Listens for the servers of the home network until it is cancelled. */
    suspend fun findServers() {
        if (network.isClosed) return
        search.answers().catch { if (it !is IOException) throw it }
            .collect { core.give("servers.receive", parametersOf("sender" to it.sender), it.bytes) }
    }

    fun askForNetwork() {
        isAskingForNetwork = true
    }

    /** The question is on its way. Turning the device must not send a second one after it. */
    fun networkAsked() {
        isAskingForNetwork = false
    }

    /** Android has asked the person, or does not ask any more. */
    fun networkAnswered() {
        isNetworkClosed = network.isClosed
        when (pages.last()) {
            StartPage.FindServer -> open(listOf(StartPage.Servers))
            StartPage.Servers -> if (isNetworkClosed) pages += StartPage.NetworkBlocked else connect()
            else -> Unit
        }
    }

    /** The app is seen again, perhaps after a visit to Android's settings. */
    fun returned() {
        isNetworkClosed = network.isClosed
        if (pages.lastOrNull() == StartPage.NetworkBlocked && !isNetworkClosed) {
            leavePage()
            connect()
        }
    }

    fun typeAddress() = open(listOf(StartPage.Servers))

    fun choose(server: NearbyServer) {
        address.setTextAndPlaceCursorAtEnd(server.url)
        connect()
    }

    fun connect() {
        if (isConnecting) return
        isConnecting = true
        problem = null
        connecting = scope.launch {
            try {
                connectTo(address.text.toString())
            } catch (failure: ClientFailure) {
                problem = failure.message
            } finally {
                isConnecting = false
            }
        }
    }

    /** Somebody has left the page. A server that is found for them after that does not become the one of this device. */
    fun giveUp() {
        connecting?.cancel()
    }

    /** Somebody comes to the page anew. */
    fun forgetProblem() {
        problem = null
    }

    private suspend fun connectTo(typed: String) {
        val url = typed.trim().toHttpUrlOrNull()
        val host = url?.host
        val addresses = host?.let { addressesOf(it) }.orEmpty()
        if (host != null && withContext(Dispatchers.IO) { network.isClosedTo(host, addresses) }) return askForNetwork()
        // The client core takes a name with other letters than a to z only in its ASCII form.
        val server = check(if (typed.all { it.code < 128 }) typed else url?.toString() ?: typed, addresses)
        withContext(NonCancellable) {
            core.perform("server.set", "address" to server.address)
            onConnected(server)
        }
    }

    suspend fun check(address: String): CheckedServer = check(address, address.toHttpUrlOrNull()?.host?.let { addressesOf(it) }.orEmpty())

    /** A name can lead into the home network, which the client core cannot see. */
    private suspend fun check(address: String, resolved: List<InetAddress>): CheckedServer =
        core.call("server.check", "address" to address, "resolved" to resolved.map { it.hostAddress.orEmpty().substringBefore('%') })

    private suspend fun addressesOf(host: String): List<InetAddress> = withContext(Dispatchers.IO) {
        try {
            dns.lookup(host)
        } catch (_: UnknownHostException) {
            emptyList()
        }
    }

    /** `removeLast()` would be the one of Java, which Android has only since version 15. */
    fun leavePage() {
        pages.removeAt(pages.lastIndex)
    }

    fun open(stack: List<StartPage>) {
        pages.clear()
        pages.addAll(stack)
    }
}
