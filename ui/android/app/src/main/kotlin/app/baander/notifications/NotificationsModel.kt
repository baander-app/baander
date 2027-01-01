package app.baander.notifications

import app.baander.core.Choice
import app.baander.core.ClientCore
import app.baander.core.GrowingList
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.Reading
import app.baander.core.failing
import app.baander.core.perform
import app.baander.core.shown
import app.baander.core.watch
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.filter
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn

/** The notifications that the server has for a member, and which kinds of them come, and how. The list is read when its page opens, and stays for the way back. */
class NotificationsModel(private val core: ClientCore, private val news: News, scope: CoroutineScope) {
    /** How many are unread, in the whole list. Null until the server has said it. */
    val unread: StateFlow<Int?> = core.watch<Reading>("notifications.unreadCount")
        .failing { Reading(failure = it) }
        .filter { it.isAnswered }
        .map<Reading, Int?> { it.value?.number("count")?.toInt() }
        .stateIn(scope, SharingStarted.WhileSubscribed(5000), null)

    val list by lazy { GrowingList(core.watch("notifications.list")) }

    fun markRead(notification: Item) {
        if (notification.isUnread) news.work { core.perform("notifications.markRead", "publicId" to notification.id) }
    }

    fun markAllRead() = news.work { core.perform("notifications.markAllRead") }
    fun delete(notification: Item) = news.work { core.perform("notifications.delete", "publicId" to notification.id) }

    /** The kinds of notifications with the channels that the server offers for each. */
    val kinds by lazy { core.shown("notifications.kinds") }
    private val choices = mutableMapOf<Pair<String, String>, Choice<Boolean>>()

    /** Whether notifications of this [kind] come by this [channel]. */
    fun choice(kind: String, channel: String): Choice<Boolean> = choices.getOrPut(kind to channel) {
        Choice(news, kinds, { isOn(it, kind, channel) }) { core.perform("notifications.setKind", "kind" to kind, "channel" to channel, "isOn" to it) }
    }

    private fun isOn(reading: Reading, kind: String, channel: String) =
        reading.rows.firstOrNull { it.text("kind") == kind }?.items("channels")?.firstOrNull { it.text("channel") == channel }?.isTrue("isOn") == true
}

internal val Item.isUnread get() = !isTrue("isRead")
