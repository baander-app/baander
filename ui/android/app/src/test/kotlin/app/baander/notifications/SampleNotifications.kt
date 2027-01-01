package app.baander.notifications

import app.baander.FakeCore
import app.baander.SampleLibrary
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonPrimitive

/**
 * Invented notifications as the client core describes them, the newest first, and the kinds that the server offers. The two about podcasts
 * belong to the shows of [app.baander.listening.SampleListening].
 */
class SampleNotifications(private val core: FakeCore) {
    data class Notification(
        val id: String, val title: String, val body: String, val createdAt: String, val openKind: String = "", val openId: String = "", val isRead: Boolean = false,
    )

    val notifications = mutableListOf(
        Notification("froze", "Harbour Talk", "The winter that the bay froze", "2026-12-28T17:03:00+00:00", "podcastEpisode", "froze"),
        Notification("invited", "Party invitation", "Ghita Nørby invited you to their watch party.", "2026-12-27T19:40:00+00:00", "party", "party-1"),
        Notification("atlas", "Atlas of Small Inventions", "2 new episodes, the newest: The zipper", "2026-12-27T08:15:00+00:00", "podcastShow", "atlas", isRead = true),
        Notification(
            "scan", "Library scan completed",
            "Scan completed: 1204 files discovered, 37 processed. A library of books takes EPUB files alone, so 12 PDF files were left out.",
            "2026-12-24T11:30:00+00:00", isRead = true,
        ),
        Notification("passkey", "Passkey registered", "A new passkey \"Ove Sprogøe’s phone\" was registered on your account.", "2026-11-02T07:05:00+00:00", isRead = true),
    )
    val unread get() = notifications.count { !it.isRead }

    /** The channels that are on, by kind, and those that the server offers. */
    private val on = mutableMapOf(
        "podcasts" to setOf("in_app", "push"), "party" to setOf("in_app", "push"), "background_jobs" to setOf("in_app"), "security" to setOf("email"),
    )
    var offered = CHANNELS.keys

    fun isOn(kind: String, channel: String) = channel in on.getValue(kind)

    /** Serves them, as the account of the app begins with none. */
    fun serve() = with(core) {
        serve("notifications.list") { asked ->
            val shown = notifications.take(PART * (asked["parts"]?.jsonPrimitive?.int ?: 1))
            """{"rows":[${shown.joinToString(transform = ::row)}],"total":${shown.size},"complete":${shown.size == notifications.size},"loading":false}"""
        }
        serve("notifications.unreadCount") { SampleLibrary.value("""{"count":$unread}""") }
        serve("notifications.kinds") { SampleLibrary.list(KINDS.map(::row), value = """{"pushNote":"${if ("push" in offered) PUSH_NOTE else ""}"}""") }
        answer("notifications.markRead") { asked -> change { all -> all.map { if (it.id == asked.text("publicId")) it.copy(isRead = true) else it } } }
        answer("notifications.markAllRead") { change { all -> all.map { it.copy(isRead = true) } } }
        answer("notifications.delete") { asked -> change { all -> all.filter { it.id != asked.text("publicId") } } }
        answer("notifications.setKind") { asked ->
            choose(asked.text("kind"), asked.text("channel"), asked.text("isOn") == "true")
            "null"
        }
    }

    /** As another device of the member does it, or the server. */
    fun change(work: (List<Notification>) -> List<Notification>): String {
        val changed = work(notifications.toList())
        notifications.clear()
        notifications += changed
        core.changed()
        return "null"
    }

    fun choose(kind: String, channel: String, isOn: Boolean) {
        on[kind] = if (isOn) on.getValue(kind) + channel else on.getValue(kind) - channel
        core.changed()
    }

    /** So many more that are older than the others, called "Old notification" with a number. */
    fun addOld(count: Int) = change { all -> all + (1..count).map { Notification("old-$it", "Old notification $it", "", "2026-10-01T07:05:00+00:00", isRead = true) } }

    private fun row(notification: Notification) = with(notification) {
        """{"publicId":"$id","title":"$title","body":"${body.replace("\"", "\\\"")}","eventType":"sample","createdAt":"$createdAt","openKind":"$openKind","openId":"$openId","isRead":$isRead}"""
    }

    private fun row(kind: Kind): String {
        val channels = CHANNELS.filterKeys { it in offered && (kind.key != "security" || it != "in_app") }
        val told = channels.map { (channel, label) -> """{"channel":"$channel","label":"$label","isOn":${isOn(kind.key, channel)}}""" }
        return """{"kind":"${kind.key}","title":"${kind.title}","about":"${kind.about}","channels":[${told.joinToString()}]}"""
    }

    private class Kind(val key: String, val title: String, val about: String)

    companion object {
        /** As many as the core reads at a time. */
        const val PART = 50
        const val PUSH_NOTE = "Push notifications come to the browsers in which you turned them on."
        const val NOT_LOADED = "Could not load notifications."
        const val KINDS_NOT_LOADED = "Could not load the kinds of notifications."
        const val NOT_CHANGED = "Could not change this choice. Try again."

        private val CHANNELS = mapOf("in_app" to "In the app", "push" to "Push", "email" to "Email")
        private val KINDS = listOf(
            Kind("podcasts", "New episodes", "Of the podcasts where you turned on “Tell me about new episodes”."),
            Kind("party", "Invitations", "When somebody invites you to a party or lets you in."),
            Kind("background_jobs", "Library scans", "When Bånder has finished reading a library."),
            Kind("security", "Security", "Changes to your password, passkeys and signed-in devices. They always appear in the app."),
        )

        /** What the core says of a list, or of the kinds, that could not be read. */
        fun failed(message: String) = """{"rows":[],"failure":{"message":"$message","code":"server_unreachable"}}"""

        private fun JsonObject.text(name: String) = getValue(name).jsonPrimitive.content
    }
}
