package app.baander.design

import androidx.compose.foundation.focusGroup
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.currentCompositeKeyHashCode
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusDirection
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusProperties
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.semantics

/**
 * The controls of a page that the focus of a keyboard can come back to. Each is known by its place in the composition,
 * so one that a list makes again is the same.
 */
@Stable
class FocusPlaces internal constructor(internal var last: Long = NONE) {
    private val controls = mutableMapOf<Long, FocusRequester>()

    /** The one that has the focus now. */
    internal var current = NONE
        private set

    /** The focus is in something that lies [over] the page. */
    internal var isAbove = false

    internal fun add(place: Long, control: FocusRequester) {
        controls[place] = control
    }

    internal fun remove(place: Long, control: FocusRequester) {
        controls.remove(place, control)
        if (current == place) current = NONE
    }

    internal fun focusChanged(place: Long, hasFocus: Boolean) {
        if (hasFocus) last = place
        if (hasFocus) current = place else if (current == place) current = NONE
    }

    internal fun giveTo(place: Long): Boolean = controls[place]?.requestFocus() == true

    internal companion object {
        const val NONE = 0L

        val Saver = Saver<FocusPlaces, Long>({ it.last }, ::FocusPlaces)
    }
}

private val LocalFocusPlaces = staticCompositionLocalOf<FocusPlaces?> { null }

/** Marks a control that opens something, for the way back. It stands before `clickable`. */
@Composable
fun Modifier.returnsHere(): Modifier {
    val places = LocalFocusPlaces.current ?: return this
    val place = currentCompositeKeyHashCode
    val control = remember { FocusRequester() }
    DisposableEffect(places, place) {
        places.add(place, control)
        onDispose { places.remove(place, control) }
    }
    return focusRequester(control).onFocusChanged { places.focusChanged(place, it.isFocused) }
}

/** The frames in which the rows of a page come back that Back has led to. */
private const val PATIENCE = 10

/**
 * One of the pages that take each other's place. If the page before it [hadFocus], somebody uses keys: the first control
 * of this one gets the focus, or on the way back the one that had it here. A page can also give it to something itself.
 */
@Composable
fun FocusedInTurn(hadFocus: () -> Boolean, modifier: Modifier = Modifier, content: @Composable BoxScope.() -> Unit) {
    val places = rememberSaveable(saver = FocusPlaces.Saver) { FocusPlaces() }
    val focus = remember { FocusRequester() }
    val input = LocalInputModeManager.current
    var hasFocus by remember { mutableStateOf(false) }
    LaunchedEffect(places) {
        if (input.inputMode != InputMode.Keyboard || !hadFocus()) return@LaunchedEffect
        val last = places.last
        repeat(if (last == FocusPlaces.NONE) 1 else PATIENCE) {
            withFrameNanos {}
            if (places.giveTo(last)) return@LaunchedEffect
        }
        if (!hasFocus) focus.requestFocus()
    }
    val group = modifier.focusRequester(focus).onFocusChanged { hasFocus = it.hasFocus }.focusGroup()
    CompositionLocalProvider(LocalFocusPlaces provides places) { Box(group, content = content) }
}

/**
 * A control that goes once it [isThere] no longer, with what belongs to it. While it has the focus it stays until the next one has that.
 * Otherwise the keyboard would begin again at the top of the page. The control takes the modifier.
 */
@Composable
fun HandsFocusOn(isThere: Boolean, content: @Composable (Modifier) -> Unit) {
    var hasFocus by remember { mutableStateOf(false) }
    if (!isThere && !hasFocus) return
    val focus = LocalFocusManager.current
    LaunchedEffect(isThere) {
        if (isThere) return@LaunchedEffect
        // Another control can come with this change.
        withFrameNanos {}
        if (!focus.moveFocus(FocusDirection.Next)) focus.clearFocus()
    }
    content(Modifier.onFocusChanged { hasFocus = it.isFocused })
}

/** A page and what [isOpen] over it. When that closes with the focus, the control that had it before gets it back. */
@Composable
fun FocusReturns(isOpen: Boolean, modifier: Modifier = Modifier, content: @Composable BoxScope.() -> Unit) {
    val places = remember { FocusPlaces() }
    var before by remember { mutableStateOf(FocusPlaces.NONE) }
    // Asked while what was open is still there.
    val isOwed = remember(isOpen) { !isOpen && places.isAbove }
    // An effect without a coroutine comes before those of what opens, which take the focus away.
    DisposableEffect(isOpen) {
        if (isOpen) before = places.current
        onDispose {}
    }
    LaunchedEffect(isOpen) { if (isOwed) places.giveTo(before) }
    CompositionLocalProvider(LocalFocusPlaces provides places) { Box(modifier, content = content) }
}

/**
 * A part of a window that lies under something else while it [isCovered]. The Tab key and the arrows pass it by then,
 * because nobody would see the focus there. A screen reader leaves out what is covered by itself, and reads the rest as
 * a whole.
 */
@Composable
fun Modifier.below(isCovered: Boolean): Modifier {
    val covered by rememberUpdatedState(isCovered)
    return focusProperties { onEnter = { if (covered) cancelFocusChange() } }.focusGroup().semantics { isTraversalGroup = true }
}

/**
 * Something that lies over a part of its window. It takes the focus when it opens, unless a finger has opened it, and a
 * screen reader reads it as a whole.
 */
@Composable
fun Modifier.over(): Modifier {
    val focus = remember { FocusRequester() }
    val input = LocalInputModeManager.current
    val places = LocalFocusPlaces.current
    LaunchedEffect(focus) {
        if (input.inputMode != InputMode.Keyboard) return@LaunchedEffect
        // A list has its rows once this frame is over.
        withFrameNanos {}
        focus.requestFocus()
    }
    return focusRequester(focus)
        .onFocusChanged { places?.isAbove = it.hasFocus }
        .focusGroup()
        .semantics { isTraversalGroup = true }
}
