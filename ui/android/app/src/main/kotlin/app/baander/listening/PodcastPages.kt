package app.baander.listening

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.core.Following
import app.baander.core.FollowingGroups
import app.baander.core.Item
import app.baander.core.Shown
import app.baander.core.WhileSeen
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Card
import app.baander.design.CardLine
import app.baander.design.ErrorState
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.Question
import app.baander.design.RadioRow
import app.baander.design.SectionTitle
import app.baander.design.Shelf
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.design.SwitchRow
import app.baander.design.shelfWidth
import app.baander.library.LongCards
import app.baander.library.LongRows
import app.baander.library.Nothing
import app.baander.library.ProblemOver
import app.baander.library.Quiet
import app.baander.library.Readable
import app.baander.library.Section
import app.baander.library.Ways
import app.baander.library.dotted
import app.baander.library.isWaiting
import app.baander.library.rowPadding
import app.baander.playing.Speeds
import app.baander.playing.rateText
import app.baander.search.wordsAtPauses
import app.baander.start.outdented

/** What somebody can go on with and the shows on a shelf each, and all episodes below them, the newest first. What the [tools] have stands above them. */
@Composable
fun PodcastsHome(ways: Ways, onSection: (Section) -> Unit, tools: PodcastTools) {
    val listening = ways.personal.listening
    val begun = listening.begunEpisodes
    val shows = listening.someShows
    val episodes = listening.newestEpisodes
    Following(begun, shows)
    Readable(begun, shows) {
        val width = Modifier.width(ArtworkShape.Book.shelfWidth)
        val margin = Modifier.padding(horizontal = BaanderTheme.pageMargin)
        val onSubscribe = tools.onSubscribe.takeIf { BaanderTheme.hasLargeText }
        val head = @Composable {
            Column(Modifier.acrossPage().padding(bottom = 8.dp)) {
                tools.lines(margin)
                Column(verticalArrangement = Arrangement.spacedBy(Space.Md)) {
                    if (onSubscribe != null) Box(margin) { PodcastButtons(tools, canSave = false, isBelow = true) }
                    if (begun.rows.isNotEmpty()) {
                        Shelf(stringResource(R.string.shelf_continue_listening)) { items(begun.rows) { BegunCard(it, ways, width) } }
                    }
                    Shelf(stringResource(R.string.section_shows), onOpen = { onSection(Section.AllShows) }) { items(shows.rows) { ShowCard(it, ways, width) } }
                }
            }
            if (episodes.total != 0) SectionTitle(stringResource(R.string.shelf_newest_episodes), Modifier.padding(horizontal = Space.Sm))
        }
        val empty = @Composable {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                tools.lines(margin)
                Nothing(withoutPodcasts(ways), stringResource(R.string.subscribe).takeIf { onSubscribe != null }, onSubscribe ?: {})
            }
        }
        LongRows(episodes, empty, head = head.takeIf { shows.rows.isNotEmpty() }) { _, episode -> EpisodeRow(episode, ways, namesShow = true) }
    }
}

/** What a page without podcasts says. The core knows whether the member may subscribe to one. */
@Composable
private fun withoutPodcasts(ways: Ways): String {
    val subscriptions = ways.personal.listening.subscriptions
    return subscriptions.value?.text("emptyText") ?: if (subscriptions.reading.loading) "" else stringResource(R.string.podcasts_empty)
}

@Composable
private fun ShowCard(show: Item, ways: Ways, modifier: Modifier = Modifier) {
    val lines = listOf(show.text("author"), show.text("episodesText")).filter { it.isNotEmpty() }.map { CardLine(it) }
    Card(show.title, { ways.open(Page.PodcastShow(show.id)) }, modifier, shape = ArtworkShape.Book, lines = lines) {
        SpokenCover(show.text("coverUrl"), show.title, Lucide.Podcast)
    }
}

/** A show that was found by its name. */
@Composable
fun ShowRow(show: Item, ways: Ways) =
    ListRow(show.title, { ways.open(Page.PodcastShow(show.id)) }, subtitle = dotted(show.text("author"), show.text("episodesText")), shape = ArtworkShape.Book) {
        SpokenCover(show.text("coverUrl"), show.title, Lucide.Podcast)
    }

@Composable
fun AllShows(ways: Ways, tools: PodcastTools) {
    val shows = ways.personal.listening.shows
    Browsing(shows)
    val nothing = if (shows.words.isEmpty()) withoutPodcasts(ways) else stringResource(R.string.podcasts_not_found)
    LongCards(shows.list, ArtworkShape.Book, { Nothing(nothing) }, head = {
        Column {
            tools.lines(Modifier)
            BrowseHead(shows, stringResource(R.string.podcasts_hint)) { PodcastButtons(tools, canSave = true, isBelow = true) }
        }
    }) { ShowCard(it, ways) }
}

