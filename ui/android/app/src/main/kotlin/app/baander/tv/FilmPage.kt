package app.baander.tv

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEvent
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.onPreviewKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import app.baander.FilmPicture
import app.baander.Personal
import app.baander.R
import app.baander.core.WhileSeen
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.Notice
import app.baander.design.Question
import app.baander.design.RadioRow
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Tv
import app.baander.design.Well
import app.baander.library.Ways
import app.baander.viewing.Choices
import app.baander.viewing.FilmWindow
import app.baander.viewing.PictureFrame
import app.baander.viewing.Position
import app.baander.viewing.Scene
import app.baander.viewing.UpNext
import app.baander.viewing.Video
import app.baander.viewing.factsOf
import app.baander.viewing.heightOf
import app.baander.viewing.rememberControlsTime
import app.baander.viewing.rememberNotice
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.delay

/** What a remote does with the controls that lie over the picture. */
@Stable
private class Controls(private val focus: PageFocus) {
    /** They are there when a film begins, so that a person sees what it is. */
    var isShown by mutableStateOf(true)
        private set

    /** Counts the keys, each of which keeps them there. */
    var keys by mutableIntStateOf(0)
        private set

    /** A button that stands alone over the picture has the focus, and takes OK. */
    var isBesideFocused = false

    fun show(place: String) {
        isShown = true
        focus.want(place)
    }

    fun hide() {
        isShown = false
    }

    fun touch() {
        keys++
    }
}

/**
 * The film on the whole screen. While nothing lies over it the arrows seek and OK pauses, and each key brings the title
 * and one console, which go away by themselves. Back takes them away, and then ends the film.
 */
@Composable
fun FilmPage(personal: Personal, household: HouseholdModel, top: TopPage, picture: FilmPicture) {
    val film = personal.film
    val video = film.video ?: return
    WhileSeen(film) { film.followPosition() }
    WhileSeen(film) { film.followLength() }
    FilmWindow(plays = video.plays, fills = false)
    var choices by remember { mutableStateOf<Choices?>(null) }
    val leave = { household.tell("members.leavePlayer") }
    val scene = Scene(film, video, factsOf(film, video), Ways(personal) {}, leave, choices, { choices = it }, onTurn = {})
    FocusedPage(isTop = true, top, Modifier.fillMaxSize()) { focus ->
        val controls = remember { Controls(focus) }
        val beside = if (video.nextEpisode != null) "cancel" else if (video.canSkipIntro) "skip" else null
        FollowFilm(video, controls, beside, focus, choices, onChoose = { choices = it })
        var covered by remember { mutableStateOf(0.dp) }
        Box(Modifier.fillMaxSize().onPreviewKeyEvent { pressed(it, scene, controls) }) {
            PictureFrame(scene, Modifier.fillMaxSize()) { picture(Modifier.fillMaxSize(), covered) }
            when {
                video.hasFailed -> Failed(scene)
                choices != null -> ChoicesPanel(scene, Modifier.align(Alignment.CenterEnd))
                else -> {
                    if (!controls.isShown) {
                        val press = Modifier.spot("picture", Rank.Last).clickable(null, null, onClickLabel = stringResource(R.string.film_controls), onClick = film::playOrPause)
                        Box(Modifier.fillMaxSize().then(press).semantics { contentDescription = scene.facts.heading })
                    }
                    Bar(controls, -1, Modifier.align(Alignment.TopCenter)) { TitleBar(scene, household.together.warning) }
                    Column(Modifier.align(Alignment.BottomCenter).fillMaxWidth().heightOf { covered = it }) {
                        Beside(scene, Modifier.align(Alignment.End).onFocusChanged { controls.isBesideFocused = it.hasFocus })
                        Bar(controls, 1) { Console(scene) }
                    }
                }
            }
            Told(personal.news, Modifier.align(Alignment.TopCenter).padding(top = Tv.SafeAreaVertical).width(480.dp))
        }
        BackHandler {
            when {
                choices != null -> choices = null
                controls.isShown && !video.hasFailed -> controls.hide()
                else -> leave()
            }
        }
    }
    if (video.question.isNotEmpty()) {
        Question(stringResource(R.string.film_ask_title), video.question, stringResource(R.string.play), film::playAnyway, stringResource(R.string.not_now), leave)
    }
}

