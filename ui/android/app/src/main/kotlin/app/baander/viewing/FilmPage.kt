package app.baander.viewing

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.input.key.onPreviewKeyEvent
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import app.baander.FilmPicture
import app.baander.R
import app.baander.Notices
import app.baander.client.ClientFailure
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.WhileSeen
import app.baander.design.BackBar
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.Dock
import app.baander.design.FocusReturns
import app.baander.design.Form
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.Mood
import app.baander.design.Question
import app.baander.design.Radius
import app.baander.design.SectionTitle
import app.baander.design.SettingRow
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Well
import app.baander.design.below
import app.baander.design.pressedAsWhole
import app.baander.library.About
import app.baander.library.Cover
import app.baander.library.EpisodeRow
import app.baander.library.PlayOrGoOn
import app.baander.library.Quiet
import app.baander.library.Readable
import app.baander.library.UpperPart
import app.baander.library.Ways
import app.baander.playing.DevicesButton
import app.baander.playing.DevicesSheet
import app.baander.start.outdented
import kotlinx.coroutines.delay

/** How the page lies in its window. */
private enum class Frame {
    /** The picture on top and the page below it. */
    Upright,

    /** The picture alone, on a phone that lies on its side. */
    Turned,

    /** The picture beside its page. */
    Beside,
}

@Composable
private fun currentFrame(): Frame {
    val window = LocalWindowInfo.current.containerDpSize
    return when {
        window.width <= window.height -> Frame.Upright
        window.height < 480.dp -> Frame.Turned
        window.width >= 768.dp -> Frame.Beside
        else -> Frame.Upright
    }
}

/** What the page says of the film that is open. */
internal class Facts(val heading: String, val line: String = "", val text: String = "", val isEpisode: Boolean = false, val neighbours: Neighbours = Neighbours())

/** The film that is open, for all parts of its page. */
internal class Scene(
    val film: FilmModel,
    val video: Video,
    val facts: Facts,
    val ways: Ways,
    val onBack: () -> Unit,
    /** The choices that lie over a part of the page. */
    val choices: Choices?,
    val onChoose: (Choices?) -> Unit,
    val onTurn: (Turn) -> Unit,
)

/**
 * The film or the episode that plays, with its controls. One that was open when Android ended the app offers to go on.
 * The page is dark in every look.
 */
@Composable
fun FilmPage(film: FilmModel, ways: Ways, onBack: () -> Unit, picture: FilmPicture) {
    val frame = currentFrame()
    val form = when (frame) {
        Frame.Upright -> BaanderTheme.form
        Frame.Turned -> Form.Phone
        Frame.Beside -> Form.Tablet
    }
    var kept by rememberSaveable { mutableStateOf<Title?>(null) }
    var wasOpen by remember { mutableStateOf(false) }
    BaanderTheme(Mood.Dark, form = form) {
        Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background)) {
            val video = film.video ?: return@Box
            val title = kept
            when {
                video.open -> {
                    LaunchedEffect(video.shownTitle) {
                        kept = video.shownTitle
                        wasOpen = true
                    }
                    OpenFilm(film, video, ways, frame, onBack, picture)
                }
                // The page goes with the film.
                wasOpen -> Unit
                title == null -> LaunchedEffect(Unit) { onBack() }
                else -> LeftFilm(film, title, ways, onBack)
            }
            FilmWindow(plays = video.plays, fills = video.open && frame == Frame.Turned)
            Notices(ways.personal, Modifier.align(Alignment.BottomCenter).safeDrawingPadding().padding(8.dp))
        }
    }
}

@Composable
private fun OpenFilm(film: FilmModel, video: Video, ways: Ways, frame: Frame, onBack: () -> Unit, picture: FilmPicture) {
    WhileSeen(film) { film.followPosition() }
    WhileSeen(film) { film.followLength() }
    var choices by rememberSaveable { mutableStateOf<Choices?>(null) }
    var turn by rememberTurn()
    // Back undoes the button that has turned the picture before it leaves the page.
    val isTurnedByButton = frame == Frame.Turned && turn == Turn.Sideways
    val onUpright = { turn = Turn.Upright }
    val scene = Scene(film, video, factsOf(film, video), ways, if (isTurnedByButton) onUpright else onBack, choices, { choices = it }, { turn = it })
    FocusReturns(choices != null, Modifier.fillMaxSize()) {
        when (frame) {
            Frame.Upright -> Upright(scene, picture)
            Frame.Turned -> Turned(scene, picture)
            Frame.Beside -> Beside(scene, picture)
        }
    }
    BackHandler(isTurnedByButton, onUpright)
    BackHandler(choices != null) { choices = null }
    // The button that opens it goes with the controls of a picture that fills the screen, and with each turn.
    if (choices == Choices.Device) DevicesSheet(ways.personal.playing, { choices = null })
    if (video.question.isNotEmpty()) {
        Question(
            stringResource(R.string.film_ask_title),
            video.question,
            stringResource(R.string.play),
            film::playAnyway,
            stringResource(R.string.not_now),
            film::close,
        )
    }
}

