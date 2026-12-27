package app.baander

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.isImeVisible
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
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
import app.baander.library.Ways
import app.baander.library.rememberPlace
import app.baander.playing.DevicesSheet
import app.baander.playing.PlayerStrip
import app.baander.playing.PlayingPage
import kotlin.math.roundToInt
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.dropWhile

/**
 * What stands around the pages of an account: along the lower edge the kinds of media and what plays, and above them what
 * is told once. [onOpenFilm] leads to the film that plays on this device; everything else that plays has its page here.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun Shell(
    pages: NavBackStack<NavKey>,
    personal: Personal,
    account: String,
    onOpenFilm: () -> Unit,
    content: @Composable (Page, Place) -> Unit,
) {
    val place = rememberPlace(account)
    val kinds = personal.library.kinds
    val playing = personal.playing
    var isPlayingOpen by rememberSaveable { mutableStateOf(false) }
    Following(personal.library.types, personal.library.libraries)
    WhileSeen(personal) { playing.follow() }
    LaunchedEffect(personal, pages) { snapshotFlow { pages.toList() }.collect(personal::keepOnly) }
    BackHandler(pages.size == 1 && kinds != null && place.canGoBack(kinds)) { place.goBack(kinds.orEmpty()) }
    LaunchedEffect(playing) {
        // A page that was open when Android ended the app waits until the core says what plays.
        snapshotFlow { playing.isAnything }.dropWhile { !it }.collect { if (!it) isPlayingOpen = false }
    }
    val openPlaying = { if (playing.isFilmHere) onOpenFilm() else isPlayingOpen = true }
    if (isPlayingOpen && playing.isFilmHere) {
        // It played elsewhere before.
        LaunchedEffect(Unit) {
            isPlayingOpen = false
            onOpenFilm()
        }
    }
    CompositionLocalProvider(LocalCovers provides personal.covers) {
        Box(Modifier.fillMaxSize()) {
            Column(Modifier.fillMaxSize()) {
                // The page of a film has the whole window, and is dark in every look, also what is told on it.
                val isFilm = pages.lastOrNull() == Page.Film
                val showsKinds = kinds != null && !isFilm
                val hasStrip = playing.isAnything && !isFilm && !WindowInsets.isImeVisible
                // The dock keeps clear of the lower edge and of the keyboard, for the page above it too.
                val edge = if (!showsKinds && !hasStrip) WindowInsets() else WindowInsets.safeDrawing.only(WindowInsetsSides.Bottom)
                Box(Modifier.weight(1f).consumeWindowInsets(edge)) {
                    PageStack(pages, { pages.removeLastOrNull() }) { page -> content(page as Page, place) }
                    if (!isPlayingOpen && !isFilm) Notices(personal, Modifier.align(Alignment.BottomCenter).padding(8.dp))
                }
                if (showsKinds || hasStrip) {
                    Dock {
                        Column(Modifier.windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Bottom + WindowInsetsSides.Horizontal))) {
                            if (hasStrip) PlayerStrip(playing, openPlaying)
                            if (showsKinds) KindWords(kinds.orEmpty(), place, pages)
                        }
                    }
                }
            }
            val ways = Ways(personal) { page ->
                isPlayingOpen = false
                pages.add(page)
            }
            PlayingPage(playing, ways, isPlayingOpen && playing.isAnything, { isPlayingOpen = false }) { Notices(personal) }
        }
        PlaylistSheet(personal.picker, personal.news)
        playing.start?.let { DevicesSheet(playing, { playing.start = null }, it) }
    }
}

@Composable
private fun KindWords(kinds: List<Kind>, place: Place, pages: NavBackStack<NavKey>) = BottomWords(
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
)

/** The newest message, or otherwise how another device stands. */
@Composable
fun Notices(personal: Personal, modifier: Modifier = Modifier) {
    val playing = personal.playing
    val change = playing.volumeChange
    val asked = playing.asked
    when {
        change != null -> {
            LaunchedEffect(change) {
                delay(2_000)
                playing.volumeChange = null
            }
            Notice(stringResource(R.string.volume_of, playing.devices.activeName, (change.volume * 100).roundToInt()), modifier, Lucide.Monitor)
        }
        personal.news.current != null -> Told(personal.news, modifier)
        asked != null -> Notice(stringResource(R.string.asking, asked.name), modifier, Lucide.Monitor)
    }
}

/** The newest message, for as long as a person needs to read it. */
@Composable
private fun Told(news: News, modifier: Modifier) {
    val message = news.current ?: return
    val accessibility = LocalAccessibilityManager.current
    LaunchedEffect(message) {
        val time = if (message.onAction == null) 4_000L else 8_000L
        delay(accessibility?.calculateRecommendedTimeoutMillis(time, containsIcons = true, containsText = true, containsControls = message.onAction != null) ?: time)
        news.dismiss(message)
    }
    Notice(
        message.text,
        modifier,
        icon = if (message.isError) Lucide.TriangleAlert else Lucide.Check,
        isError = message.isError,
        action = message.onAction?.let { stringResource(message.action) },
        onAction = {
            news.dismiss(message)
            message.onAction?.invoke()
        },
    )
}
