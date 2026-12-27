package app.baander.tv

import android.os.SystemClock
import androidx.compose.foundation.focusGroup
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusDirection
import androidx.compose.ui.focus.FocusEventModifierNode
import androidx.compose.ui.focus.FocusRequesterModifierNode
import androidx.compose.ui.focus.FocusState
import androidx.compose.ui.focus.focusProperties
import androidx.compose.ui.focus.requestFocus
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.layout.LayoutCoordinates
import androidx.compose.ui.layout.positionInRoot
import androidx.compose.ui.node.LayoutAwareModifierNode
import androidx.compose.ui.node.ModifierNodeElement
import androidx.compose.ui.platform.InspectorInfo
import androidx.compose.ui.unit.toSize
import kotlinx.coroutines.flow.collectLatest

/** Which element of a page has the focus before a person has pressed a key. */
enum class Rank {
    /** The one that the page is for, such as Play. */
    First,

    /** The one that a person reads first. */
    InOrder,

    /** One that nobody begins with, such as the ways to other pages above the rows. */
    Last,
}

/**
 * Sees to it that one element of a page has the focus: when the page opens, when Back leads to it, and when the element
 * that had the focus has gone from a list. Every element that takes the focus is a [spot] with a name of its own.
 */
@Stable
class PageFocus private constructor(private var last: String?, private var lastBounds: Rect) {
    private val spots = mutableListOf<SpotNode>()

    /** Counts what can change the answer to who gets the focus. */
    private var version by mutableIntStateOf(0)

    /** The page has to give the focus to one of its elements as soon as there is one. */
    private var isOwed = true

    /** Nobody has pressed a key here, so the focus belongs to the first element, also when that comes after others. */
    private var isUntouched = last == null
    private var lost: SpotNode? = null

    /** The page was about the element that has gone, such as "Try again", so another one takes its place. */
    private var isAnew = false

    /** Another page has been on top of this one. */
    private var wasLeft = false
    private var lostAt = 0L

    internal fun add(spot: SpotNode) {
        spots += spot
    }

    internal fun placed() {
        version++
    }

    internal fun remove(spot: SpotNode) {
        spots -= spot
        // It loses the focus with its place in the page, and not because somebody has moved on.
        val hadFocus = spot.hasFocus || (lost === spot && SystemClock.uptimeMillis() - lostAt < SAME_MOMENT)
        if (hadFocus) {
            isOwed = true
            isAnew = spot.rank == Rank.First
        }
        version++
    }

    internal fun focusChanged(spot: SpotNode) {
        // A list may have scrolled since the element got the focus.
        lastBounds = spot.bounds ?: lastBounds
        if (spot.hasFocus) {
            last = spot.name
        } else {
            lost = spot
            lostAt = SystemClock.uptimeMillis()
        }
    }

    /** Somebody has pressed a key. The focus stays where they have [moved] it. */
    fun touched(moved: Boolean) {
        isUntouched = false
        if (moved) isOwed = false
    }

    /** The focus goes to the element with this name, now or as soon as it is there. */
    fun want(name: String) {
        last = name
        isUntouched = false
        isOwed = true
        version++
    }

    /** Something else than this page has the focus from the beginning. */
    fun yield() {
        isOwed = false
        isUntouched = false
    }

    /** Where the focus goes that comes from the rail. */
    internal fun enter(): Boolean = (named(last) ?: nearest() ?: first())?.take() == true

    /** Hands the focus on for as long as the page is on top. [onNothing] is called while nothing here can take it. */
    internal suspend fun follow(onNothing: () -> Unit) {
        // Whoever goes back at once finds the page still there, without its focus.
        if (wasLeft && spots.none { it.hasFocus }) isOwed = true
        try {
            snapshotFlow { version }.collectLatest { settle(onNothing) }
        } finally {
            wasLeft = true
        }
    }

    private suspend fun settle(onNothing: () -> Unit) {
        if (!isOwed && !isUntouched) return
        // The elements have their places once this frame is over.
        withFrameNanos {}
        if (isUntouched) {
            val first = first() ?: return onNothing()
            if (first.hasFocus || first.take()) isOwed = false
            return
        }
        repeat(PATIENCE) {
            if (give(named(last))) return
            withFrameNanos {}
        }
        if (!give(nearest().takeUnless { isAnew } ?: first())) onNothing()
    }

