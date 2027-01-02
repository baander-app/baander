package app.baander.reading

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.text.input.clearText
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.books.BegunBookCard
import app.baander.books.BookCard
import app.baander.core.FollowingParts
import app.baander.core.Item
import app.baander.core.Shown
import app.baander.core.WhileSeen
import app.baander.core.instantOf
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Card
import app.baander.design.CardGrid
import app.baander.design.CardLine
import app.baander.design.CardSkeleton
import app.baander.design.ErrorState
import app.baander.design.Icon
import app.baander.design.IconButton
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.MenuItem
import app.baander.design.Question
import app.baander.design.RadioRow
import app.baander.design.SectionTitle
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.ToggleButton
import app.baander.design.shelfWidth
import app.baander.library.Actions
import app.baander.library.Cover
import app.baander.library.DetailPage
import app.baander.library.Hero
import app.baander.library.LongCards
import app.baander.library.Nothing
import app.baander.library.ProblemOver
import app.baander.library.Quiet
import app.baander.library.Section
import app.baander.library.StartPage
import app.baander.library.Ways
import app.baander.library.dotted
import app.baander.library.isWaiting
import app.baander.library.rowPadding
import app.baander.library.shelf
import app.baander.library.wide
import app.baander.listening.ChoiceButton
import app.baander.listening.Order
import app.baander.start.outdented
import java.time.Instant

/**
 * The issues and books that somebody has begun, the books that came last, and the titles. The words of the field lead to the
 * pages that have them.
 */
@Composable
fun ReadingHome(ways: Ways, onSection: (Section) -> Unit) {
    val reading = ways.personal.reading
    val books = ways.personal.books
    val library = ways.personal.library
    val ofIssues = if (library.hasIssues) listOf(reading.begun, reading.somePublications) else emptyList()
    val ofBooks = if (library.hasBooks) listOf(books.begun, books.newest) else emptyList()
    val field = rememberTextFieldState()
    Column(Modifier.fillMaxSize()) {
        WordsField(field, { words ->
            if (words.isNotEmpty()) {
                field.clearText()
                ways.open(Page.PageSearch(words, inBooks = !library.hasIssues))
            }
        }, wordsPlace)
        StartPage(ofIssues + ofBooks) {
            val issues = if (library.hasIssues) reading.begun.rows else emptyList()
            val begun = if (library.hasBooks) (issues + books.begun.rows).sortedByDescending(Item::readAt) else issues
            shelf({ stringResource(R.string.shelf_continue_reading) }, "begun", begun) {
                if (it.item("publication") != null) BegunIssueCard(it, ways) else BegunBookCard(it, ways, Modifier.width(ArtworkShape.FrontPage.shelfWidth))
            }
            if (library.hasBooks) {
                val onNewest = {
                    books.all.showAllBy(Order.Newest)
                    onSection(Section.Books)
                }
                shelf({ stringResource(R.string.shelf_new_books) }, "books", books.newest.rows, onNewest) {
                    BookCard(it, ways, Modifier.width(ArtworkShape.FrontPage.shelfWidth))
                }
            }
            if (library.hasIssues) shelf({ stringResource(R.string.shelf_titles) }, "titles", reading.somePublications.rows, { onSection(Section.AllTitles) }) {
                PublicationCard(it, ways, Modifier.width(ArtworkShape.FrontPage.shelfWidth))
            }
        }
    }
}

/** When somebody last stood somewhere in it. */
private fun Item.readAt(): Instant? = instantOf(item("reading")?.text("updatedAt").orEmpty())

@Composable
fun TitlesSection(ways: Ways) =
    LongCards(ways.personal.reading.titles, ArtworkShape.FrontPage, { Nothing(stringResource(R.string.titles_empty)) }) { PublicationCard(it, ways) }

/** The front page of an issue, all of it, because a masthead runs to the edge of its page. */
@Composable
private fun CardOfIssue(
    issue: Item,
    name: String,
    lines: List<CardLine>,
    ways: Ways,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    nameLines: Int = 1,
    menu: @Composable () -> List<MenuItem> = { issueMenu(ways, issue) },
) = Card(
    name,
    onClick,
    modifier,
    shape = ArtworkShape.FrontPage,
    menu = menu,
    lines = lines,
    titleLines = nameLines,
) { Cover(issue.text("coverUrl"), issue.publication.title, whole = true) }

/** A comic without a number has the name of its story, which can be long. */
private const val STORY_LINES = 2
private val Item.isCalledByStory get() = item("designation")?.text("name") == text("name")

/** What there is of these texts as lines of a card, and that something [isRead]. The first can be an issue that is [called by its story][isStory]. */
@Composable
private fun linesOf(vararg texts: String, isRead: Boolean, isStory: Boolean = false): List<CardLine> {
    val lines = texts.filter { it.isNotEmpty() }.mapIndexed { index, text -> CardLine(text, lines = if (isStory && index == 0) STORY_LINES else 1) }
    return if (isRead) lines + CardLine(stringResource(R.string.read_mark), isDone = true) else lines
}

