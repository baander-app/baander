package app.baander.notifications

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusDirection
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import app.baander.Page
import app.baander.R
import app.baander.core.FollowingParts
import app.baander.core.Item
import app.baander.core.dayAndTime
import app.baander.core.instantOf
import app.baander.design.BackBar
import app.baander.design.Button
import app.baander.design.EmptyState
import app.baander.design.ErrorState
import app.baander.design.HandsFocusOn
import app.baander.design.MenuItem
import app.baander.design.NotificationRow
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.library.ProblemOver
import app.baander.library.Ways
import app.baander.library.isWaiting
import app.baander.library.rowPadding

/** Lines of text grow no longer here than in the settings. */
internal val NotificationWidth = 720.dp

/** How many notifications are unread, in words, or null without any. */
@Composable
fun unreadText(count: Int?): String? = if (count == null || count == 0) null else stringResource(R.string.notifications_unread, count)

/** The notifications to a member, the newest first. */
@Composable
fun NotificationsPage(ways: Ways, onBack: () -> Unit) {
    val notifications = ways.personal.notifications
    val list = notifications.list
    val state = rememberLazyListState()
    FollowingParts(list, state)
    val kept = remember(state) { state.firstVisibleItemIndex }
    val isOnTheWay = list.isLoading || list.awaited > 0 && list.problem == null && list.count <= kept
    Column(Modifier.fillMaxSize()) {
        BackBar(stringResource(R.string.notifications), onBack)
        Box(Modifier.weight(1f)) {
            if (isWaiting(isOnTheWay) { kept > 0 }) return@Box Skeleton(Modifier.padding(rowPadding).widthIn(max = NotificationWidth))
            LazyColumn(Modifier.fillMaxSize(), state, rowPadding) {
                item("head") { NotificationButtons(notifications) { ways.open(Page.NotificationKinds) } }
                val failure = list.failure
                when {
                    failure != null -> item("failure") {
                        ErrorState(failure.message, stringResource(R.string.try_again), list::retry, Modifier.fillMaxWidth().padding(vertical = Space.Xl))
                    }
                    list.isLoading -> item("loading") { Skeleton(Modifier.widthIn(max = NotificationWidth)) }
                    list.count == 0 -> item("nothing") { EmptyState(stringResource(R.string.notifications_empty), Modifier.padding(horizontal = Space.Sm, vertical = Space.Md)) }
                }
                itemsIndexed(list.rows, { _, notification -> notification.id }) { index, notification ->
                    Notification(notification, notifications, ways, isLast = index == list.rows.lastIndex)
                }
                items(list.awaited) { Skeleton(Modifier.widthIn(max = NotificationWidth)) }
            }
            ProblemOver(list.problem.takeIf { list.failure == null }, list::retry)
        }
    }
}

@Composable
private fun NotificationButtons(notifications: NotificationsModel, onChoose: () -> Unit) {
    val unread by notifications.unread.collectAsStateWithLifecycle()
    val hasUnread = unread?.let { it > 0 } ?: notifications.list.rows.any(Item::isUnread)
    FlowRow(Modifier.padding(start = Space.Sm, end = Space.Sm, bottom = 8.dp), Arrangement.spacedBy(8.dp), Arrangement.spacedBy(8.dp)) {
        // The first one stays where it is when the second goes.
        Button(stringResource(R.string.notifications_choose), onChoose)
        HandsFocusOn(hasUnread) { Button(stringResource(R.string.notifications_mark_all), { notifications.markAllRead() }, it) }
    }
}

/** What a notification leads to. This app has no page for a party, and the other notifications have said everything. */
private val Item.subject: Page?
    get() = when (text("openKind")) {
        "podcastShow" -> Page.PodcastShow(text("openId"))
        "podcastEpisode" -> Page.PodcastEpisode(text("openId"))
        else -> null
    }

@Composable
private fun Notification(notification: Item, notifications: NotificationsModel, ways: Ways, isLast: Boolean) {
    val focus = LocalFocusManager.current
    val input = LocalInputModeManager.current
    val context = LocalContext.current
    val createdAt = notification.text("createdAt")
    val time = remember(createdAt, context) { instantOf(createdAt)?.let { dayAndTime(it, context) }.orEmpty() }
    NotificationRow(
        notification.title.ifEmpty { notification.text("eventType") },
        notification.text("body"),
        time,
        notification.isUnread,
        {
            notifications.markRead(notification)
            notification.subject?.let(ways.open)
        },
        Modifier.widthIn(max = NotificationWidth),
        hint = if (notification.text("openKind") == "party") stringResource(R.string.notification_party) else "",
        menu = {
            listOfNotNull(
                if (notification.isUnread) MenuItem(stringResource(R.string.notification_mark_read)) { notifications.markRead(notification) } else null,
                MenuItem(stringResource(R.string.notification_delete), isDestructive = true) {
                    // The focus of a keyboard would go with the row.
                    if (input.inputMode == InputMode.Keyboard) focus.moveFocus(if (isLast) FocusDirection.Previous else FocusDirection.Next)
                    notifications.delete(notification)
                },
            )
        },
    )
}
