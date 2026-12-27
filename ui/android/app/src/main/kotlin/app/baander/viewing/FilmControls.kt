package app.baander.viewing

import android.view.accessibility.AccessibilityManager
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalAccessibilityManager
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.Notice
import app.baander.design.PlayButton
import app.baander.design.RadioRow
import app.baander.design.Radius
import app.baander.design.SeekBar
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Well
import app.baander.design.over
import app.baander.library.dotted
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.delay

/** What a person can choose for a film. */
internal enum class Choices { Tracks, Quality, Device }

/** The picture, and in the middle of it why it stands still. */
@Composable
internal fun PictureFrame(scene: Scene, modifier: Modifier, picture: @Composable BoxScope.() -> Unit) = Box(modifier.background(Color.Black), Alignment.Center) {
    picture()
    val video = scene.video
    val isWaiting = video.plays && (video.waiting || video.reconnecting)
    var isNoticed by remember { mutableStateOf(false) }
    LaunchedEffect(isWaiting) {
        // Every jump waits for a moment.
        if (isWaiting) delay(500)
        isNoticed = isWaiting
    }
    if (isNoticed) {
        Text(
            stringResource(if (video.reconnecting) R.string.film_reconnecting else R.string.film_loading),
            TextRole.BodySm,
            Modifier.background(BaanderTheme.colors.card, RoundedCornerShape(Radius.Md)).padding(horizontal = 12.dp, vertical = 8.dp),
        )
    }
}

@Composable
internal fun Position(scene: Scene, modifier: Modifier) =
    SeekBar(scene.film.position, scene.film.length, scene.film::seek, modifier, loaded = scene.film.loaded)

@Composable
internal fun Transport(scene: Scene) {
    val isEpisode = scene.facts.isEpisode
    val spacing = if (isEpisode) Arrangement.SpaceBetween else Arrangement.SpaceEvenly
    Row(Modifier.fillMaxWidth().padding(vertical = 4.dp), spacing, Alignment.CenterVertically) {
        BackwardButton(scene)
        if (isEpisode) {
            val previous = scene.facts.neighbours.previous
            IconButton(Lucide.SkipBack, stringResource(R.string.film_previous), { previous?.let { scene.ways.viewing.playEpisode(it) } }, enabled = previous != null)
        }
        PlayButton(scene.video.plays, scene.film::playOrPause)
        if (isEpisode) NextButton(scene)
        ForwardButton(scene)
    }
}

@Composable
internal fun NextButton(scene: Scene) {
    val next = scene.facts.neighbours.following.firstOrNull()
    IconButton(Lucide.SkipForward, stringResource(R.string.film_next), { next?.let { scene.ways.viewing.playEpisode(it) } }, enabled = next != null)
}

@Composable
private fun BackwardButton(scene: Scene) = IconButton(Lucide.RotateCcw, stringResource(R.string.film_backward), { scene.film.move(-STEP) })

@Composable
private fun ForwardButton(scene: Scene) = IconButton(Lucide.RotateCw, stringResource(R.string.film_forward), { scene.film.move(STEP) })

/** How far one press jumps. */
internal val STEP = 10.seconds

/** A part of the controls over the picture, at the upper edge with -1 for [side] and at the lower one with 1. */
@Composable
internal fun ControlsBar(isShown: Boolean, side: Int, modifier: Modifier = Modifier, content: @Composable () -> Unit) = AnimatedVisibility(
    isShown,
    modifier,
    slideInVertically(tween(MOTION, easing = EaseOut)) { it * side } + fadeIn(tween(MOTION, easing = EaseOut)),
    slideOutVertically(tween(MOTION, easing = EaseOut)) { it * side } + fadeOut(tween(MOTION, easing = EaseOut)),
) { content() }

private const val MOTION = 120

@Composable
internal fun ChoicesButtons(scene: Scene) {
    val button = @Composable { icon: Lucide, name: Int, choices: Choices ->
        val isOpen = scene.choices == choices
        IconButton(icon, stringResource(name), { scene.onChoose(if (isOpen) null else choices) }, on = isOpen)
    }
    button(Lucide.Captions, R.string.film_tracks, Choices.Tracks)
    button(Lucide.Settings, R.string.film_quality, Choices.Quality)
}

/** The controls in one line, or in two where that would leave the position too little room. */
@Composable
internal fun Console(scene: Scene, end: @Composable RowScope.() -> Unit) = BoxWithConstraints {
    val main = @Composable {
        Row(verticalAlignment = Alignment.CenterVertically) {
            BackwardButton(scene)
            PlayButton(scene.video.plays, scene.film::playOrPause)
            ForwardButton(scene)
        }
    }
    val position = @Composable { modifier: Modifier -> Well(modifier) { Position(scene, Modifier.padding(horizontal = 16.dp)) } }
    if (maxWidth >= 600.dp) {
        Row(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
            main()
            position(Modifier.weight(1f))
            Row(content = end)
        }
    } else {
        Column {
            position(Modifier.fillMaxWidth())
            Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                main()
                Row(content = end)
            }
        }
    }
}

@Composable
internal fun tracksText(video: Video): String {
    val sound = video.audioTracks.firstOrNull { it.key == video.audioTrack }?.label.orEmpty()
    val subtitles = video.subtitleTracks.firstOrNull { it.key == video.subtitleTrack }?.label
    val subtitlesText = if (subtitles == null) stringResource(R.string.film_no_subtitles) else stringResource(R.string.film_subtitles_named, subtitles)
    return if (sound.isEmpty()) subtitlesText else "$sound · $subtitlesText"
}