/** A press on an issue that somebody has begun goes on with it. */
@Composable
private fun BegunIssueCard(issue: Item, ways: Ways) = CardOfIssue(
    issue,
    issue.publication.title,
    linesOf(issue.text("issueLine"), issue.text("progressText"), isRead = false, isStory = issue.isCalledByStory),
    ways,
    { ways.open(Page.Reader(issue.id)) },
    Modifier.width(ArtworkShape.FrontPage.shelfWidth),
)

/** An issue among the others of its title. */
@Composable
private fun IssueCard(issue: Item, ways: Ways) = CardOfIssue(
    issue,
    issue.text("name"),
    linesOf(issue.text("caption"), issue.text("problemText"), issue.text("progressText"), isRead = issue.isTrue("isRead")),
    ways,
    { ways.open(Page.Issue(issue.id)) },
    // The year would be the part that an ellipsis cuts off.
    nameLines = if (issue.isCalledByStory) STORY_LINES else Int.MAX_VALUE,
)

/** A title with the front page of its newest issue. One that has a single issue stands for that. */
@Composable
private fun PublicationCard(publication: Item, ways: Ways, modifier: Modifier = Modifier) {
    val name = publication.title
    val newest = publication.item("latestIssue")
    val only = publication.text("opensIssueId")
    val isStory = newest?.isCalledByStory == true
    val lines = linesOf(publication.text("newestLine"), publication.text("unreadText"), isRead = publication.isTrue("isRead"), isStory = isStory)
    val menu = @Composable { publicationMenu(ways, publication) }
    if (newest != null && only.isNotEmpty()) return CardOfIssue(newest, name, lines, ways, { ways.open(Page.Issue(only)) }, modifier, menu = menu)
    Card(name, { ways.open(Page.Publication(publication.id)) }, modifier, shape = ArtworkShape.FrontPage, menu = menu, lines = lines) {
        Cover(newest?.text("coverUrl").orEmpty(), name, whole = true)
    }
}

/** A title that was found by its name. */
@Composable
fun PublicationRow(publication: Item, ways: Ways) {
    val name = publication.title
    val newest = publication.item("latestIssue")
    val only = publication.text("opensIssueId")
    ListRow(
        name,
        { ways.open(if (only.isEmpty()) Page.Publication(publication.id) else Page.Issue(only)) },
        subtitle = dotted(publication.text("newestLine"), publication.text("unreadText")),
        menu = { publicationMenu(ways, publication) },
        shape = ArtworkShape.FrontPage,
    ) { Cover(newest?.text("coverUrl").orEmpty(), name, whole = true) }
}

/** An issue among those of other titles. */
@Composable
fun IssueRow(issue: Item, ways: Ways) = ListRow(
    issue.publication.title,
    { ways.open(Page.Issue(issue.id)) },
    subtitle = issue.text("designationLine"),
    menu = { issueMenu(ways, issue) },
    shape = ArtworkShape.FrontPage,
) { Cover(issue.text("coverUrl"), issue.publication.title, whole = true) }

@Composable
fun issueMenu(ways: Ways, issue: Item): List<MenuItem> =
    listOf(MenuItem(issue.text("openText")) { ways.open(Page.Reader(issue.id)) }) +
        issue.items("readMarks").map { mark -> MenuItem(mark.text("label")) { ways.personal.reading.setRead(issue.id, mark.isTrue("read")) } } +
        listOfNotNull(
            ways.entry(R.string.menu_details, Page.Issue(issue.id)),
            ways.entry(R.string.menu_all_issues, Page.Publication(issue.publication.id)),
        )

/** What can be done with a title. One that has a single issue stands for that, and has its menu too. */
@Composable
private fun publicationMenu(ways: Ways, publication: Item): List<MenuItem> {
    val only = publication.item("latestIssue")?.takeIf { publication.text("opensIssueId").isNotEmpty() }
    val isFavorite = publication.isTrue("favorite")
    val favorite = MenuItem(stringResource(if (isFavorite) R.string.menu_remove_favorite else R.string.menu_add_favorite), Lucide.Star) {
        ways.music.setFavorite("publication", publication.id, !isFavorite)
    }
    if (only != null) return issueMenu(ways, only) + favorite
    val readAll = publication.item("readAll")?.let { MenuItem(it.text("label"), Lucide.Check) { ways.personal.reading.finishing = publication } }
    return listOfNotNull(favorite, readAll)
}

/** Asks before all issues of a title count as read, because that takes the member's places in them. */
@Composable
fun MarkAllReadQuestion(reading: ReadingModel) {
    val publication = reading.finishing ?: return
    val asked = publication.item("readAll") ?: return
    val done = { reading.finishing = null }
    Question(asked.text("title"), asked.text("message"), asked.text("confirm"), {
        done()
        reading.markAllRead(publication)
    }, stringResource(R.string.cancel), done)
}

