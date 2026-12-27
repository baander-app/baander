package app.baander.tv

import android.util.Log
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import app.baander.client.ClientFailure
import app.baander.client.SigningKeyStore
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.MEMBER_CHANGED
import app.baander.core.call
import app.baander.core.failing
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.core.watch
import app.baander.platform.LocalNetwork
import app.baander.platform.ServerSearch
import app.baander.platform.problem
import app.baander.start.CheckedServer
import app.baander.start.ServerFinder
import app.baander.start.StartPage
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull
import kotlinx.serialization.Serializable
import okhttp3.Dns

/** The state `members`: who is signed in on this TV, and who uses it. */
@Serializable
data class Household(val server: String = "", val pins: Boolean = false, val members: List<Member> = emptyList()) {
    val active get() = members.firstOrNull { it.active }

    fun member(id: String?) = members.firstOrNull { it.id == id }
}

@Serializable
data class Member(
    val id: String,
    val account: String = "",
    val name: String = "",
    val active: Boolean = false,
    val hasPin: Boolean = false,
    val lockedForSeconds: Int = 0,
    /** What comes before this member can use the TV: `nothing`, `pin` or `approval`. */
    val asks: String = "nothing",
)

/** The state `members.pair`: the sign-in that somebody approves on their phone. */
@Serializable
data class Pairing(
    val state: String = "requesting",
    val code: Code? = null,
    val member: String = "",
    val otherAccount: String = "",
    val error: String = "",
    val notice: String = "",
) {
    @Serializable
    data class Code(val userCode: String, val address: String, val qr: List<List<Boolean>> = emptyList())
}

/** The state `together`: who watches together, and what is to say about those who cannot see the title. */
@Serializable
data class Together(val members: List<String> = emptyList(), val starter: String = "", val warning: String = "")

/** The state `members.send`: what another device has sent to a member here. */
@Serializable
data class Send(
    /** The one who uses the TV is asked whether somebody else may play here. */
    val question: Question? = null,
    /** What was let in and does not play. */
    val failure: Failure? = null,
    /** The sender has a PIN that nobody has entered, so the TV shows the player and none of their pages. */
    val playerOnly: Boolean = false,
    /** That PIN is due now. */
    val pin: Due? = null,
) {
    @Serializable
    data class Question(val title: String = "", val message: String = "", val secondsLeft: Int = 0)

    @Serializable
    data class Failure(val name: String = "", val message: String = "", val interrupted: Interrupted? = null)

    /** What the send has ended, and the words of the button that goes back to it. */
    @Serializable
    data class Interrupted(val name: String = "", val position: Double = 0.0, val resumeText: String = "")

    @Serializable
    data class Due(val member: String = "", val name: String = "")
}

/** A page about the people of the household. It lies over the pages of the member who uses the TV. */
sealed interface HouseholdPage {
    /** Who's listening. */
    data object Who : HouseholdPage

    /** The code of a sign-in: of somebody new, or of a [member] who approves the TV again and, with [forgetsPin], loses their PIN by it. */
    data class Code(val member: String? = null, val forgetsPin: Boolean = false) : HouseholdPage

    /** Asks for the PIN of a member who wants the TV, or who watches with others. */
    data class Pin(val member: String, val isForGroup: Boolean = false) : HouseholdPage

    /** The choice of those who watch together. */
    data object Together : HouseholdPage
}