@Composable
internal fun factsOf(film: FilmModel, video: Video): Facts {
    val title = video.shownTitle ?: return Facts(video.title)
    val shown = film.factsOf(title)
    Following(shown)
    val item = shown.value ?: return Facts(video.title, isEpisode = title.isEpisode)
    val neighbours by produceState(film.neighbours, title, item.text("seasonKey")) {
        try {
            film.readNeighbours(item)
        } catch (_: ClientFailure) {
            // The film plays without them.
        }
        value = film.neighbours
    }
    return Facts(headingOf(title, item), lineOf(title, item), item.text("overview"), title.isEpisode, neighbours)
}

private fun headingOf(title: Title, item: Item) = if (title.isEpisode) item.text("displayName") else item.title

private fun lineOf(title: Title, item: Item) =
    if (title.isEpisode) listOf(item.text("seriesName"), item.text("placeLine")).filter { it.isNotEmpty() }.joinToString(" · ") else item.text("detailLine")

private val pagePadding: PaddingValues
    @Composable get() = PaddingValues(BaanderTheme.pageMargin, 12.dp, BaanderTheme.pageMargin, Space.Lg)

@Composable
private fun Upright(scene: Scene, picture: FilmPicture) {
    val window = LocalWindowInfo.current.containerDpSize
    val edge = WindowInsets.safeDrawing
    Column(Modifier.fillMaxSize().windowInsetsPadding(edge.only(WindowInsetsSides.Top + WindowInsetsSides.Horizontal))) {
        BackBar(null, scene.onBack) { DevicesButton(scene.ways.personal.playing, { scene.onChoose(Choices.Device) }) }
        // A wide window leaves room for the page below the picture.
        Box(Modifier.fillMaxWidth().height(minOf(window.width * 9 / 16, window.height * 0.45f))) {
            // Beside the picture they would push the controls away from under a finger.
            var covered by remember { mutableStateOf(0.dp) }
            PictureFrame(scene, Modifier.fillMaxSize()) { picture(Modifier.fillMaxSize(), covered) }
            Column(Modifier.align(Alignment.BottomCenter).heightOf { covered = it }) { News(scene, Modifier.fillMaxWidth().padding(8.dp)) }
        }
        Box(Modifier.weight(1f)) {
            LazyColumn(Modifier.fillMaxSize().below(scene.choices != null), contentPadding = pagePadding) {
                item("head") {
                    Heading(scene.facts)
                    Well(Modifier.fillMaxWidth()) { Position(scene, Modifier.padding(horizontal = 14.dp)) }
                    Transport(scene)
                    SettingRow(stringResource(R.string.film_tracks), { scene.onChoose(Choices.Tracks) }, Modifier.outdented(), tracksText(scene.video))
                    SettingRow(stringResource(R.string.film_quality), { scene.onChoose(Choices.Quality) }, Modifier.outdented(), qualityText(scene.video))
                    // Android lets no app turn a large screen.
                    if (minOf(window.width, window.height) < 600.dp) {
                        Button(stringResource(R.string.film_fill), { scene.onTurn(Turn.Sideways) }, Modifier.fillMaxWidth().padding(vertical = 8.dp))
                    }
                }
                nextEpisodes(scene)
                item("edge") { Box(Modifier.padding(edge.only(WindowInsetsSides.Bottom).asPaddingValues())) }
            }
            ChoicesOver(scene, Modifier.fillMaxSize())
        }
    }
}

/** Tells the height that something over the picture has, now and after each change. */
@Composable
internal fun Modifier.heightOf(told: (Dp) -> Unit): Modifier {
    val density = LocalDensity.current
    return onSizeChanged { told(with(density) { it.height.toDp() }) }
}

