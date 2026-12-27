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
import app.baander.core.perform
import app.baander.core.watch
import app.baander.platform.LocalNetwork
import app.baander.platform.ServerSearch
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import okhttp3.Dns

/** What a person should know of the address before they sign in. */
data class AddressNotice(val text: String, val isLocal: Boolean)

/**
 * Finds the server and signs in. It outlives the activity, so turning the device interrupts nothing. When Android ends
 * the app, the page, the address and the email are kept, and the password and the code are not.
 */
class StartModel(
    private val core: ClientCore, keys: SigningKeyStore, network: LocalNetwork, search: ServerSearch, dns: Dns, saved: SavedStateHandle,
) : ViewModel() {
    val email = TextFieldState()
    val password = TextFieldState()
    val code = TextFieldState()

    /** Empty until the session is known. */
    val pages = mutableStateListOf<StartPage>()
    val finder = ServerFinder(core, network, search, dns, viewModelScope, pages, ::connected)

    /** Null until the client core has said who is signed in. */
    var session by mutableStateOf<Session?>(null)
        private set

    /** Somebody who is signed in looks for another server. */
    var isChoosingServer by mutableStateOf(false)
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
        finder.address.setTextAndPlaceCursorAtEnd(left?.getString(ADDRESS).orEmpty())
        email.setTextAndPlaceCursorAtEnd(left?.getString(EMAIL).orEmpty())
        saved.setSavedStateProvider(SAVED) {
            Bundle().apply {
                putString(ADDRESS, finder.address.text.toString())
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
            first.server.isEmpty() -> listOf(finder.firstPage())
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
        if (finder.isConnecting) return
        if (before?.signedIn == true && !next.signedIn) {
            hasTried = false
            isChoosingServer = false
            finder.open(SIGN_IN)
            lookUpServer()
        }
        if (!next.signedIn && !hasTried) signInProblem = next.failure?.message
    }

    /** The server's name, and what holds for each sign-in there. That an address is of this network is said only once. */
    private fun lookUpServer(): Job = viewModelScope.launch {
        notice = null
        serverName = ""
        try {
            val server = finder.check(checkNotNull(session).server)
            serverName = server.name
            notice = noticeOf(server).takeUnless { server.isAboutNetwork }
        } catch (_: ClientFailure) {
            // The sign-in will say it.
        }
    }

    private suspend fun connected(server: CheckedServer) {
        // It was typed for the server before.
        password.clearText()
        hasTried = false
        serverName = server.name
        notice = noticeOf(server)
        val now = core.call<Session>("session")
        signInProblem = now.failure?.message
        isChoosingServer = false
        finder.open(SIGN_IN)
        session = now
    }

    private fun noticeOf(server: CheckedServer) = AddressNotice(server.notice, server.isAboutNetwork).takeIf { it.text.isNotEmpty() }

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
        if (pages.size > 1) return finder.leavePage()
        finder.giveUp()
        isChoosingServer = false
    }

    /** From any page, also of somebody who is signed in. */
    fun chooseServer() {
        if (session?.signedIn == true) {
            isChoosingServer = true
            finder.open(listOf(finder.firstPage()))
        } else {
            back()
        }
        finder.forgetProblem()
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