/** The people who share this TV, and the server that they are signed in to. It outlives the activity. */
class HouseholdModel(
    private val core: ClientCore, keys: SigningKeyStore, network: LocalNetwork, search: ServerSearch, dns: Dns,
) : ViewModel() {
    /** Null until the client core has said who is signed in. */
    var household by mutableStateOf<Household?>(null)
        private set
    var together by mutableStateOf(Together())
        private set

    var send by mutableStateOf(Send())
        private set

    /** The member who uses the TV has come by a send, or gone back to what one has ended, and not from the picker. */
    var isBySend by mutableStateOf(false)
        private set

    /** Counts the turns of the members. The core ends every watch with a turn, also when the same member begins the next one. */
    var turn by mutableIntStateOf(0)
        private set

    /** Why nobody can sign in on this device: it cannot keep a key. */
    var keyProblem by mutableStateOf<String?>(null)
        private set

    /** Empty while the pages of the member are shown. */
    val pages = mutableStateListOf<HouseholdPage>()

    /** The pages of the way to a server. Empty while there is one. */
    val serverPages = mutableStateListOf<StartPage>()
    val finder = ServerFinder(core, network, search, dns, viewModelScope, serverPages, ::connected)

    /** What is to know of a server on the internet before somebody signs in there. */
    var serverNotice by mutableStateOf("")
        private set
    var pairing by mutableStateOf(Pairing())
        private set
    private var pairingAgain: () -> Unit = {}

    /** Who has signed in and does not have the focus on the page of the members yet. */
    var arrived by mutableStateOf<String?>(null)
        private set

    /** Whether the pages show who has the TV now. They do not after the app was hidden, until [catchUp]. */
    var isCaughtUp by mutableStateOf(true)
        private set

    /** Why the last thing that somebody asked for has not happened. */
    var problem by mutableStateOf<String?>(null)
        private set
    var isBusy by mutableStateOf(false)
        private set

    /** Those who are chosen to watch together, the one whose pages are shown first. */
    val chosen = mutableStateListOf<String>()
    private val pins = mutableStateMapOf<String, String>()

    init {
        viewModelScope.launch { core.watch<Household>("members").collect(::follow) }
        viewModelScope.launch { core.watch<Together>("together").failing { Together() }.collect { together = it } }
        viewModelScope.launch { core.watch<Send>("members.send").failing { Send() }.collect { send = it } }
        viewModelScope.launch { keyProblem = keys.problem() }
        viewModelScope.launch { snapshotFlow { household?.active?.id }.collectLatest { if (it != null) countTurns() } }
    }

    private suspend fun countTurns() {
        while (true) {
            // Any state of the member ends with their turn.
            val isOver = try {
                core.watch<Item>("live").collect {}
                false
            } catch (failure: ClientFailure) {
                failure.code == MEMBER_CHANGED
            }
            delay(TURN_CHANGES)
            if (isOver) turn++
        }
    }

    private fun follow(next: Household) {
        val before = household
        val isFirst = before == null
        household = next
        val isNew = !isFirst && next.active != null && next.active?.id != before.active?.id
        if (isNew) {
            // Whoever is chosen here is at work until the pages of the choice have gone.
            isBySend = !isBusy
            if (isBySend) pages.clear()
        }
        if (isFirst && next.server.isEmpty()) serverPages += finder.firstPage()
        // The member can go while they remove their PIN, and then another one is to be chosen.
        if (next.active == null && pages.firstOrNull() != HouseholdPage.Who) pages.add(0, HouseholdPage.Who)
        if (isFirst && next.server.isNotEmpty() && next.members.isEmpty()) pages += HouseholdPage.Code()
        chosen.retainAll { next.member(it) != null }
        // Android ends an app that is not in use, and there is nothing to choose for the only member.
        if (isFirst && next.active == null) next.members.singleOrNull()?.takeIf { it.asks == "nothing" }?.let(::choose)
    }

    fun fallBehind() {
        isCaughtUp = false
    }

    /** Whoever opens a TV that nobody has begins at the first page, without the choice and the PINs that somebody else has left. */
    suspend fun catchUp() {
        val now = core.call<Household>("members")
        if (now.active == null) {
            pages.removeAll { it == HouseholdPage.Together || it is HouseholdPage.Pin }
            chosen.clear()
            pins.clear()
        }
        follow(now)
        isCaughtUp = true
    }

    private suspend fun connected(server: CheckedServer) {
        serverNotice = if (server.isAboutNetwork) "" else server.notice
        val now = core.watch<Household>("members").first()
        serverPages.clear()
        household = now
        if (now.active == null) {
            show(HouseholdPage.Who)
            if (now.members.isEmpty()) pages += HouseholdPage.Code()
        }
    }

    // The pages

    /** The member who uses the TV looks at who else could. */
    fun openPicker() = show(HouseholdPage.Who)

    private fun show(page: HouseholdPage) {
        pages.clear()
        pages += page
        problem = null
    }

    private fun open(page: HouseholdPage) {
        pages += page
        problem = null
    }

    /** The first page stays while nobody uses the TV. */
    val canGoBack get() = pages.size > 1 || household?.active != null

    fun back() {
        if (!canGoBack || pages.isEmpty()) return
        val left = pages.removeAt(pages.lastIndex)
        if (left is HouseholdPage.Pin && left.isForGroup) pins.clear()
        if (left == HouseholdPage.Together) chosen.clear()
        problem = null
    }

    fun chooseServer() {
        finder.forgetProblem()
        serverPages.clear()
        serverPages += finder.firstPage()
    }

    fun leaveServerPage() {
        if (serverPages.size > 1) return finder.leavePage()
        if (household?.server.isNullOrEmpty()) return
        finder.giveUp()
        serverPages.clear()
    }

    // Signing in

    fun addMember() = open(HouseholdPage.Code())
    fun forgetPin(member: String) = open(HouseholdPage.Code(member, forgetsPin = true))

    /** Goes on for as long as the caller runs, and then the code is worth nothing. */
    suspend fun signIn(page: HouseholdPage.Code) {
        while (true) {
            pairing = Pairing()
            val watched = core.watch<Pairing>("members.pair", "member" to page.member, "forgetPin" to true.takeIf { page.forgetsPin })
            pairingAgain = watched.retry
            watched.failing { Pairing(state = "failed", error = it.message) }.collect {
                pairing = it
                if (it.state == "completed") signedIn(it.member)
            }
            // The core has ended the watch, and only a new one can try again.
            val isAsked = CompletableDeferred<Unit>()
            pairingAgain = { isAsked.complete(Unit) }
            isAsked.await()
        }
    }

    fun signInAgain() = pairingAgain()

    /** Another account has approved than the one that was asked for. */
    fun addThatAccount() {
        pages.removeAt(pages.lastIndex)
        addMember()
    }

    private fun signedIn(member: String) {
        arrived = member
        serverNotice = ""
        // Whoever has forgotten their PIN is not asked for it any more.
        while (pages.lastOrNull() is HouseholdPage.Code || pages.lastOrNull() is HouseholdPage.Pin) pages.removeAt(pages.lastIndex)
        if (household?.active == null && pages.isEmpty()) pages += HouseholdPage.Who
    }

    /** Whoever has just signed in gets the focus, once. */
    fun welcome(): String? = arrived.also { arrived = null }

    fun signOut(member: String) = work {
        core.perform("members.signOut", "member" to member)
    }

    // Who uses the TV

    fun choose(member: Member) = when (member.asks) {
        "approval" -> open(HouseholdPage.Code(member.id))
        "pin" -> open(HouseholdPage.Pin(member.id))
        else -> work {
            core.perform("members.choose", "member" to member.id)
            begins(member.id)
        }
    }

    fun enterPin(page: HouseholdPage.Pin, pin: String) {
        if (!page.isForGroup) return work {
            core.perform("members.unlock", "member" to page.member, "pin" to pin)
            begins(page.member)
        }
        pins[page.member] = pin
        pages.removeAt(pages.lastIndex)
        startTogether()
    }

    /** The answer of the core can come before its news of who uses the TV. */
    private suspend fun begins(member: String) {
        withTimeoutOrNull(NEWS) { snapshotFlow { household?.active?.id }.first { it == member } }
        chosen.clear()
        pins.clear()
        pages.clear()
    }

    /** Sets the PIN of the member who uses the TV. */
    fun setPin(pin: String, current: String?, onDone: () -> Unit) = work {
        core.perform("members.setPin", "pin" to pin, "current" to current)
        onDone()
    }

    // Watching together

    fun chooseSeveral() = open(HouseholdPage.Together)

    fun toggle(member: Member) {
        if (member.asks == "approval") return open(HouseholdPage.Code(member.id))
        problem = null
        if (!chosen.remove(member.id)) chosen += member.id
    }

    /** Asks for the PINs that are missing first. */
    fun startTogether() {
        val asked = chosen.firstOrNull { household?.member(it)?.asks == "pin" && it !in pins }
        if (asked != null) return open(HouseholdPage.Pin(asked, isForGroup = true))
        val starter = chosen.firstOrNull() ?: return
        val members = chosen.map { parametersOf("member" to it, "pin" to pins[it]) }
        work {
            try {
                core.perform("together.start", "members" to members, "starter" to starter)
                begins(starter)
            } catch (failure: ClientFailure) {
                val member = failure.reason
                // Whoever has gone back meanwhile is not asked any more.
                if (member != null && failure.code.startsWith("pin_") && HouseholdPage.Together in pages) {
                    pins.remove(member)
                    pages += HouseholdPage.Pin(member, isForGroup = true)
                }
                throw failure
            }
        }
    }

    fun endTogether() = work { core.perform("together.end") }

    /** The core says who of the group cannot see the title of this page. */
    suspend fun look(kind: String, id: String) {
        try {
            core.perform("together.look", "titleKind" to kind, "titleId" to id)
        } catch (_: ClientFailure) {
            // It only warns.
        }
    }

    // What plays, and what others send

    /** Nothing happens when nothing plays, or when somebody else was faster with an answer. */
    fun tell(operation: String) {
        viewModelScope.launch {
            try {
                core.perform(operation)
            } catch (failure: ClientFailure) {
                Log.w("Baander", "$operation: ${failure.message}")
            }
        }
    }

    /** The PIN of a member who has come by a send. */
    fun enterDuePin(due: Send.Due, pin: String) = work { core.perform("members.unlock", "member" to due.member, "pin" to pin) }

    fun cancelDuePin() {
        problem = null
        tell("members.cancelPin")
    }

    fun forgetProblem() {
        problem = null
    }

    private fun work(task: suspend () -> Unit) {
        if (isBusy) return
        isBusy = true
        problem = null
        viewModelScope.launch {
            try {
                task()
            } catch (failure: ClientFailure) {
                problem = failure.message
            } finally {
                isBusy = false
            }
        }
    }

    private companion object {
        /** So long the core and the pages may take for the change from one member to the next, in milliseconds. */
        const val TURN_CHANGES = 100L
        const val NEWS = 2_000L
    }
}
