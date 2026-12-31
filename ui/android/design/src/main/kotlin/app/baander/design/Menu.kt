package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.PressInteraction
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.IntrinsicSize
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.State
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.dropShadow
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.isSpecified
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shape
import androidx.compose.ui.graphics.shadow.Shadow
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEvent
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.isShiftPressed
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onPreviewKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.layout.LayoutCoordinates
import androidx.compose.ui.layout.onPlaced
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.DpOffset
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.round
import androidx.compose.ui.window.Popup
import androidx.compose.ui.window.PopupPositionProvider
import androidx.compose.ui.window.PopupProperties
import kotlinx.coroutines.flow.filterIsInstance

/** An entry of a context menu. At most three entries of a menu have an icon, one that removes something included. */
@Immutable
class MenuItem(val label: String, val icon: Lucide? = null, val isDestructive: Boolean = false, val onClick: () -> Unit)

/** The menu of one item on a page, which opens where the item is pressed. */
internal class ItemMenu(private val items: State<(@Composable () -> List<MenuItem>)?>) {
    /** The place of a finger that presses the item now. */
    var press = Offset.Unspecified
    var place: LayoutCoordinates? = null
    private var openAt by mutableStateOf<IntOffset?>(null)

    /** Opens under the finger, or in the middle of the item for a key and for a screen reader. */
    fun open() {
        val place = place ?: return
        val at = if (press.isSpecified) press else Offset(place.size.width / 2f, place.size.height / 2f)
        openAt = place.localToWindow(at).round()
    }

    @Composable
    fun Show() {
        val at = openAt ?: return
        val items = items.value?.invoke().orEmpty()
        val density = LocalDensity.current
        Popup(
            remember(at, density) { MenuPosition(at, density) },
            onDismissRequest = { openAt = null },
            // The window is larger than the menu by the shadow, which may lie outside the screen.
            PopupProperties(focusable = true, clippingEnabled = false),
        ) {
            MenuSurface(items, Modifier.padding(ShadowRoom), onDone = { openAt = null })
        }
    }
}

@Composable
internal fun rememberItemMenu(items: (@Composable () -> List<MenuItem>)?): ItemMenu? {
    val current = rememberUpdatedState(items)
    return remember(items == null) { if (items == null) null else ItemMenu(current) }
}

/** A click on the item, and its menu by holding it, by the Menu key and by Shift and F10. */
@Composable
internal fun Modifier.item(interactions: MutableInteractionSource, onClick: () -> Unit, menu: ItemMenu?): Modifier {
    if (menu == null) return returnsHere().clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
    LaunchedEffect(interactions, menu) {
        interactions.interactions.filterIsInstance<PressInteraction>().collect {
            menu.press = if (it is PressInteraction.Press) it.pressPosition else Offset.Unspecified
        }
    }
    return returnsHere()
        .onPlaced { menu.place = it }
        .onPreviewKeyEvent { event ->
            if (event.asksForMenu && event.type == KeyEventType.KeyUp) menu.open()
            event.asksForMenu
        }
        .combinedClickable(
            interactions,
            indication = null,
            role = Role.Button,
            onLongClickLabel = stringResource(R.string.design_open_menu),
            onLongClick = menu::open,
            onClick = onClick,
        )
}

private val KeyEvent.asksForMenu get() = key == Key.Menu || (key == Key.F10 && isShiftPressed)

/** How far the shadow of an overlay reaches. */
private val ShadowRoom = 28.dp

/** Puts the menu's corner under the finger, and moves it so far that it fits on the screen. */
private class MenuPosition(private val at: IntOffset, density: Density) : PopupPositionProvider {
    private val shadow = with(density) { ShadowRoom.roundToPx() }
    private val margin = with(density) { 8.dp.roundToPx() } - shadow

    override fun calculatePosition(anchorBounds: IntRect, windowSize: IntSize, layoutDirection: LayoutDirection, popupContentSize: IntSize) =
        IntOffset(
            fit(at.x - shadow, windowSize.width - popupContentSize.width),
            fit(at.y - shadow, windowSize.height - popupContentSize.height),
        )

    private fun fit(wanted: Int, room: Int) = wanted.coerceAtMost(room - margin).coerceAtLeast(margin)
}

private val PressKeys = setOf(Key.DirectionCenter, Key.Enter, Key.NumPadEnter, Key.Spacebar)

@Composable
internal fun MenuSurface(items: List<MenuItem>, modifier: Modifier = Modifier, onDone: () -> Unit) {
    val hasIcons = items.any { it.icon != null }
    Column(
        modifier
            .widthIn(min = 220.dp)
            .width(IntrinsicSize.Max)
            .overlaySurface(RoundedCornerShape(Radius.Sm))
            // Holding OK opens the menu, and the rest of that press would choose the first entry.
            .onPreviewKeyEvent { it.type == KeyEventType.KeyDown && it.nativeKeyEvent.repeatCount > 0 && it.key in PressKeys }
            .verticalScroll(rememberScrollState())
            .padding(4.dp),
    ) {
        for (item in items) {
            MenuEntry(item, hasIcons) {
                onDone()
                item.onClick()
            }
        }
    }
}

@Composable
private fun MenuEntry(item: MenuItem, hasIcons: Boolean, onClick: () -> Unit) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val color = when {
        !item.isDestructive -> colors.popoverForeground
        interactions.isFilled() -> colors.stateDestructive
        else -> colors.destructive
    }
    Row(
        Modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = TouchSize)
            .clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
            // The menu's edge would cut a ring that lies outside the entry.
            .states(interactions, Look.of(colors), Radius.Sm, ringOffset = -Ring.Width)
            .padding(horizontal = 12.dp),
        horizontalArrangement = Arrangement.spacedBy(12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        if (item.icon != null) Icon(item.icon, size = 18.dp, color = color) else if (hasIcons) Spacer(Modifier.width(18.dp))
        Text(item.label, TextRole.Body, color = color)
    }
}

/** The surface of what lies over a page: the only one with a shadow, which lifts it off the page. */
@Composable
internal fun Modifier.overlaySurface(shape: Shape, fill: Color = BaanderTheme.colors.popover): Modifier {
    val colors = BaanderTheme.colors
    return dropShadow(shape, Shadow(radius = blur(24.dp), color = Color.Black.copy(alpha = 0.4f), offset = DpOffset(0.dp, 4.dp)))
        .background(fill, shape)
        .edge(colors.border, shape)
}
