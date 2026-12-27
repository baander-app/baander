package app.baander

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalAccessibilityManager
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.navigation3.runtime.NavBackStack
import androidx.navigation3.runtime.NavKey
import app.baander.core.Following
import app.baander.core.News
import app.baander.core.WhileSeen
import app.baander.design.BottomWords
import app.baander.design.Dock
import app.baander.design.Lucide
import app.baander.design.Notice
import app.baander.library.Kind
import app.baander.library.LocalCovers
import app.baander.library.Place
import app.baander.library.PlaylistSheet
import app.baander.library.rememberPlace
import kotlinx.coroutines.delay

/** What stands around the pages of an account: the kinds of media along the lower edge, and what is told once above them. */
@Composable
fun Shell(pages: NavBackStack<NavKey>, personal: Personal, account: String, content: @Composable (Page, Place) -> Unit) {
    val place = rememberPlace(account)
    val kinds = personal.library.kinds
    Following(personal.library.types, personal.library.libraries)
    WhileSeen(personal) { personal.nowPlaying.follow() }
    LaunchedEffect(personal, pages) { snapshotFlow { pages.toList() }.collect(personal::keepOnly) }
    BackHandler(pages.size == 1 && kinds != null && place.canGoBack(kinds)) { place.goBack(kinds.orEmpty()) }
    CompositionLocalProvider(LocalCovers provides personal.covers) {
        Column(Modifier.fillMaxSize()) {
            // The dock keeps clear of the lower edge and of the keyboard, for the page above it too.
            val edge = if (kinds == null) WindowInsets() else WindowInsets.safeDrawing.only(WindowInsetsSides.Bottom)
            Box(Modifier.weight(1f).consumeWindowInsets(edge)) {
                PageStack(pages, { pages.removeLastOrNull() }) { page -> content(page as Page, place) }
                Told(personal.news, Modifier.align(Alignment.BottomCenter).padding(8.dp))
            }
            if (kinds != null) KindWords(kinds, place, pages)
        }
        PlaylistSheet(personal.picker, personal.news)
    }
}

@Composable
private fun KindWords(kinds: List<Kind>, place: Place, pages: NavBackStack<NavKey>) = Dock {
    BottomWords(
        kinds.map { stringResource(it.title) },
        kinds.indexOf(place.kindAmong(kinds)),
        { index ->
            val kind = kinds[index]
            val isOpen = kind == place.kindAmong(kinds)
            when {
                !isOpen -> place.open(kind)
                // The way back to the section, and from there to the first one.
                pages.size == 1 -> place.open(kind, kind.sections.firstOrNull())
            }
            while (pages.size > 1) pages.removeLastOrNull()
        },
        Modifier.windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Bottom + WindowInsetsSides.Horizontal)),
    )
}

/** The newest message, for as long as a person needs to read it. */
@Composable
private fun Told(news: News, modifier: Modifier) {
    val message = news.current ?: return
    val accessibility = LocalAccessibilityManager.current
    LaunchedEffect(message) {
        val time = if (message.undo == null) 4_000L else 8_000L
        delay(accessibility?.calculateRecommendedTimeoutMillis(time, containsIcons = true, containsText = true, containsControls = message.undo != null) ?: time)
        news.dismiss(message)
    }
    Notice(
        message.text,
        modifier,
        icon = if (message.isError) Lucide.TriangleAlert else Lucide.Check,
        isError = message.isError,
        action = message.undo?.let { stringResource(R.string.undo) },
        onAction = {
            news.dismiss(message)
            message.undo?.invoke()
        },
    )
}
