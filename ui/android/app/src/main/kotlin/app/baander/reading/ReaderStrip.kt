package app.baander.reading

import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.AnimationState
import androidx.compose.animation.core.DecayAnimationSpec
import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.VectorConverter
import androidx.compose.animation.core.animateDecay
import androidx.compose.animation.core.tween
import androidx.compose.animation.rememberSplineBasedDecay
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.MotionDurationScale
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.ScrollAxisRange
import androidx.compose.ui.semantics.scrollBy
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.verticalScrollAxisRange
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.Velocity
import app.baander.design.BaanderTheme
import app.baander.design.below
import kotlin.math.abs
import kotlin.math.roundToInt
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** So long a place is told later than the one before it, in milliseconds, while a finger or its throw moves the pages. */
private const val TOLD_EVERY = 100L

/**
 * Where the window stands in the strip of all pages, in pixels. A finger and its throw move it here, with the physics of every
 * list of Android, and the client core hears where it is. When the core itself goes somewhere, this follows.
 */
@Stable
internal class StripScroll(private val model: ReaderModel, private val scope: CoroutineScope, private val decay: DecayAnimationSpec<Float>, private val density: Float) {
    var at by mutableStateOf(Offset.Zero)
        private set

    /** How far it can go to the right and down. */
    var room by mutableStateOf(Offset.Zero)
        private set
    private var moving: Job? = null
    private var obeyed = -1

    /** The place that the core has yet to hear of. Those that the core has ordered are none. */
    private val untold = MutableStateFlow<Offset?>(null)

    suspend fun tellPlaces() = untold.filterNotNull().collect {
        tell(it)
        delay(TOLD_EVERY)
    }

    private fun tell(place: Offset) {
        untold.compareAndSet(place, null)
        model.scrolled(place.x / density, place.y / density)
    }

    /** The core says how large the [strip] is, and where a [window] of this size has to stand once its orders have grown. */
    fun follow(strip: Reader.Scroll, window: IntSize, settles: Boolean) {
        room = Offset(maxOf(0f, strip.width * density - window.width), maxOf(0f, strip.height * density - window.height))
        if (strip.orders == obeyed) return
        val isFirst = obeyed < 0
        obeyed = strip.orders
        stop()
        untold.value = null
        val target = Offset(strip.left, strip.top) * density
        if (isFirst || !settles) at = target else moving = scope.launch { Animatable(at, Offset.VectorConverter).animateTo(target, tween(120, easing = EaseOut)) { at = value } }
    }

    private fun goTo(place: Offset): Boolean {
        val reached = Offset(place.x.coerceIn(0f, room.x), place.y.coerceIn(0f, room.y))
        if (reached == at) return false
        at = reached
        untold.value = reached
        return true
    }

    /** Moves the pages with a finger that went [by] so much. */
    fun drag(by: Offset) = goTo(at - by)

    /** The finger has let go of the pages at this [speed]. */
    fun fling(speed: Velocity) {
        val length = Offset(if (room.x > 0) speed.x else 0f, speed.y)
        val pace = length.getDistance()
        if (pace < 1) return
        val direction = length / pace
        moving = scope.launch {
            // As in a list, where the setting "Remove animations" leaves a throw as it is.
            withContext(FullMotion) {
                var gone = 0f
                AnimationState(0f, pace).animateDecay(decay) {
                    val step = value - gone
                    gone = value
                    if (step != 0f && !drag(direction * step)) cancelAnimation()
                }
            }
        }
    }

    /** Ends a throw, and says whether there was one. */
    fun stop(): Boolean {
        val wasMoving = moving?.isActive == true
        moving?.cancel()
        moving = null
        untold.value?.let(::tell)
        return wasMoving
    }

    private object FullMotion : MotionDurationScale {
        override val scaleFactor = 1f
    }
}

@Composable
internal fun rememberStripScroll(model: ReaderModel): StripScroll {
    val scope = rememberCoroutineScope()
    val decay = rememberSplineBasedDecay<Float>()
    val density = LocalDensity.current.density
    val scroll = remember(model, density) { StripScroll(model, scope, decay, density) }
    LaunchedEffect(scroll) { scroll.tellPlaces() }
    return scroll
}

/** All pages one below the other. Those in sight and a few around them are there, and the window moves over them without a new layout. */
@Composable
internal fun StripOfPages(model: ReaderModel, strip: Reader.Scroll, scroll: StripScroll, onOpen: (key: String) -> Unit) {
    val reader = model.reader
    val pixels = LocalDensity.current.density
    val border = BaanderTheme.colors.border
    var window by remember { mutableStateOf(IntSize.Zero) }
    LaunchedEffect(scroll, strip, window) { if (window != IntSize.Zero) scroll.follow(strip, window, reader.settles) }
    Layout(
        content = {
            for (sheet in reader.sheets) {
                key(sheet.key) {
                    // The core says all of them anew several times in a second, and most are as they were.
                    val page = remember(sheet.pages.first()) { sheet.pages.first() }
                    PageOfSheet(model, page, isShown = sheet.side == 0, sheet.sizeIn(pixels), Modifier.readAsPart(page.page).below(sheet.side != 0), onOpen)
                }
            }
        },
        Modifier
            .onSizeChanged { window = it }
            .semantics {
                verticalScrollAxisRange = ScrollAxisRange({ scroll.at.y }, { scroll.room.y })
                scrollBy { x, y -> scroll.drag(Offset(-x, -y)) }
            }
            // Enlarged pages are wider than the window, which ends at a panel.
            .clipToBounds()
            .graphicsLayer {
                translationX = -scroll.at.x.roundToInt().toFloat()
                translationY = -scroll.at.y.roundToInt().toFloat()
            }
            .drawBehind {
                for (sheet in reader.sheets) {
                    val place = sheet.placeIn(pixels)
                    drawRect(border, place.topLeft - Offset(0.5f, 0.5f), Size(place.width + 1, place.height + 1), style = Stroke(1f))
                }
            },
    ) { pages, room ->
        val drawn = pages.zip(reader.sheets) { page, sheet -> page.measure(roomFor(sheet.sizeIn(pixels))) }
        layout(room.maxWidth, room.maxHeight) {
            for ((page, sheet) in drawn.zip(reader.sheets)) sheet.placeIn(pixels).let { page.place(it.left.roundToInt(), it.top.roundToInt()) }
        }
    }
}

/** At whole pixels, as a page that is turned. */
private fun Reader.Sheet.placeIn(density: Float): Rect {
    val corner = Offset((left * density).roundToInt().toFloat(), (top * density).roundToInt().toFloat())
    return Rect(corner, Size((width * density).roundToInt().toFloat(), (height * density).roundToInt().toFloat()))
}

private fun Reader.Sheet.sizeIn(density: Float) = placeIn(density).size.let { IntSize(it.width.roundToInt(), it.height.roundToInt()) }

/** A finger that has gone [by] so much moves the pages, when they can go that way. */
internal fun StripScroll.isDrag(by: Offset, slop: Float) = abs(by.y) > slop && room.y > 0 || abs(by.x) > slop && room.x > 0
