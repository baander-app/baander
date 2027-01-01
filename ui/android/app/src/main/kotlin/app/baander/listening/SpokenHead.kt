package app.baander.listening

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.Shown
import app.baander.core.shown
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.LinkPiece
import app.baander.design.LinkedText
import app.baander.design.ListRow
import app.baander.design.Radius
import app.baander.design.SettingRow
import app.baander.design.Sheet
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.Actions
import app.baander.library.Readable
import app.baander.library.Ways
import app.baander.library.rowPadding
import app.baander.playing.overlapping
import app.baander.start.outdented

/** A page about something [shown] whose head has the way back. Until it is there, a bar has that. */
@Composable
internal fun SpokenPage(shown: Shown, onBack: () -> Unit, content: @Composable (Item) -> Unit) {
    Following(shown)
    Column(Modifier.fillMaxSize()) {
        if (shown.value == null) BackBar(null, onBack)
        Readable(shown) { shown.value?.let { content(it) } }
    }
}

/** Something as wide as the page in a list whose rows have the [rowPadding]. */
@Composable
internal fun Modifier.acrossPage() = outdented(BaanderTheme.pageMargin - Space.Sm)

/**
 * A page whose [head] stays above its [content]. A low window, or a large text in it, would leave that little room. Then
 * only the way back stays, and the head is the first thing in the content.
 */
@Composable
internal fun HeadedPage(
    onBack: () -> Unit,
    head: @Composable (onBack: (() -> Unit)?) -> Unit,
    content: @Composable BoxScope.(first: (@Composable () -> Unit)?) -> Unit,
) = BoxWithConstraints(Modifier.fillMaxSize()) {
    val isRoomy = maxHeight >= 480.dp * LocalDensity.current.fontScale
    Column {
        if (isRoomy) head(onBack) else BackBar(null, onBack)
        Box(Modifier.weight(1f)) { content(if (isRoomy) null else ({ head(null) })) }
    }
}

/** From this width on the head of a page is one line. */
private val HeadWidth = 512.dp

/**
 * The head of a page: the way back, unless that stands above it, a small [cover], the [title] with its [lines], and the
 * buttons. Where the page is narrow, Details and [play] have a line of their own. The cover has a place of this [size][coverSize].
 */
@Composable
internal fun SpokenHead(
    title: String,
    cover: @Composable BoxScope.() -> Unit,
    onBack: (() -> Unit)?,
    onDetails: () -> Unit,
    play: (@Composable (Modifier) -> Unit)? = null,
    coverSize: DpSize = DpSize(40.dp, 40.dp),
    lines: @Composable ColumnScope.() -> Unit,
) = BoxWithConstraints(Modifier.padding(bottom = 8.dp)) {
    val isBeside = !BaanderTheme.hasLargeText && (play == null || maxWidth >= HeadWidth)
    val details = @Composable { Button(stringResource(R.string.menu_details), onDetails) }
    val line = Modifier.padding(end = BaanderTheme.pageMargin - 8.dp)
    Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
        HeadLine(onBack, line) {
            Box(Modifier.size(coverSize).clip(RoundedCornerShape(Radius.Sm)).background(BaanderTheme.colors.muted), content = cover)
            Column(Modifier.weight(1f).padding(horizontal = 8.dp, vertical = 4.dp)) {
                Text(title, TextRole.Subtitle, heading = true)
                lines()
            }
            if (isBeside) {
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    details()
                    play?.invoke(Modifier)
                }
            }
        }
        if (!isBeside) {
            Row(Modifier.fillMaxWidth().padding(horizontal = BaanderTheme.pageMargin), Arrangement.spacedBy(8.dp)) {
                details()
                play?.invoke(Modifier.weight(1f))
            }
        }
    }
}

@Composable
private fun HeadLine(onBack: (() -> Unit)?, modifier: Modifier, content: @Composable RowScope.() -> Unit) {
    if (onBack != null) return BackBar(onBack, modifier, content)
    Row(modifier.fillMaxWidth().padding(start = BaanderTheme.pageMargin, end = 8.dp), Arrangement.spacedBy(4.dp), Alignment.CenterVertically, content)
}