@Composable
private fun Turned(scene: Scene, picture: FilmPicture) {
    val controls = rememberControls(staysFor = scene.choices != null || !scene.video.plays)
    var covered by remember { mutableStateOf(0.dp) }
    val sides = WindowInsets.safeDrawing.only(WindowInsetsSides.Horizontal)
    val card = BaanderTheme.colors.card
    Box(Modifier.fillMaxSize().onPreviewKeyEvent { controls.touch().let { false } }) {
        // The choices lie over the buttons at the right.
        val choicesOver = Modifier.below(scene.choices != null)
        val focus = remember { FocusRequester() }
        val input = LocalInputModeManager.current
        // The buttons go away with the focus, and the next key would begin somewhere else.
        LaunchedEffect(controls.isShown) { if (!controls.isShown && input.inputMode == InputMode.Keyboard) focus.requestFocus() }
        val press = Modifier
            .focusRequester(focus)
            .pressedAsWhole(stringResource(R.string.film_controls), showsFocus = controls.isShown, controls::toggle)
            .semantics { contentDescription = scene.facts.heading }
        PictureFrame(scene, Modifier.fillMaxSize().then(press)) { picture(Modifier.fillMaxSize(), covered) }
        Bar(controls, -1, Modifier.align(Alignment.TopCenter)) {
            Row(
                Modifier.fillMaxWidth().background(card).windowInsetsPadding(sides).padding(horizontal = 8.dp, vertical = 4.dp),
                Arrangement.spacedBy(4.dp),
                Alignment.CenterVertically,
            ) {
                IconButton(Lucide.ChevronLeft, stringResource(R.string.back), scene.onBack)
                Row(Modifier.weight(1f), Arrangement.spacedBy(8.dp), Alignment.CenterVertically) {
                    Text(scene.facts.heading, TextRole.Subtitle, Modifier.weight(1f, fill = false), cut = true, heading = true)
                    Text(scene.facts.line, TextRole.BodySm, Modifier.weight(1f, fill = false), BaanderTheme.colors.mutedForeground, cut = true)
                }
                DevicesButton(scene.ways.personal.playing, { scene.onChoose(Choices.Device) }, choicesOver)
            }
        }
        Column(Modifier.align(Alignment.BottomCenter).fillMaxWidth().heightOf { covered = it }) {
            News(scene, Modifier.align(Alignment.End).windowInsetsPadding(sides).padding(16.dp).widthIn(max = 400.dp))
            Bar(controls, 1) {
                Box(Modifier.background(card).windowInsetsPadding(sides).padding(start = 16.dp, top = 8.dp, end = 16.dp, bottom = 12.dp)) {
                    Console(scene) {
                        Row(choicesOver) {
                            if (scene.facts.isEpisode) NextButton(scene)
                            ChoicesButtons(scene)
                            IconButton(Lucide.Smartphone, stringResource(R.string.film_page), { scene.onTurn(Turn.Upright) })
                        }
                    }
                }
            }
        }
        ChoicesOver(scene, Modifier.align(Alignment.CenterEnd).width(320.dp).fillMaxHeight())
    }
}

/** The controls over a picture that fills the screen. They go away by themselves while the film plays. */
private class Controls(private val stays: () -> Boolean) {
    var isAsked by mutableStateOf(true)

    /** Counts what a person does with them, which keeps them there. */
    var touches by mutableIntStateOf(0)
        private set
    val isShown get() = isAsked || stays()

    fun touch() {
        isAsked = true
        touches++
    }

    fun toggle() = if (isShown) isAsked = false else touch()
}

@Composable
private fun rememberControls(staysFor: Boolean): Controls {
    val time = rememberControlsTime()
    val stays = rememberUpdatedState(staysFor || time == null)
    val controls = remember { Controls { stays.value } }
    LaunchedEffect(controls.isShown, controls.touches, staysFor, time) {
        controls.isAsked = controls.isShown
        if (!controls.isShown || staysFor || time == null) return@LaunchedEffect
        delay(time)
        controls.isAsked = false
    }
    return controls
}