/** Shows and hides the [controls] with what becomes of the film, and gives the focus to what is new. */
@Composable
private fun FollowFilm(video: Video, controls: Controls, beside: String?, focus: PageFocus, choices: Choices?, onChoose: (Choices?) -> Unit) {
    val time = rememberControlsTime()
    val stays = !video.plays || choices != null || time == null
    LaunchedEffect(controls.isShown, controls.keys, stays) {
        if (!controls.isShown || stays) return@LaunchedEffect
        delay(time)
        controls.hide()
    }
    LaunchedEffect(controls.isShown) { if (!controls.isShown) focus.want(beside ?: "picture") }
    // Whoever paused it, here or on a phone, sees where it stands.
    LaunchedEffect(video.plays) { if (!video.plays && !video.hasFailed && !controls.isShown) controls.show(beside ?: "toggle") }
    LaunchedEffect(beside) {
        if (beside == "cancel") onChoose(null)
        // A person who is among the controls stays there, and finds the way to skip above them.
        if (beside == "cancel" || (beside != null && !controls.isShown)) focus.want(beside)
    }
    var before by remember { mutableStateOf<Choices?>(null) }
    LaunchedEffect(choices) {
        val left = before.takeIf { choices == null && beside != "cancel" }
        if (left != null) controls.show(placeOf(left))
        before = choices
    }
    var hadFailed by remember { mutableStateOf(false) }
    LaunchedEffect(video.hasFailed) {
        if (video.hasFailed) focus.want("again") else if (hadFailed) controls.show("toggle")
        hadFailed = video.hasFailed
    }
}

/** The keys that work on the picture. The rest go to what has the focus. */
private fun pressed(event: KeyEvent, scene: Scene, controls: Controls): Boolean {
    val isDown = event.type == KeyEventType.KeyDown
    if (isDown) controls.touch()
    // Held, it would press the button that has the focus by then as well.
    if (event.isOk && event.nativeKeyEvent.repeatCount > 0) return true
    if (controls.isShown || scene.choices != null || scene.video.hasFailed) return false
    when (event.key) {
        Key.DirectionLeft, Key.DirectionRight -> if (isDown) {
            scene.film.move(if (event.key == Key.DirectionLeft) -STEP else STEP)
            controls.show("position")
        }
        Key.DirectionUp, Key.DirectionDown -> if (isDown) controls.show("toggle")
        else -> {
            if (!event.isOk || controls.isBesideFocused) return false
            if (isDown) {
                scene.film.playOrPause()
                controls.show("toggle")
            }
        }
    }
    return true
}

private val STEP = 10.seconds

private val KeyEvent.isOk get() = key == Key.DirectionCenter || key == Key.Enter || key == Key.NumPadEnter

/** The position itself does nothing with OK, which pauses and plays there as it does on the picture. */
internal fun Modifier.onOk(action: () -> Unit) = onKeyEvent { event ->
    if (event.isOk && event.type == KeyEventType.KeyDown && event.nativeKeyEvent.repeatCount == 0) action()
    event.isOk
}

/** A part of the controls, at the upper edge with -1 for [side] and at the lower one with 1. */
@Composable
private fun Bar(controls: Controls, side: Int, modifier: Modifier = Modifier, content: @Composable () -> Unit) = AnimatedVisibility(
    controls.isShown,
    modifier,
    slideInVertically(tween(MOTION, easing = EaseOut)) { it * side } + fadeIn(tween(MOTION, easing = EaseOut)),
    slideOutVertically(tween(MOTION, easing = EaseOut)) { it * side } + fadeOut(tween(MOTION, easing = EaseOut)),
) { content() }

private const val MOTION = 120

@Composable
private fun TitleBar(scene: Scene, warning: String) = Column(
    Modifier.fillMaxWidth().background(BaanderTheme.colors.card).padding(Tv.SafeAreaHorizontal, Tv.SafeAreaVertical, Tv.SafeAreaHorizontal, 14.dp),
) {
    Text(scene.facts.heading, TextRole.Title, cut = true, heading = true)
    for (line in listOf(scene.facts.line, warning).filter { it.isNotEmpty() }) {
        Text(line, TextRole.BodySm, Modifier.padding(top = 2.dp), BaanderTheme.colors.mutedForeground, cut = true)
    }
}

@Composable
private fun Console(scene: Scene) = Column(
    Modifier.fillMaxWidth().background(BaanderTheme.colors.card).padding(Tv.SafeAreaHorizontal, 14.dp, Tv.SafeAreaHorizontal, Tv.SafeAreaVertical),
    Arrangement.spacedBy(12.dp),
) {
    Well(Modifier.fillMaxWidth()) { Position(scene, Modifier.padding(horizontal = 16.dp).onOk(scene.film::playOrPause).spot("position")) }
    Row(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
        val plays = scene.video.plays
        val neighbours = scene.facts.neighbours
        val play = Modifier.spot("toggle", Rank.First)
        Button(stringResource(if (plays) R.string.tv_pause else R.string.play), scene.film::playOrPause, play, ButtonKind.Primary, if (plays) Lucide.Pause else Lucide.Play)
        neighbours.previous?.let { episode ->
            IconButton(Lucide.SkipBack, stringResource(R.string.film_previous), { scene.ways.viewing.playEpisode(episode) }, Modifier.spot("previous"))
        }
        neighbours.following.firstOrNull()?.let { episode ->
            IconButton(Lucide.SkipForward, stringResource(R.string.film_next), { scene.ways.viewing.playEpisode(episode) }, Modifier.spot("next"))
        }
        Spacer(Modifier.weight(1f))
        IconButton(Lucide.Captions, stringResource(R.string.film_tracks), { scene.onChoose(Choices.Tracks) }, Modifier.spot(placeOf(Choices.Tracks)))
        IconButton(Lucide.Settings, stringResource(R.string.film_quality), { scene.onChoose(Choices.Quality) }, Modifier.spot(placeOf(Choices.Quality)))
    }
}