/** A show with its episodes under their seasons, in the order that the member has chosen for it. */
@Composable
fun PodcastShowPage(model: ShowModel, ways: Ways, onBack: () -> Unit) {
    LaunchedEffect(model.hasEnded) { if (model.hasEnded) onBack() }
    SpokenPage(model.show, onBack) { ShowOf(it, model, ways, onBack) }
    val question = model.question ?: return
    Question(question.text("question"), question.text("text"), question.text("confirmText"), model::end, question.text("cancelText"), model::keep)
}

@Composable
private fun ShowOf(show: Item, model: ShowModel, ways: Ways, onBack: () -> Unit) {
    var isOpen by rememberSaveable { mutableStateOf(false) }
    val field = rememberTextFieldState(model.words)
    // What was typed before Android has ended the app holds from the first moment on.
    remember(model) { model.apply { find(field.text.trim().toString()) } }
    WhileSeen(model) { field.wordsAtPauses().collect(model::find) }
    val episodes = model.episodes
    val state = rememberLazyListState()
    FollowingGroups(episodes, state)
    Following(model.defaultSpeed)
    // The question before the end names the library of the show.
    if (show.isTrue("mayEnd")) Following(ways.personal.listening.subscriptions)
    HeadedPage(onBack, { back ->
        SpokenHead(show.title, { SpokenCover(show.text("coverUrl"), show.title, Lucide.Podcast) }, back, { isOpen = true }) {
            Quiet(show.text("author"))
            Quiet(show.text("episodesText"))
            Quiet(show.text("unansweredText"))
        }
    }) { first ->
        if (isWaiting(episodes.isLoading) { state.firstVisibleItemIndex > 0 }) {
            return@HeadedPage Skeleton(Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp))
        }
        LazyColumn(Modifier.fillMaxSize(), state, rowPadding) {
            item("head") {
                Column(Modifier.acrossPage()) {
                    first?.invoke()
                    Column(Modifier.padding(horizontal = BaanderTheme.pageMargin), Arrangement.spacedBy(4.dp)) {
                        FieldAndButtons({ WordsOf(field, stringResource(R.string.episodes_hint), it) }) {
                            OrderOfShow(model, show)
                            SpeedOfShow(model, ways)
                        }
                        MessagesOfShow(model)
                    }
                }
            }
            val failure = episodes.failure
            when {
                failure != null -> item("failure") {
                    ErrorState(failure.message, stringResource(R.string.try_again), episodes::retry, Modifier.padding(vertical = Space.Xl))
                }
                episodes.isLoading -> item("loading") { Skeleton() }
                episodes.count == 0 -> item("nothing") {
                    Box(Modifier.acrossPage()) { Nothing(stringResource(if (model.words.isEmpty()) R.string.episodes_empty else R.string.episodes_not_found)) }
                }
            }
            for (season in episodes.groups) {
                val label = season.text("label")
                if (label.isNotEmpty()) item { SectionTitle(label, Modifier.padding(start = Space.Sm, top = 8.dp)) }
                items(episodes.membersOf(season)) { EpisodeRow(it, ways, namesShow = false) }
            }
            items(episodes.awaited) { Skeleton() }
        }
        ProblemOver(episodes.problem.takeIf { episodes.failure == null }, episodes::retry)
    }
    if (isOpen) ShowDetails(show, model, ways) { isOpen = false }
}

@Composable
private fun OrderOfShow(model: ShowModel, show: Item) {
    val isOldestFirst = show.item("choice")?.isTrue("oldestFirst") == true
    val titles = listOf(false to R.string.order_newest_first, true to R.string.order_oldest_first)
    ChoiceButton(Lucide.ArrowUpDown, stringResource(titles.first { it.first == isOldestFirst }.second), stringResource(R.string.order)) { onDone ->
        for ((oldestFirst, title) in titles) {
            RadioRow(stringResource(title), oldestFirst == isOldestFirst, {
                onDone()
                model.setOrder(oldestFirst)
            })
        }
    }
}

/** The speed of all episodes of the show: one of its own, or the member's default one. */
@Composable
private fun ColumnScope.SpeedsOfShow(model: ShowModel, speed: Double, own: Boolean, default: Double, ways: Ways, onDone: () -> Unit) {
    Speeds(ways.personal.playing.spoken.copy(rate = speed), model::setSpeed)
    if (own) {
        Button(stringResource(R.string.speed_default, rateText(default)), {
            onDone()
            model.setSpeed(null)
        }, kind = ButtonKind.Link)
    }
}

@Composable
private fun SpeedOfShow(model: ShowModel, ways: Ways) {
    val default = model.defaultSpeed.value?.number("speed")?.takeIf { it > 0 } ?: 1.0
    val own = model.speed
    val speed = own ?: default
    ChoiceButton(Lucide.Gauge, stringResource(R.string.speed_of, rateText(speed)), stringResource(R.string.speed_of_show)) { onDone ->
        SpeedsOfShow(model, speed, own != null, default, ways, onDone)
    }
}