/** The order of the issues, for all titles of this kind, which of them are there, for every title, and the way to have read them all. */
@Composable
private fun IssueChoices(model: PublicationModel, publication: Item, ways: Ways) {
    val view = model.view
    FlowRow(Modifier.padding(top = 8.dp), Arrangement.spacedBy(8.dp), Arrangement.spacedBy(8.dp)) {
        val order = view.orderChoices.firstOrNull { it.value == view.order }?.label.orEmpty()
        ChoiceButton(Lucide.ArrowUpDown, order, stringResource(R.string.order)) { onDone ->
            for ((value, label) in view.orderChoices) {
                RadioRow(label, value == view.order, {
                    onDone()
                    model.sortBy(publication.text("kind"), value)
                })
            }
        }
        ToggleButton(view.unreadLabel, view.unread, { model.showUnreadOnly(!view.unread) })
        publication.item("readAll")?.let { Button(it.text("label"), { ways.personal.reading.finishing = publication }) }
    }
}

/** A magazine, a newspaper or a comic with its issues by year. */
@Composable
fun PublicationPage(model: PublicationModel, ways: Ways, onBack: () -> Unit) = DetailPage(model.publication, onBack) { publication ->
    val kind = publication.text("kind")
    WhileSeen(model to kind) { model.followView(kind) }
    val started = publication.number("startedCount").toInt()
    WhileSeen(model to started) { model.followBegun(started) }
    val years = model.years
    val state = rememberLazyGridState()
    if (years != null) FollowingParts(years, state)
    if (isWaiting(years == null || years.isLoading) { state.firstVisibleItemIndex > 0 } || years == null) {
        return@DetailPage Skeleton(Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp))
    }
    Box(Modifier.fillMaxSize()) {
        CardGrid(ArtworkShape.FrontPage, Modifier.fillMaxSize(), state) {
            wide {
                Column(Modifier.padding(top = 8.dp)) {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text(publication.title, TextRole.TitleLg, Modifier.weight(1f), heading = true)
                        val isFavorite = publication.isTrue("favorite")
                        val onFavorite = { ways.music.setFavorite("publication", publication.id, !isFavorite) }
                        IconButton(Lucide.Star, stringResource(R.string.favorite), { onFavorite() }, on = isFavorite, solid = isFavorite)
                    }
                    Quiet(publication.text("countsText"))
                    val begun = model.begun
                    val place = Modifier.padding(top = 12.dp)
                    if (begun != null) Button(begun.text("text"), { ways.open(Page.Reader(begun.text("issueId"))) }, place, ButtonKind.Primary)
                    else if (started > 0 && model.awaitsBegun) Spacer(place.height(48.dp))
                    IssueChoices(model, publication, ways)
                }
            }
            val failure = years.failure
            when {
                failure != null -> wide { ErrorState(failure.message, stringResource(R.string.try_again), years::retry, Modifier.padding(vertical = Space.Xl)) }
                years.isLoading -> item { CardSkeleton(shape = ArtworkShape.FrontPage) }
                years.count == 0 -> wide {
                    val message = years.shown.value?.text("message").orEmpty()
                    val showAll = stringResource(R.string.issues_show_all).takeIf { model.view.unread }
                    // It has a margin of its own.
                    Box(Modifier.outdented(BaanderTheme.pageMargin)) { Nothing(message, showAll) { model.showUnreadOnly(false) } }
                }
            }
            for (year in years.groups) {
                val label = year.text("label")
                if (label.isNotEmpty()) wide { SectionTitle(label) }
                val issues = years.membersOf(year)
                items(issues.size) { IssueCard(issues[it], ways) }
            }
            items(years.awaited) { CardSkeleton(shape = ArtworkShape.FrontPage) }
        }
        ProblemOver(years.problem.takeIf { years.failure == null }, years::retry)
    }
}

/** An issue: what is known of it, and what somebody can do with it. */
@Composable
fun IssuePage(shown: Shown, ways: Ways, onBack: () -> Unit) = DetailPage(shown, onBack) { issue ->
    val title = issue.publication
    LazyColumn(Modifier.fillMaxSize(), contentPadding = rowPadding) {
        item("head") {
            Hero(title, issue.text("coverUrl"), { issueMenu(ways, issue) }, ArtworkShape.FrontPage) {
                val line = issue.text("issueLine")
                if (line.isNotEmpty()) Text(line, TextRole.Subtitle)
                Quiet(issue.text("factsLine"))
                Quiet(issue.text("problemText"))
                if (issue.isTrue("isRead")) ReadMark()
            }
            Actions {
                Button(issue.text("openText"), { ways.open(Page.Reader(issue.id)) }, kind = ButtonKind.Primary)
                for (mark in issue.items("readMarks")) {
                    Button(mark.text("label"), { ways.personal.reading.setRead(issue.id, mark.isTrue("read")) })
                }
            }
            Button(stringResource(R.string.all_issues), { ways.open(Page.Publication(title.id)) }, Modifier.padding(horizontal = Space.Sm).outdented(20.dp), ButtonKind.Link)
        }
    }
}

@Composable
private fun ReadMark() = Row(verticalAlignment = Alignment.CenterVertically) {
    Icon(Lucide.Check, Modifier.padding(end = 4.dp), size = 14.dp, color = BaanderTheme.colors.mutedForeground)
    Quiet(stringResource(R.string.read_mark))
}