/** A part of the controls, at the upper edge with -1 for [side] and at the lower one with 1. */
@Composable
private fun Bar(controls: Controls, side: Int, modifier: Modifier = Modifier, content: @Composable () -> Unit) {
    val touched = Modifier.pointerInput(controls) {
        awaitPointerEventScope {
            while (true) {
                awaitPointerEvent(PointerEventPass.Initial)
                controls.touch()
            }
        }
    }
    AnimatedVisibility(
        controls.isShown,
        modifier,
        slideInVertically(tween(MOTION, easing = EaseOut)) { it * side } + fadeIn(tween(MOTION, easing = EaseOut)),
        slideOutVertically(tween(MOTION, easing = EaseOut)) { it * side } + fadeOut(tween(MOTION, easing = EaseOut)),
    ) { Box(touched) { content() } }
}

private const val MOTION = 120

@Composable
private fun Beside(scene: Scene, picture: FilmPicture) = Box(Modifier.fillMaxSize().windowInsetsPadding(WindowInsets.safeDrawing)) {
    val side = Modifier.width(336.dp).fillMaxHeight()
    Row {
        Column(Modifier.weight(1f)) {
            PictureFrame(scene, Modifier.fillMaxWidth().weight(1f)) { picture(Modifier.fillMaxSize(), 0.dp) }
            Dock { Box(Modifier.padding(start = 24.dp, top = 8.dp, end = 24.dp, bottom = 10.dp)) { Console(scene) { ChoicesButtons(scene) } } }
        }
        Column(side.below(scene.choices != null).background(BaanderTheme.colors.sidebar)) {
            BackBar(null, scene.onBack) { DevicesButton(scene.ways.personal.playing, { scene.onChoose(Choices.Device) }) }
            LazyColumn(Modifier.weight(1f), contentPadding = PaddingValues(16.dp, 12.dp, 16.dp, Space.Lg)) {
                item("head") {
                    Heading(scene.facts)
                    if (scene.facts.text.isNotEmpty()) Text(scene.facts.text, TextRole.Body, Modifier.padding(bottom = 12.dp))
                }
                nextEpisodes(scene)
            }
            News(scene, Modifier.fillMaxWidth().padding(8.dp))
        }
    }
    ChoicesOver(scene, side.align(Alignment.CenterEnd))
}

@Composable
private fun Heading(facts: Facts) = Column(Modifier.padding(bottom = 12.dp)) {
    Text(facts.heading, TextRole.Title, heading = true)
    Quiet(facts.line)
}

private fun LazyListScope.nextEpisodes(scene: Scene) {
    val episodes = scene.facts.neighbours.following
    if (episodes.isEmpty()) return
    item("next") { SectionTitle(stringResource(R.string.film_next_episodes)) }
    items(episodes) { episode -> Box(Modifier.outdented().padding(bottom = 2.dp)) { EpisodeRow(episode, scene.ways) } }
}

/** What the page has of a film that is not open any more: its picture, its text, and the way back into it. */
@Composable
private fun LeftFilm(film: FilmModel, title: Title, ways: Ways, onBack: () -> Unit) {
    val shown = film.factsOf(title)
    Following(shown)
    Column(Modifier.fillMaxSize().windowInsetsPadding(WindowInsets.safeDrawing)) {
        BackBar(null, onBack) { DevicesButton(ways.personal.playing) }
        Readable(shown) {
            val item = shown.value ?: return@Readable
            Box(Modifier.fillMaxSize().verticalScroll(rememberScrollState()), Alignment.TopCenter) {
                Column(Modifier.widthIn(max = 600.dp).padding(horizontal = BaanderTheme.pageMargin - Space.Sm)) {
                    val heading = headingOf(title, item)
                    val still = listOf("stillUrl", "backdropUrl", "posterUrl").map(item::text).firstOrNull { it.isNotEmpty() }.orEmpty()
                    // On its side a phone has little height, and the way back into the film stands below.
                    val width = LocalWindowInfo.current.containerDpSize.height * 0.8f
                    val place = Modifier.padding(Space.Sm).widthIn(max = width).fillMaxWidth().aspectRatio(16f / 9).clip(RoundedCornerShape(Radius.Lg))
                    Box(place.background(BaanderTheme.colors.muted)) { Cover(still, heading, UpperPart) }
                    Column(Modifier.padding(horizontal = Space.Sm)) { Heading(Facts(heading, lineOf(title, item))) }
                    PlayOrGoOn(item) { fromStart ->
                        if (title.isEpisode) ways.viewing.playEpisode(item, fromStart) else ways.viewing.playMovie(item, fromStart)
                    }
                    About(item.text("overview"))
                }
            }
        }
    }
}