/**
 * The switch stays near its words in a wide window: it ends where the field above it can end, or with the page where that is
 * little wider.
 */
@Composable
private fun MessagesOfShow(model: ShowModel) = BoxWithConstraints(Modifier.outdented()) {
    val fieldWidth = FieldWidth + Space.Sm * 2
    SwitchRow(
        stringResource(R.string.show_messages),
        model.hasMessages,
        model::setMessages,
        Modifier.widthIn(max = if (maxWidth < fieldWidth * 1.25f) maxWidth else fieldWidth),
        subtitle = stringResource(R.string.show_messages_where),
    )
}

/** Who may end the subscription has the way to do so below the notes. */
@Composable
private fun ShowDetails(show: Item, model: ShowModel, ways: Ways, onClose: () -> Unit) =
    SpokenDetails(show.title, { SpokenCover(show.text("coverUrl"), show.title, Lucide.Podcast) }, onClose, {
        Quiet(show.text("author"))
        Quiet(show.text("episodesText"))
        Quiet(show.text("unansweredText"))
    }) {
        Notes(show.items("notes"), ways, Modifier.padding(horizontal = 12.dp, vertical = 8.dp))
        if (show.isTrue("mayEnd")) {
            Button(stringResource(R.string.subscription_end), {
                onClose()
                model.askToEnd(ways.personal.listening.subscriptions.value?.items("libraries").orEmpty())
            }, Modifier.padding(start = 12.dp, top = 8.dp, bottom = 8.dp))
        }
    }

/** The line along the lower edge of a [list] tells that more of it lies below. */
@Composable
internal fun Modifier.lineWhileMore(list: LazyListState): Modifier {
    val color = BaanderTheme.colors.border
    return drawWithContent {
        drawContent()
        if (list.canScrollForward) drawRect(color, Offset(0f, size.height - 1.dp.toPx()), Size(size.width, 1.dp.toPx()))
    }
}

/** From this width on the chapters and the notes stand beside each other. */
private val BesideWidth = 768.dp

/** An episode with its chapters and its notes. */
@Composable
fun PodcastEpisodePage(shown: Shown, ways: Ways, onBack: () -> Unit) = SpokenPage(shown, onBack) { episode ->
    var isOpen by rememberSaveable { mutableStateOf(false) }
    val hasChapters = episode.items("chapters").isNotEmpty()
    val current = chapterOf(episode, ways)
    val margin = BaanderTheme.pageMargin
    val chapters = @Composable { modifier: Modifier ->
        Column(modifier) {
            SectionTitle(stringResource(R.string.chapters), Modifier.padding(horizontal = margin))
            val list = rememberLazyListState(firstShown(current))
            LazyColumn(Modifier.fillMaxWidth().lineWhileMore(list), list, rowPadding) { chapters(episode, current, ways) }
        }
    }
    val notes = @Composable { modifier: Modifier ->
        Column(modifier.padding(start = margin, end = margin, bottom = Space.Xl)) {
            SectionTitle(stringResource(R.string.notes))
            val written = episode.items("notes")
            if (written.isEmpty()) Quiet(stringResource(R.string.notes_empty)) else Notes(written, ways)
        }
    }
    HeadedPage(onBack, { back ->
        SpokenHead(episode.title, { CoverOf(episode) }, back, { isOpen = true }, { PlayOrPause(episode, ways, it) }) {
            HeadLink(episode.show.title) { ways.open(Page.PodcastShow(episode.show.id)) }
            FlowRow(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                Quiet(episode.text("dateText"))
                Progress(episode)
            }
        }
    }) { first ->
        BoxWithConstraints(Modifier.fillMaxSize()) {
            // The notes begin in sight below a long list of chapters.
            val most = maxHeight / 2
            if (first == null && hasChapters && maxWidth >= BesideWidth) {
                Row {
                    chapters(Modifier.weight(1f))
                    notes(Modifier.weight(1f).verticalScroll(rememberScrollState()))
                }
            } else {
                Column(Modifier.verticalScroll(rememberScrollState())) {
                    first?.invoke()
                    if (hasChapters) chapters(Modifier.heightIn(max = most))
                    notes(Modifier)
                }
            }
        }
    }
    if (isOpen) EpisodeDetails(episode, ways) { isOpen = false }
}

@Composable
private fun EpisodeDetails(episode: Item, ways: Ways, onClose: () -> Unit) = SpokenDetails(episode.title, { CoverOf(episode) }, onClose, {
    Quiet(episode.text("factsText"))
    if (episode.isTrue("isFinished")) Progress(episode)
}) {
    NameRow(episode.show.title, stringResource(R.string.podcast)) {
        onClose()
        ways.open(Page.PodcastShow(episode.show.id))
    }
    MarksAndDevices(episode, ways, onClose)
}
