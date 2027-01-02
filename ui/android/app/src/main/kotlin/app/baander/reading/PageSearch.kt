package app.baander.reading

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalSoftwareKeyboardController
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.books.BooksModel
import app.baander.books.FoundBooks
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.Shown
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.Field
import app.baander.design.Form
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.PassagePiece
import app.baander.design.PassageRow
import app.baander.design.Radius
import app.baander.design.Space
import app.baander.design.Tabs
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.FollowSeen
import app.baander.library.Readable
import app.baander.library.Ways

/** A field for the words on the pages. Nothing is looked for while somebody types, only once they ask for it. */
@Composable
internal fun WordsField(field: TextFieldState, onSearch: (String) -> Unit, modifier: Modifier = Modifier, fieldModifier: Modifier = Modifier) {
    val keyboard = LocalSoftwareKeyboardController.current
    val search = {
        keyboard?.hide()
        onSearch(field.text.toString().trim())
    }
    Row(modifier, Arrangement.spacedBy(4.dp), Alignment.CenterVertically) {
        Field(
            field,
            stringResource(R.string.words_hint),
            fieldModifier.weight(1f),
            showLabel = false,
            placeholder = stringResource(R.string.words_hint),
            keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
            onSubmit = search,
        )
        IconButton(Lucide.Search, stringResource(R.string.words_search), search)
    }
}

/** Where the field stands on a page. Its button reaches into the margin as those of the page's head do. */
internal val wordsPlace: Modifier
    @Composable get() = Modifier.padding(start = BaanderTheme.pageMargin, top = 4.dp, end = BaanderTheme.pageMargin - 8.dp, bottom = 4.dp).widthIn(max = 480.dp)

/** What the client core says of a found page, for its row. */
internal val Item.pageNumber get() = number("page").toInt()
internal val Item.pieces get() = items("line").map { PassagePiece(it.text("text"), it.isTrue("match")) }

/** What issues and books have of these [words]. */
@Stable
class WordSearch(reading: ReadingModel, books: BooksModel, val words: String) {
    val issues by lazy { reading.pagesWith(words) }
    val books by lazy { books.booksWith(words) }

    val hasNoIssue get() = issues.reading.isAnswered && issues.value?.items("issues").isNullOrEmpty()
    val hasBooks get() = (books.total ?: 0) > 0
}

/** The pages of all issues that have the words of the [page], and the passages of all books. The field leads to those with other words. */
@Composable
fun PageSearchPage(page: Page.PageSearch, found: WordSearch, ways: Ways, onBack: () -> Unit) {
    val words = page.words
    val library = ways.personal.library
    val hasBoth = library.hasIssues && library.hasBooks
    var chosen by rememberSaveable { mutableStateOf(true.takeIf { page.inBooks }) }
    // Books come by themselves when they alone have the words.
    val inBooks = if (hasBoth) chosen ?: (found.hasNoIssue && found.hasBooks) else library.hasBooks
    if (hasBoth && chosen == null && !inBooks) FollowSeen(found.books) { listOf(0) }
    val field = rememberTextFieldState(words)
    val search = { asked: String ->
        if (asked == words) {
            if (inBooks) found.books.retry() else found.issues.retry()
        } else if (asked.isNotEmpty()) {
            // Back leads to what is found here, under the words that have found it.
            field.setTextAndPlaceCursorAtEnd(words)
            ways.open(Page.PageSearch(asked, inBooks))
        }
    }
    Column(Modifier.fillMaxSize()) {
        BackBar(stringResource(R.string.words_search), onBack)
        WordsField(field, search, wordsPlace)
        if (hasBoth) IssuesOrBooks(inBooks, { chosen = it })
        if (inBooks) FoundBooks(found.books, words, ways) else FoundIssues(found.issues, words, ways)
    }
}

/** What is found, or listed, of issues and of books stands apart. */
@Composable
internal fun IssuesOrBooks(inBooks: Boolean, onChoose: (inBooks: Boolean) -> Unit, modifier: Modifier = Modifier) = Tabs(
    listOf(stringResource(R.string.shelf_issues), stringResource(R.string.section_books)), if (inBooks) 1 else 0, { onChoose(it == 1) }, modifier,
)

@Composable
private fun FoundIssues(found: Shown, words: String, ways: Ways) {
    Following(found)
    Readable(found) {
        val value = found.value ?: return@Readable
        val margin = BaanderTheme.pageMargin
        LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(margin, 8.dp, margin, Space.Xl), verticalArrangement = Arrangement.spacedBy(16.dp)) {
            item("message") { FoundMessage(value.text("message")) }
            items(value.items("issues")) { FoundIssue(it, words, ways) }
        }
    }
}

/** How much was found, which a screen reader says once it is known. */
@Composable
internal fun FoundMessage(message: String, color: Color = BaanderTheme.colors.mutedForeground) =
    Text(message, TextRole.Body, Modifier.semantics { liveRegion = LiveRegionMode.Polite }, color)

/** The surface of something that was found, with what it has of the words. */
@Composable
internal fun FoundCard(content: @Composable ColumnScope.() -> Unit) = Column(
    Modifier.widthIn(max = 960.dp).background(BaanderTheme.colors.card, RoundedCornerShape(Radius.Lg)).padding(8.dp), Arrangement.spacedBy(2.dp), content = content,
)

@Composable
private fun FoundIssue(found: Item, words: String, ways: Ways) {
    val issue = found.item("issue") ?: return
    FoundCard {
        IssueRow(issue, ways)
        for (page in found.items("pages")) {
            PassageRow(
                page.text("pageText"),
                page.pieces,
                { ways.open(Page.Reader(issue.id, page.pageNumber, words)) },
                isWide = BaanderTheme.form == Form.Tablet,
                language = issue.text("language"),
            )
        }
    }
}
