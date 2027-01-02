package app.baander

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.isImeVisible
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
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
import app.baander.design.FocusReturns
import app.baander.design.Lucide
import app.baander.design.Notice
import app.baander.design.below
import app.baander.library.Kind
import app.baander.library.LocalCovers
import app.baander.library.Place
import app.baander.library.PlaylistSheet
import app.baander.library.Ways
import app.baander.library.rememberPlace
import app.baander.playing.DevicesSheet
import app.baander.playing.MusicConsole
import app.baander.playing.Part
import app.baander.playing.PlayerStrip
import app.baander.playing.PlayingPage
import app.baander.playing.SidePanel
import app.baander.playing.rememberOpenPart
import app.baander.playing.rememberQueueOrLyrics
import app.baander.reading.MarkAllReadQuestion
import app.baander.reading.NoteSheet
import app.baander.shell.ShellLayout
import app.baander.shell.Sidebar
import app.baander.shell.currentShellLayout
import kotlin.math.roundToInt
import kotlinx.coroutines.delay

/**
 * What stands around the pages of an account. A phone has the kinds of media and what plays along the lower edge, a
 * tablet a sidebar, the music console and a panel with the queue or the lyrics. What is told once lies above that.
 * [onOpenFilm] leads to the film that plays on this device; everything else that plays has its place here.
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
    val layout = currentShellLayout()
    val isTablet = layout != ShellLayout.Phone
    val open = rememberOpenPart(layout)
    Following(personal.library.types, personal.library.libraries)
    WhileSeen(personal) { playing.follow() }
    LaunchedEffect(personal, pages) { snapshotFlow { pages.toList() }.collect(personal::keepOnly) }
    BackHandler(pages.size == 1 && kinds != null && place.canGoBack(kinds)) { place.goBack(kinds.orEmpty()) }
    LaunchedEffect(playing) {
        // A page that was open when Android ended the app waits until the core says what plays.
        snapshotFlow { playing.isNothing }.collect { if (it) open.isOver = false }
    }
    if (open.isOver && playing.isFilmHere) {
        // It played elsewhere before.
        LaunchedEffect(Unit) {
            open.isOver = false
            onOpenFilm()
        }
    }
    // These pages have the whole window, and say themselves what is told. That of a film is dark in every look.
    val isAlone = pages.lastOrNull().let { it == Page.Film || it is Page && it.isReader }
    val showsKinds = kinds != null && !isAlone && !isTablet
    val hasPlayer = playing.isAnything && !isAlone && (isTablet || !WindowInsets.isImeVisible)
    // The page of a phone with what plays.
    val isCovered = !isTablet && open.isOver && playing.isAnything
    val panel = open.inPanel(layout).takeIf { hasPlayer && playing.hasList }
    // The page or the panel that lies over the pages would hide what it leads to.
    val fromPlaying = Ways(personal) { page ->
        open.isOver = false
        if (pages.last() != page) pages.add(page)
    }
    val queueOrLyrics = rememberQueueOrLyrics(playing)
    val backToLibrary = { while (pages.size > 1) pages.removeLastOrNull() }
    val onKind = { kind: Kind ->
        when {
            kind != place.kindAmong(kinds.orEmpty()) -> place.open(kind)
            // The way back to the section, and from there to the first one.
            pages.size == 1 -> place.open(kind, kind.sections.firstOrNull())
        }
        backToLibrary()
    }
    CompositionLocalProvider(LocalCovers provides personal.covers) {
        FocusReturns(open.isOver, Modifier.fillMaxSize()) {
            Column(Modifier.fillMaxSize().below(open.isOver && playing.isAnything && !isTablet)) {
                val hasDock = showsKinds || hasPlayer
                val hasSidebar = isTablet && !isAlone
                val hasPanelBeside = panel != null && layout == ShellLayout.PanelBeside
                // The dock keeps clear of the lower edge and of the keyboard, for everything above it too.
                Row(Modifier.weight(1f).clearOf(WindowInsetsSides.Bottom.takeIf { hasDock })) {
                    if (hasSidebar) {
                        Sidebar(
                            kinds.orEmpty(),
                            personal.library::sectionsOf,
                            place,
                            isInSettings = Page.Settings in pages,
                            onKind,
                            onSection = { kind, section ->
                                place.open(kind, section)
                                backToLibrary()
                            },
                            onSettings = {
                                if (Page.Settings !in pages) pages.add(Page.Settings)
                                while (pages.last() != Page.Settings) pages.removeLastOrNull()
                            },
                        )
                    }
                    Box(Modifier.weight(1f)) {
                        // The pages keep their one place here in every layout, because what they remember goes by it.
                        val isBelowPanel = panel != null && layout == ShellLayout.PanelOver
                        Box(Modifier.below(isBelowPanel).clearOf(WindowInsetsSides.Start.takeIf { hasSidebar }).clearOf(WindowInsetsSides.End.takeIf { hasPanelBeside })) {
                            PageStack(pages, { pages.removeLastOrNull() }) { page -> content(page as Page, place) }
                        }
                        if (isBelowPanel) {
                            BackHandler { open.isOver = false }
                            SidePanel(playing, fromPlaying, panel, { open.part = it }, queueOrLyrics, Modifier.align(Alignment.CenterEnd), isOver = true)
                        }
                        if (!isAlone && !isCovered) Notices(personal, Modifier.align(Alignment.BottomCenter).padding(8.dp).widthIn(max = 480.dp))
                    }
                    if (panel != null && hasPanelBeside) SidePanel(playing, fromPlaying, panel, { open.part = it }, queueOrLyrics)
                }
                if (hasDock) {
                    Dock {
                        Column(Modifier.windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Bottom + WindowInsetsSides.Horizontal))) {
                            when {
                                !hasPlayer -> Unit
                                isTablet -> MusicConsole(
                                    playing,
                                    fromPlaying,
                                    panel,
                                    { open.toggle(it, layout) },
                                    onOpen = when {
                                        playing.isFilmHere -> onOpenFilm
                                        !playing.hasList -> null
                                        else -> ({ open.toggle(panel ?: open.part.takeIf { it != Part.Artwork } ?: Part.Queue, layout) })
                                    },
                                )
                                else -> PlayerStrip(playing, { if (playing.isFilmHere) onOpenFilm() else open.isOver = true })
                            }
                            if (showsKinds) KindWords(kinds.orEmpty(), place, onKind)
                        }
                    }
                }
            }
            if (!isTablet) {
                PlayingPage(playing, fromPlaying, open.part, { open.part = it }, isCovered, { open.isOver = false }, queueOrLyrics) {
                    Notices(personal)
                }
            }
        }
        PlaylistSheet(personal.picker, personal.news)
        NoteSheet(personal.notes, overPages = (pages.lastOrNull() as? Page)?.isReader == true)
        MarkAllReadQuestion(personal.reading)
        playing.start?.let { DevicesSheet(playing, { playing.start = null }, it) }
    }
}

/** What lies at this side of the window keeps clear of its edge, so that everything inside need not. */
@Composable
private fun Modifier.clearOf(side: WindowInsetsSides?): Modifier =
    if (side == null) this else consumeWindowInsets(WindowInsets.safeDrawing.only(side))

@Composable
private fun KindWords(kinds: List<Kind>, place: Place, onKind: (Kind) -> Unit) =
    BottomWords(kinds.map { stringResource(it.title) }, kinds.indexOf(place.kindAmong(kinds)), { onKind(kinds[it]) })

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