/** Leads from the head of a page to the author or the show. A finger can press it on the lines above and below too. */
@Composable
internal fun HeadLink(name: String, onOpen: () -> Unit) = Button(name, onOpen, Modifier.outdented(20.dp).overlapping(), ButtonKind.Link)

/** The chapter that plays, or the one that the member stopped in, or -1. */
@Composable
internal fun chapterOf(item: Item, ways: Ways): Int = when {
    ways.personal.listening.isOpen(item) && ways.personal.playing.getting == null -> ways.personal.playing.playback.chapterIndex
    item.text("chapterIndex").isEmpty() -> -1
    else -> item.number("chapterIndex").toInt()
}

/** A press on a chapter plays from there. */
internal fun LazyListScope.chapters(item: Item, current: Int, ways: Ways) = items(item.items("chapters"), { it.text("number") }) { chapter ->
    val listening = ways.personal.listening
    val isCurrent = chapter.text("number") == "${current + 1}"
    ListRow(
        chapter.text("name"),
        { listening.playFrom(item, chapter) },
        number = chapter.text("number"),
        time = chapter.text("startText"),
        isPlaying = isCurrent && listening.isOpen(item),
        isSelected = isCurrent,
    )
}

/** A list of chapters opens a little before the [current] one. */
internal fun firstShown(current: Int) = (current - 2).coerceAtLeast(0)

/** What is known of something, over its page: its cover, its name with the [lines], and more. */
@Composable
internal fun SpokenDetails(
    title: String,
    cover: @Composable BoxScope.() -> Unit,
    onClose: () -> Unit,
    lines: @Composable ColumnScope.() -> Unit,
    coverSize: DpSize = DpSize(96.dp, 96.dp),
    content: @Composable ColumnScope.() -> Unit,
) = Sheet(stringResource(R.string.menu_details), onClose) {
    Row(Modifier.padding(horizontal = 12.dp).padding(bottom = 8.dp), Arrangement.spacedBy(16.dp)) {
        Box(Modifier.size(coverSize).clip(RoundedCornerShape(Radius.Md)).background(BaanderTheme.colors.muted), content = cover)
        Column(Modifier.weight(1f)) {
            Text(title, TextRole.Body, weight = 600)
            lines()
        }
    }
    content()
}

/** Leads from the details to the page of a name that they have, such as an author. */
@Composable
internal fun NameRow(name: String, whatItIs: String, onOpen: () -> Unit) = SettingRow(name, onOpen, Modifier.padding(horizontal = 4.dp), subtitle = whatItIs)

/** Marks the [item] as finished or not started, and starts it on another device where there is one. */
@Composable
internal fun MarksAndDevices(item: Item, ways: Ways, onDone: () -> Unit) {
    val listening = ways.personal.listening
    Box(Modifier.padding(horizontal = 4.dp)) {
        Actions {
            for (mark in item.items("marks")) {
                Button(mark.text("label"), {
                    onDone()
                    listening.setFinished(item, mark.isTrue("finished"))
                })
            }
            playElsewhere(ways, item)?.let { entry ->
                Button(entry.label, {
                    onDone()
                    entry.onClick()
                })
            }
        }
    }
}

/** Notes from outside are text and no markup. Only the web addresses in them are links. */
@Composable
internal fun Notes(notes: List<Item>, ways: Ways, modifier: Modifier = Modifier) {
    val browser = LocalUriHandler.current
    val problem = stringResource(R.string.link_no_app)
    val pieces = remember(notes) { notes.map { LinkPiece(it.text("text"), it.text("address").ifEmpty { null }) } }
    val open = { address: String ->
        try {
            browser.openUri(address)
        } catch (_: IllegalArgumentException) {
            ways.personal.news.tell(problem, isError = true)
        }
    }
    LinkedText(pieces, TextRole.Body, open, modifier.widthIn(max = 640.dp))
}