/** The button that opens these choices, and has the focus again when they are left. */
private fun placeOf(choices: Choices) = if (choices == Choices.Tracks) "tracks" else "quality"

/** What stands over the picture also without the controls: news, and what can be done only now. */
@Composable
private fun Beside(scene: Scene, modifier: Modifier) {
    val video = scene.video
    val notice = rememberNotice(video.notice)
    val next = video.nextEpisode
    if (notice.isEmpty() && next == null && !video.canSkipIntro) return
    Column(modifier.padding(Tv.SafeAreaHorizontal, Tv.SafeAreaVertical).widthIn(max = 400.dp), Arrangement.spacedBy(12.dp), Alignment.End) {
        if (notice.isNotEmpty()) Notice(notice)
        if (next != null) UpNext(next, scene.film::cancelCountdown, button = Modifier.spot("cancel"))
        else if (video.canSkipIntro) Button(stringResource(R.string.film_skip_intro), scene.film::skipIntro, Modifier.spot("skip"), icon = Lucide.SkipForward)
    }
}

@Composable
private fun Failed(scene: Scene) = Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background.copy(alpha = 0.82f))) {
    Centered {
        Text(stringResource(R.string.tv_film_failed), TextRole.TitleLg, heading = true)
        Refusal(scene.video.error, Modifier.widthIn(max = 560.dp))
        Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            Button(stringResource(R.string.try_again), scene.film::retry, Modifier.spot("again", Rank.First), ButtonKind.Primary)
            Button(stringResource(R.string.back), scene.onBack, Modifier.spot("back"))
        }
    }
}

/** The sound and the subtitles, or the qualities. */
@Composable
private fun ChoicesPanel(scene: Scene, modifier: Modifier) {
    val video = scene.video
    val isTracks = scene.choices == Choices.Tracks
    val title = stringResource(if (isTracks) R.string.film_tracks else R.string.film_quality)
    val focus = LocalPageFocus.current
    LaunchedEffect(isTracks) { focus.want(if (isTracks) "sound ${video.audioTrack}" else "quality ${video.quality}") }
    Column(
        modifier
            .width(360.dp + Tv.SafeAreaHorizontal)
            .fillMaxHeight()
            .background(BaanderTheme.colors.card)
            .semantics { paneTitle = title }
            .verticalScroll(rememberScrollState())
            .padding(16.dp, Tv.SafeAreaVertical, Tv.SafeAreaHorizontal, Tv.SafeAreaVertical),
    ) {
        Text(title, TextRole.Title, Modifier.padding(start = 12.dp, bottom = 8.dp), heading = true)
        if (isTracks) {
            val noSubtitles = Video.Choice("", stringResource(R.string.off))
            Options("sound", video.audioTracks, video.audioTrack, scene.film::selectAudio, stringResource(R.string.film_sound))
            Options("subtitles", listOf(noSubtitles) + video.subtitleTracks, video.subtitleTrack, scene.film::selectSubtitle, stringResource(R.string.film_subtitles))
        } else {
            Options("quality", video.qualities, video.quality, scene.film::selectQuality, chosenText = video.delivery)
        }
    }
}

@Composable
private fun Options(kind: String, options: List<Video.Choice>, chosen: String, onChoose: (String) -> Unit, title: String? = null, chosenText: String = "") {
    if (options.isEmpty()) return
    if (title != null) Text(title, TextRole.BodySm, Modifier.padding(start = 12.dp, top = 12.dp, bottom = 4.dp), BaanderTheme.colors.mutedForeground, weight = 600, heading = true)
    Column(Modifier.selectableGroup()) {
        for (option in options) {
            val isChosen = option.key == chosen
            val place = Modifier.spot("$kind ${option.key}", if (isChosen) Rank.First else Rank.InOrder)
            RadioRow(option.label, isChosen, { if (!isChosen) onChoose(option.key) }, place, chosenText.takeIf { isChosen && it.isNotEmpty() })
        }
    }
}
