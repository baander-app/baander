package app.baander.reading

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.text.input.clearText
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.Shown
import app.baander.core.WhileSeen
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
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.MenuItem
import app.baander.design.SectionTitle
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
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
import app.baander.start.outdented

/** The issues that somebody has begun, and the titles. The words of the field lead to the pages that have them. */
@Composable
fun ReadingHome(ways: Ways, onSection: (Section) -> Unit) {
    val reading = ways.personal.reading
    val field = rememberTextFieldState()
    Column(Modifier.fillMaxSize()) {
        WordsField(field, { words ->
            if (words.isNotEmpty()) {
                field.clearText()
                ways.open(Page.PageSearch(words))
            }
        }, wordsPlace)
        StartPage(listOf(reading.begun, reading.somePublications)) {
            shelf({ stringResource(R.string.shelf_continue_reading) }, "begun", reading.begun.rows) { BegunIssueCard(it, ways) }
            shelf({ stringResource(R.string.shelf_titles) }, "titles", reading.somePublications.rows, { onSection(Section.AllTitles) }) {
                PublicationCard(it, ways, Modifier.width(ArtworkShape.FrontPage.shelfWidth))
            }
        }
    }
}

@Composable
fun TitlesSection(ways: Ways) =
    LongCards(ways.personal.reading.titles, ArtworkShape.FrontPage, { Nothing(stringResource(R.string.titles_empty)) }) { PublicationCard(it, ways) }

/** The front page of an issue, all of it, because a masthead runs to the edge of its page. */
@Composable
private fun CardOfIssue(issue: Item, name: String, lines: List<CardLine>, ways: Ways, onClick: () -> Unit, modifier: Modifier = Modifier, wraps: Boolean = false) = Card(
    name,
    onClick,
    modifier,
    shape = ArtworkShape.FrontPage,
    menu = { issueMenu(ways, issue) },
    lines = lines,
    wraps = wraps,
) { Cover(issue.text("coverUrl"), issue.publication.title, whole = true) }

/** What there is of these texts as lines of a card, and that something [isRead]. */
@Composable
private fun linesOf(vararg texts: String, isRead: Boolean): List<CardLine> =
    texts.filter { it.isNotEmpty() }.map { CardLine(it) } + if (isRead) listOf(CardLine(stringResource(R.string.read_mark), isDone = true)) else emptyList()

/** A press on an issue that somebody has begun goes on with it. */
@Composable
private fun BegunIssueCard(issue: Item, ways: Ways) = CardOfIssue(
    issue,
    issue.publication.title,
    linesOf(issue.text("issueLine"), issue.text("progressText"), isRead = false),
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
    wraps = true,
)

/** A title with the front page of its newest issue. One that has a single issue stands for that. */
@Composable
private fun PublicationCard(publication: Item, ways: Ways, modifier: Modifier = Modifier) {
    val name = publication.title
    val newest = publication.item("latestIssue")
    val only = publication.text("opensIssueId")
    val lines = linesOf(publication.text("newestLine"), publication.text("unreadText"), isRead = publication.isTrue("isRead"))
    if (newest != null && only.isNotEmpty()) return CardOfIssue(newest, name, lines, ways, { ways.open(Page.Issue(only)) }, modifier)
    Card(name, { ways.open(Page.Publication(publication.id)) }, modifier, shape = ArtworkShape.FrontPage, lines = lines) {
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
        menu = newest?.takeIf { only.isNotEmpty() }?.let { { issueMenu(ways, it) } },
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

/** How many cards before the end of what is there the next part of a list is asked for. */
private const val AHEAD = 24

/** A magazine or a newspaper with its issues by year. */
@Composable
fun PublicationPage(model: PublicationModel, ways: Ways, onBack: () -> Unit) = DetailPage(model.publication, onBack) { publication ->
    val years = model.years
    Following(years)
    val state = rememberLazyGridState()
    if (isWaiting(years.reading.loading) { state.firstVisibleItemIndex > 0 }) {
        return@DetailPage Skeleton(Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp))
    }
    WhileSeen(model) {
        snapshotFlow { ((state.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: 0) + AHEAD >= model.count) to years.reading }
            .collect { (isNearEnd) -> if (isNearEnd) model.more() }
    }
    Box(Modifier.fillMaxSize()) {
        CardGrid(ArtworkShape.FrontPage, Modifier.fillMaxSize(), state) {
            wide {
                Column(Modifier.padding(top = 8.dp)) {
                    Text(publication.title, TextRole.TitleLg, heading = true)
                    Quiet(publication.text("countsText"))
                }
            }
            val failure = years.reading.failure
            when {
                failure != null -> wide { ErrorState(failure.message, stringResource(R.string.try_again), model::retry, Modifier.padding(vertical = Space.Xl)) }
                years.reading.loading -> item { CardSkeleton(shape = ArtworkShape.FrontPage) }
                model.count == 0 -> wide { Nothing(stringResource(R.string.title_empty)) }
            }
            for (year in years.rows) {
                val label = year.text("label")
                if (label.isNotEmpty()) wide { SectionTitle(label) }
                val issues = year.items("issues")
                items(issues.size) { IssueCard(issues[it], ways) }
            }
            items(model.awaited) { CardSkeleton(shape = ArtworkShape.FrontPage) }
        }
        ProblemOver(model.problem.takeIf { years.reading.failure == null }, model::retry)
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