internal fun qualityText(video: Video): String =
    dotted(video.qualities.firstOrNull { it.key == video.quality }?.label.orEmpty(), video.delivery)

/** The sound and the subtitles, or the qualities, over a part of the page. */
@Composable
internal fun ChoicesOver(scene: Scene, modifier: Modifier) {
    val choices = scene.choices?.takeIf { it != Choices.Device } ?: return
    val video = scene.video
    val title = stringResource(if (choices == Choices.Tracks) R.string.film_tracks else R.string.film_quality)
    Column(
        modifier
            .over()
            .background(BaanderTheme.colors.card)
            // A press beside an option is not one on the page below.
            .pointerInput(Unit) { detectTapGestures {} }
            .semantics { paneTitle = title }
            .windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.End)),
    ) {
        Row(Modifier.fillMaxWidth().heightIn(min = 52.dp).padding(start = 16.dp, end = 8.dp), Arrangement.spacedBy(4.dp), Alignment.CenterVertically) {
            Text(title, TextRole.Subtitle, Modifier.weight(1f), heading = true)
            IconButton(Lucide.X, stringResource(R.string.close), { scene.onChoose(null) })
        }
        Column(
            Modifier
                .weight(1f)
                .verticalScroll(rememberScrollState())
                .padding(start = 8.dp, end = 8.dp, bottom = 16.dp)
                .windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Bottom)),
        ) {
            if (choices == Choices.Tracks) {
                val noSubtitles = Video.Choice("", stringResource(R.string.off))
                Options(video.audioTracks, video.audioTrack, scene.film::selectAudio, stringResource(R.string.film_sound))
                Options(listOf(noSubtitles) + video.subtitleTracks, video.subtitleTrack, scene.film::selectSubtitle, stringResource(R.string.film_subtitles))
            } else {
                Options(video.qualities, video.quality, scene.film::selectQuality, chosenText = video.delivery)
            }
        }
    }
}

@Composable
private fun Options(options: List<Video.Choice>, chosen: String, onChoose: (String) -> Unit, title: String? = null, chosenText: String = "") {
    if (options.isEmpty()) return
    if (title != null) {
        Text(title, TextRole.BodySm, Modifier.padding(start = 12.dp, top = 12.dp, end = 12.dp, bottom = 4.dp), BaanderTheme.colors.mutedForeground, weight = 600, heading = true)
    }
    Column(Modifier.selectableGroup()) {
        for (option in options) {
            val isChosen = option.key == chosen
            RadioRow(option.label, isChosen, { if (!isChosen) onChoose(option.key) }, subtitle = chosenText.takeIf { isChosen && it.isNotEmpty() })
        }
    }
}

/** What the person should know now or can do only now. */
@Composable
internal fun News(scene: Scene, modifier: Modifier) {
    val video = scene.video
    val notice = noticeOf(scene.film)
    val next = video.nextEpisode
    if (!video.hasFailed && notice.isEmpty() && next == null && !video.canSkipIntro) return
    Column(modifier, Arrangement.spacedBy(8.dp), Alignment.End) {
        if (notice.isNotEmpty()) Notice(notice)
        when {
            video.hasFailed -> Notice(video.error, isError = true, action = stringResource(R.string.try_again), onAction = scene.film::retry)
            next != null -> UpNext(next, scene.film::cancelCountdown)
            video.canSkipIntro -> Button(stringResource(R.string.film_skip_intro), scene.film::skipIntro, icon = Lucide.SkipForward)
        }
    }
}

/** The notice of the [film], for as long as a person needs to read it. */
@Composable
internal fun noticeOf(film: FilmModel): String {
    val notice = film.notice
    val time = LocalAccessibilityManager.current?.calculateRecommendedTimeoutMillis(8_000, containsText = true) ?: 8_000
    LaunchedEffect(notice) {
        delay(time)
        film.dismissNotice()
    }
    return notice
}

/** The episode that begins by itself, with a [button] that says no to it. */
@Composable
internal fun UpNext(next: Video.NextEpisode, onCancel: () -> Unit, modifier: Modifier = Modifier, button: Modifier = Modifier) {
    val colors = BaanderTheme.colors
    val shape = RoundedCornerShape(Radius.Lg)
    Row(
        modifier.fillMaxWidth().background(colors.card, shape).border(1.dp, colors.border, shape).padding(start = 16.dp, top = 8.dp, end = 8.dp, bottom = 8.dp),
        Arrangement.spacedBy(Space.Sm),
        Alignment.CenterVertically,
    ) {
        Column(Modifier.weight(1f)) {
            // A screen reader says it once, and not each second.
            Text(stringResource(R.string.film_up_next, next.title), TextRole.BodySm, Modifier.semantics { liveRegion = LiveRegionMode.Polite })
            Text(stringResource(R.string.film_starts_in, next.seconds), TextRole.BodySm, color = colors.mutedForeground)
        }
        Button(stringResource(R.string.cancel), onCancel, button)
    }
}

/** How long the controls stay over the picture, or null while a screen reader is on, for which they always do. */
@Composable
internal fun rememberControlsTime(): Long? {
    val android = LocalContext.current.getSystemService(AccessibilityManager::class.java)
    if (android.isTouchExplorationEnabled) return null
    return LocalAccessibilityManager.current?.calculateRecommendedTimeoutMillis(4_000, containsIcons = true, containsControls = true) ?: 4_000
}
