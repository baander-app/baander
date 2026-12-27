package app.baander.start

import android.os.Bundle
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.clearText
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import app.baander.client.ClientFailure
import app.baander.client.SigningKeyStore
import app.baander.core.ClientCore
import app.baander.core.Session
import app.baander.core.call
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.core.watch
import app.baander.platform.LocalNetwork
import app.baander.platform.ServerSearch
import java.io.IOException
import java.net.InetAddress
import java.net.UnknownHostException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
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
private data class CheckedServer(val address: String, val name: String, val localNetwork: Boolean, val notice: String)

/** What a person should know of the address before they sign in. */
data class AddressNotice(val text: String, val isLocal: Boolean)

/**
 * Finds the server and signs in. It outlives the activity, so turning the device interrupts nothing. When Android ends
 * the app, the page, the address and the email are kept, and the password and the code are not.
 */
class StartModel(
    private val core: ClientCore,
    keys: SigningKeyStore,
    private val network: LocalNetwork,
    private val search: ServerSearch,
    private val dns: Dns,
    saved: SavedStateHandle,
) : ViewModel() {
    val address = TextFieldState()
    val email = TextFieldState()
    val password = TextFieldState()
    val code = TextFieldState()

    /** Empty until the session is known. */
    val pages = mutableStateListOf<StartPage>()

    /** Null until the client core has said who is signed in. */
    var session by mutableStateOf<Session?>(null)
        private set

    /** Somebody who is signed in looks for another server. */
    var isChoosingServer by mutableStateOf(false)
        private set
    var isNetworkClosed by mutableStateOf(network.isClosed)
        private set

    /** Android has to be asked for the home network now. */
    var isAskingForNetwork by mutableStateOf(false)
        private set
    val nearby: StateFlow<List<NearbyServer>> = core.watch<Nearby>("servers.nearby").map { it.servers }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5000), emptyList())
    var isConnecting by mutableStateOf(false)
        private set
    var addressProblem by mutableStateOf<String?>(null)
        private set

    /** Empty for a server that has told none. */
    var serverName by mutableStateOf("")
        private set
    var notice by mutableStateOf<AddressNotice?>(null)
        private set
    var isSigningIn by mutableStateOf(false)
        private set
    var signInProblem by mutableStateOf<String?>(null)
        private set
    var codeProblem by mutableStateOf<String?>(null)
        private set

    /** Why nobody can sign in on this device: it cannot keep a key. */
    var keyProblem by mutableStateOf<String?>(null)
        private set

    /** What the session says is wrong is from before the person has tried to sign in. */
    private var hasTried = false

    init {
        val left = saved.get<Bundle>(SAVED)
        address.setTextAndPlaceCursorAtEnd(left?.getString(ADDRESS).orEmpty())
        email.setTextAndPlaceCursorAtEnd(left?.getString(EMAIL).orEmpty())
        saved.setSavedStateProvider(SAVED) {
            Bundle().apply {
                putString(ADDRESS, address.text.toString())
                putString(EMAIL, email.text.toString())
                putStringArrayList(PAGES, pages.mapTo(ArrayList(), StartPage::name))
                putBoolean(CHOOSING, isChoosingServer)
            }
        }
        viewModelScope.launch {
            // Without the password, which nothing keeps, there is no use for a code.
            val pagesLeft = left?.getStringArrayList(PAGES).orEmpty().map(StartPage::valueOf) - StartPage.Code
            begin(core.call("session"), pagesLeft, left?.getBoolean(CHOOSING) == true)
            core.watch<Session>("session").collect(::follow)
        }
        viewModelScope.launch {
            val state = withContext(Dispatchers.IO) { keys.state }
            if (!state.usable) keyProblem = state.summary
        }
    }

    private fun begin(first: Session, pagesLeft: List<StartPage>, wasChoosingServer: Boolean) {
        pages += when {
            pagesLeft.isNotEmpty() -> pagesLeft
            first.server.isEmpty() -> listOf(serverPage())
            else -> SIGN_IN
        }
        isChoosingServer = wasChoosingServer && first.signedIn
        signInProblem = first.failure?.message
        session = first
        if (pages.last() == StartPage.SignIn) lookUpServer()
    }

    private fun follow(next: Session) {
        val before = session
        session = next
        if (isConnecting) return
        if (before?.signedIn == true && !next.signedIn) {
            hasTried = false
            isChoosingServer = false
            open(SIGN_IN)
            lookUpServer()
        }
        if (!next.signedIn && !hasTried) signInProblem = next.failure?.message
    }

    /** The server's name, and what holds for each sign-in there. That an address is of this network is said only once. */
    private fun lookUpServer(): Job = viewModelScope.launch {
        notice = null
        serverName = ""
        try {
            val server = check(checkNotNull(session).server)
            serverName = server.name
            notice = noticeOf(server).takeUnless { server.localNetwork }
        } catch (_: ClientFailure) {
            // The sign-in will say it.
        }
    }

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
        addressProblem = null
        viewModelScope.launch {
            try {
                connectTo(address.text.toString())
            } catch (failure: ClientFailure) {
                addressProblem = failure.message
            } finally {
                isConnecting = false
            }
        }
    }

    private suspend fun connectTo(typed: String) {
        val url = typed.trim().toHttpUrlOrNull()
        val host = url?.host
        val addresses = host?.let { addressesOf(it) }.orEmpty()
        if (host != null && withContext(Dispatchers.IO) { network.isClosedTo(host, addresses) }) return askForNetwork()
        // The client core takes a name with other letters than a to z only in its ASCII form.
        val server = check(if (typed.all { it.code < 128 }) typed else url?.toString() ?: typed, addresses)
        core.perform("server.set", "address" to server.address)
        // It was typed for the server before.
        password.clearText()
        hasTried = false
        serverName = server.name
        notice = noticeOf(server)
        val now = core.call<Session>("session")
        signInProblem = now.failure?.message
        isChoosingServer = false
        open(SIGN_IN)
        session = now
    }

    private suspend fun check(address: String): CheckedServer =
        check(address, address.toHttpUrlOrNull()?.host?.let { addressesOf(it) }.orEmpty())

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

    private fun noticeOf(server: CheckedServer) = AddressNotice(server.notice, server.localNetwork).takeIf { it.text.isNotEmpty() }

    val canSignIn get() = !isSigningIn && email.text.isNotBlank() && password.text.isNotEmpty()
    val canSendCode get() = !isSigningIn && code.text.length == CODE_LENGTH

    fun signIn() {
        if (canSignIn) logIn(secondFactor = null)
    }

    fun sendCode() {
        if (canSendCode) logIn(code.text.toString())
    }

    private fun logIn(secondFactor: String?) {
        hasTried = true
        isSigningIn = true
        viewModelScope.launch {
            try {
                core.perform(
                    "session.login", "email" to email.text.trim(), "password" to password.text, "secondFactor" to secondFactor,
                )
                password.clearText()
                forgetCode()
                signInProblem = null
            } catch (failure: ClientFailure) {
                refused(failure, secondFactor)
            } finally {
                isSigningIn = false
            }
        }
    }

    private fun refused(failure: ClientFailure, secondFactor: String?) {
        signInProblem = null
        when {
            failure.code == CODE_REQUIRED && secondFactor == null -> if (pages.last() == StartPage.SignIn) pages += StartPage.Code
            secondFactor == null -> signInProblem = failure.message
            else -> {
                codeProblem = failure.message
                // The server has seen this one, and takes none twice.
                if (failure.status != null) code.clearText()
            }
        }
    }

    private fun forgetCode() {
        code.clearText()
        codeProblem = null
    }

    fun back() {
        if (pages.last() == StartPage.Code) forgetCode()
        if (pages.size > 1) leavePage() else isChoosingServer = false
    }

    /** `removeLast()` would be the one of Java, which Android has only since version 15. */
    private fun leavePage() = pages.removeAt(pages.lastIndex)

    /** From any page, also of somebody who is signed in. */
    fun chooseServer() {
        if (session?.signedIn == true) {
            isChoosingServer = true
            open(listOf(serverPage()))
        } else {
            back()
        }
        addressProblem = null
    }

    private fun serverPage() = if (network.isClosed) StartPage.FindServer else StartPage.Servers

    private fun open(stack: List<StartPage>) {
        pages.clear()
        pages.addAll(stack)
    }

    private companion object {
        val SIGN_IN = listOf(StartPage.Servers, StartPage.SignIn)
        const val CODE_LENGTH = 6
        const val CODE_REQUIRED = "AUTH_TOTP_REQUIRED"
        const val SAVED = "start"
        const val ADDRESS = "address"
        const val EMAIL = "email"
        const val PAGES = "pages"
        const val CHOOSING = "choosing"
    }
}
