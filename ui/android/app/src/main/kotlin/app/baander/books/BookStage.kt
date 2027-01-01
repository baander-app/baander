package app.baander.books

import android.content.Context
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.calculateEndPadding
import androidx.compose.foundation.layout.calculateStartPadding
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.systemGestureExclusion
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.PointerType
import androidx.compose.ui.input.pointer.changedToDownIgnoreConsumed
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.text
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.intl.LocaleList
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.lifecycle.compose.LifecycleStartEffect
import app.baander.BaanderApplication
import app.baander.design.BaanderTheme
import app.baander.design.drawRibbon
import app.baander.reading.PagesPlace
import app.baander.reading.asNews
import app.baander.reading.readAsPart
import app.baander.reading.ribbonOf
import kotlin.math.roundToInt

/** What the camera of a device takes of the window at its edges, where no words should stand. */
internal class StageInset(val left: Dp, val top: Dp, val right: Dp, val bottom: Dp)

/** With a panel beside the pages the edge at that side is no business of theirs. */
@Composable
internal fun stageInset(hasPanel: Boolean): StageInset {
    val cutout = WindowInsets.displayCutout.asPaddingValues()
    return StageInset(
        cutout.calculateStartPadding(LayoutDirection.Ltr), cutout.calculateTopPadding(),
        if (hasPanel) 0.dp else cutout.calculateEndPadding(LayoutDirection.Ltr), cutout.calculateBottomPadding(),
    )
}

/** The pages of the open book, with the ribbons of the bookmarks over them, and what is in sight for a screen reader. */
@Composable
internal fun BookStage(model: BookReaderModel, inset: StageInset, place: PagesPlace) {
    val book = model.book
    val touched by rememberUpdatedState(place.onTouch)
    val hovered by rememberUpdatedState(place.onHover)
    val colors = BaanderTheme.colors
    val covered = place.covered
    Box(
        place.modifier
            // The engine takes what the hands do. This only hears that they are there.
            .pointerInput(model) {
                awaitPointerEventScope {
                    while (true) {
                        for (change in awaitPointerEvent(PointerEventPass.Initial).changes) {
                            if (change.changedToDownIgnoreConsumed()) touched()
                            else if (change.type == PointerType.Mouse && !change.pressed && !change.previousPressed) hovered()
                        }
                    }
                }
            }
            // A screen reader says the place after each turn.
            .semantics {
                liveRegion = LiveRegionMode.Polite
                if (book.shownText.isNotEmpty()) contentDescription = book.shownText.asNews(book.shownCount)
            }
            .drawWithContent {
                drawContent()
                for (page in book.pages) {
                    if (!page.bookmarked) continue
                    val at = OpenBook.Box(page.left, page.top, page.width, page.height).inStage(this, inset)
                    val sheet = IntRect(at.left.roundToInt(), at.top.roundToInt(), at.right.roundToInt(), at.bottom.roundToInt())
                    ribbonOf(sheet, size.width, page.ribbonAtLeft, covered())?.let { drawRibbon(it, colors.primary, colors.background) }
                }
            },
    ) {
        // An engine says once that it is ready, so each opening has one of its own. Another one follows when Android has ended that.
        key(model, model.lost) {
            LocalBookDrawing.current.Pages(model, Modifier.fillMaxSize().padding(inset.left, inset.top, inset.right, inset.bottom))
        }
        book.selection?.let { if (!it.isHighlight) RoomForHandles(it.box, inset) }
        val language = book.book?.text("language").orEmpty()
        for ((index, page) in book.pages.withIndex()) {
            if (page.text.isNotEmpty()) key(index) { WordsOfPage(page, language, inset, Modifier.readAsPart(index)) }
        }
    }
}

/**
 * With narrow margins the handles of selected words stand where a finger from the edge goes back. The gesture leaves them the
 * place beside the first and the last line of the [box]. Android gives an app no more than 200 dp at an edge.
 */
@Composable
private fun RoomForHandles(box: OpenBook.Box, inset: StageInset) {
    val top = inset.top + box.top.dp
    for (from in listOf(top - 8.dp, top + box.height.dp - 40.dp)) Box(Modifier.offset(y = from).fillMaxWidth().height(88.dp).systemGestureExclusion())
}

/** A screen reader reads these [words] in the voice of their [language], if that is known. */
internal fun inLanguage(words: String, language: String) = AnnotatedString(words, SpanStyle(localeList = if (language.isEmpty()) null else LocaleList(language)))

/** What a page says, in its own [language]. Nobody sees or presses it. */
@Composable
private fun WordsOfPage(page: OpenBook.Page, language: String, inset: StageInset, modifier: Modifier) {
    Box(
        Modifier
            .offset(inset.left + page.left.dp, inset.top + page.top.dp)
            .size(page.width.dp, page.height.dp)
            .then(modifier)
            .semantics { text = inLanguage(page.text, language) },
    )
}

/** Draws books with the browser view of the device. */
internal object InBrowser : BookDrawing {
    override fun problemOn(context: Context) = browserProblem(context)

    @Composable
    override fun Pages(model: BookReaderModel, modifier: Modifier) {
        val core = (LocalContext.current.applicationContext as BaanderApplication).core
        var view by remember { mutableStateOf<BrowserView?>(null) }
        AndroidView({ BrowserView(it, core, model).also { made -> view = made } }, modifier, onRelease = {
            view = null
            it.end()
        })
        // While nobody sees it, its pages stand still.
        LifecycleStartEffect(view) {
            view?.onResume()
            onStopOrDispose { view?.onPause() }
        }
    }
}