    private fun give(spot: SpotNode?): Boolean {
        val isDone = spot != null && spot.take()
        if (isDone) isOwed = false
        return isDone
    }

    private val placedSpots get() = spots.filter { it.bounds != null }
    private fun named(name: String?) = placedSpots.firstOrNull { it.name == name }

    private fun first(): SpotNode? =
        placedSpots.minWithOrNull(compareBy({ it.rank }, { it.bounds!!.top }, { it.bounds!!.left }))

    /** What has come to where the lost one was, or stands beside that. */
    private fun nearest(): SpotNode? {
        if (lastBounds == Rect.Zero) return null
        return placedSpots.minByOrNull { (it.bounds!!.center - lastBounds.center).getDistanceSquared() }
    }

    companion object {
        /** The frames in which the rows of a page come back that Back has led to. */
        private const val PATIENCE = 10
        private const val SAME_MOMENT = 50

        operator fun invoke() = PageFocus(null, Rect.Zero)

        val Saver = Saver<PageFocus, List<Any>>(
            save = { page -> page.last?.let { listOf(it, page.lastBounds.left, page.lastBounds.top, page.lastBounds.right, page.lastBounds.bottom) } },
            restore = { (last, left, top, right, bottom) -> PageFocus(last as String, Rect(left as Float, top as Float, right as Float, bottom as Float)) },
        )
    }
}

/** The page that a [spot] belongs to. */
val LocalPageFocus = staticCompositionLocalOf<PageFocus> { error("This stands on no page of the TV.") }

/** What a key has to know of the page that is on top, wherever it is pressed. */
class TopPage {
    var focus: PageFocus? = null
    var isRailFocused by mutableStateOf(false)
}

/**
 * A page whose elements take the focus in turn. Only the one that is on [top] asks for it. [onNothing] has to find a place
 * for the focus while the page has none.
 */
@Composable
fun FocusedPage(isTop: Boolean, top: TopPage, modifier: Modifier = Modifier, onNothing: () -> Unit = {}, content: @Composable BoxScope.(PageFocus) -> Unit) {
    val focus = rememberSaveable(saver = PageFocus.Saver) { PageFocus() }
    if (isTop) {
        SideEffect { top.focus = focus }
        LaunchedEffect(focus) { focus.follow(onNothing) }
    }
    CompositionLocalProvider(LocalPageFocus provides focus) {
        // The keeper itself has chosen where it goes.
        val comesByKey = Modifier.focusProperties { onEnter = { if (requestedFocusDirection != FocusDirection.Enter) focus.enter() } }
        Box(modifier.then(comesByKey).focusGroup()) { content(focus) }
    }
}

/** An element that takes the focus, with a [name] that no other one has on its page. It stands before `clickable`. */
@Composable
fun Modifier.spot(name: String, rank: Rank = Rank.InOrder): Modifier = this then SpotElement(LocalPageFocus.current, name, rank)

private data class SpotElement(val page: PageFocus, val name: String, val rank: Rank) : ModifierNodeElement<SpotNode>() {
    override fun create() = SpotNode(page, name, rank)

    override fun update(node: SpotNode) {
        node.name = name
        node.rank = rank
    }

    override fun InspectorInfo.inspectableProperties() {
        this.name = "spot"
        properties["name"] = this@SpotElement.name
    }
}

internal class SpotNode(private val page: PageFocus, var name: String, var rank: Rank) :
    Modifier.Node(), FocusRequesterModifierNode, FocusEventModifierNode, LayoutAwareModifierNode {
    private var place: LayoutCoordinates? = null
    var hasFocus = false
        private set

    /** Null for a row that a list has made ahead and does not show yet. */
    val bounds: Rect? get() = place?.takeIf { it.isAttached }?.let { Rect(it.positionInRoot(), it.size.toSize()) }

    fun take(): Boolean = requestFocus()

    override fun onAttach() = page.add(this)

    override fun onDetach() {
        page.remove(this)
        hasFocus = false
        place = null
    }

    override fun onPlaced(coordinates: LayoutCoordinates) {
        val isNew = place == null
        place = coordinates
        if (isNew) page.placed()
    }

    override fun onFocusEvent(focusState: FocusState) {
        if (focusState.hasFocus == hasFocus) return
        hasFocus = focusState.hasFocus
        page.focusChanged(this)
    }
}
