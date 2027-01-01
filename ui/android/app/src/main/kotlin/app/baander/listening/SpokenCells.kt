package app.baander.listening

import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.items
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.core.Item
import app.baander.core.parametersOf
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Card
import app.baander.design.CardLine
import app.baander.design.Icon
import app.baander.design.IconButton
import app.baander.design.IconMark
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.MenuItem
import app.baander.library.Cover
import app.baander.library.Quiet
import app.baander.library.Ways
import app.baander.library.dotted
import app.baander.library.playOn

/** All of a cover, which can be as tall as that of a printed book. Without one the kind has its [icon]. */
@Composable
fun BoxScope.SpokenCover(address: String, name: String, icon: Lucide) =
    if (address.isEmpty()) IconMark(icon) else Cover(address, name, whole = true)

@Composable
internal fun BoxScope.CoverOf(item: Item) = SpokenCover(item.text("coverUrl"), item.title, if (item.isEpisode) Lucide.Podcast else Lucide.BookHeadphones)

/** The page of a book or an episode. */
private val Item.page get() = if (isEpisode) Page.PodcastEpisode(id) else Page.Audiobook(id)

/** A book or an episode with this [line] below its name, and with what is left of it. */
@Composable
internal fun SpokenCard(item: Item, line: String, ways: Ways, modifier: Modifier = Modifier, onClick: () -> Unit = { ways.open(item.page) }) = Card(
    item.title,
    onClick,
    modifier,
    shape = ArtworkShape.Book,
    menu = { spokenMenu(ways, item) },
    lines = listOf(CardLine(line), CardLine(item.text("progressText"), isDone = item.isTrue("isFinished"))).filter { it.text.isNotEmpty() },
) { CoverOf(item) }

/** A press on what somebody has begun goes on with it. What plays already has its page to show. */
@Composable
internal fun BegunCard(item: Item, ways: Ways, modifier: Modifier) {
    val listening = ways.personal.listening
    val line = if (item.isEpisode) item.show.title else item.text("authorsText")
    SpokenCard(item, line, ways, modifier) { if (listening.isPlaying(item)) ways.open(item.page) else listening.playOrPause(item) }
}

/** An episode among others, with the name of its show where those of several stand together. Its Play button is a control of its own. */
@Composable
fun EpisodeRow(episode: Item, ways: Ways, namesShow: Boolean) {
    val listening = ways.personal.listening
    val show = episode.show.title.takeIf { namesShow }
    val line = if (namesShow) episode.text("showLineText") else episode.text("lineText")
    val progress = episode.text("progressText")
    // A large text leaves no room beside the title, so what is left goes first on the line below it.
    val isBeside = !BaanderTheme.hasLargeText
    ListRow(
        episode.title,
        { ways.open(episode.page) },
        subtitle = if (isBeside) show ?: line else dotted(progress, line),
        // The date after the name of a show stays when that is cut.
        subtitleEnd = show?.takeIf { isBeside }?.let { line.removePrefix(it) },
        isPlaying = listening.isOpen(episode),
        menu = { spokenMenu(ways, episode) },
        shape = ArtworkShape.Book,
        start = { PlayInRow(episode, ways) },
        end = { if (isBeside) Progress(episode) },
        artwork = if (namesShow) ({ CoverOf(episode) }) else null,
    )
}

@Composable
private fun PlayInRow(item: Item, ways: Ways) {
    val listening = ways.personal.listening
    val isPlaying = listening.isPlaying(item)
    val label = when {
        isPlaying -> R.string.pause_named
        item.isTrue("isStarted") -> R.string.continue_named
        else -> R.string.play_named
    }
    IconButton(if (isPlaying) Lucide.Pause else Lucide.Play, stringResource(label, item.title), { listening.playOrPause(item) }, solid = true)
}

/** What is left, the length where somebody knows it, or that it is finished, which a check mark says too. */
@Composable
internal fun Progress(item: Item) = Row(verticalAlignment = Alignment.CenterVertically) {
    if (item.isTrue("isFinished")) Icon(Lucide.Check, Modifier.padding(end = 4.dp), size = 14.dp, color = BaanderTheme.colors.mutedForeground)
    Quiet(item.text("progressText"))
}

@Composable
internal fun spokenMenu(ways: Ways, item: Item): List<MenuItem> {
    val listening = ways.personal.listening
    val isPlaying = listening.isPlaying(item)
    return listOfNotNull(
        MenuItem(playTextOf(item, isPlaying), if (isPlaying) Lucide.Pause else Lucide.Play) { listening.playOrPause(item) },
        playElsewhere(ways, item),
        *item.items("marks").map { mark -> MenuItem(mark.text("label")) { listening.setFinished(item, mark.isTrue("finished")) } }.toTypedArray(),
        ways.entry(R.string.menu_details, item.page),
        if (item.isEpisode) ways.entry(R.string.menu_podcast, Page.PodcastShow(item.show.id)) else null,
    )
}

/** Starts it on another device, where there is one for it. A TV plays no books. */
@Composable
internal fun playElsewhere(ways: Ways, item: Item) = playOn(ways, item.title, "spoken") { parametersOf("item" to item.id) }

@Composable
private fun playTextOf(item: Item, isPlaying: Boolean) = if (isPlaying) stringResource(R.string.pause) else item.text("playText")

@Composable
internal fun PlayOrPause(item: Item, ways: Ways, modifier: Modifier = Modifier) {
    val listening = ways.personal.listening
    val isPlaying = listening.isPlaying(item)
    Button(playTextOf(item, isPlaying), { listening.playOrPause(item) }, modifier, ButtonKind.Primary, if (isPlaying) Lucide.Pause else Lucide.Play)
}

