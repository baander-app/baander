package app.baander.design

import android.app.Dialog as AndroidDialog
import android.view.KeyEvent
import androidx.compose.animation.core.Animatable
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.layout.layout
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.compose.ui.window.DialogWindowProvider
import kotlin.math.roundToInt

/**
 * Choices or details over the page: along the bottom of a phone, at the lower right of a tablet and in the middle of a
 * TV. Back and a press beside it close it. One that is about what the page shows leaves that [in sight][showsPage]: it takes no
 * more than 70 % of the height and darkens nothing.
 */
@Composable
fun Sheet(title: String, onDismiss: () -> Unit, showsPage: Boolean = false, content: @Composable ColumnScope.() -> Unit) {
    Overlay(title, onDismiss, showsPage) {
        val isTv = BaanderTheme.form == Form.Tv
        val inset = if (isTv) 0.dp else 12.dp
        Text(
            title,
            if (isTv) TextRole.TitleLg else TextRole.Title,
            Modifier.padding(start = inset, top = if (isTv) 0.dp else 4.dp, end = inset, bottom = 8.dp),
            heading = true,
        )
        content()
    }
}

/**
 * A question that has to be answered before something happens, with a [text] if there is more to say. [onDecline] leaves everything as it is, so it also
 * follows from Back, and it has the focus first.
 */
@Composable
fun Question(
    title: String,
    text: String,
    accept: String,
    onAccept: () -> Unit,
    decline: String,
    onDecline: () -> Unit,
) {
    Sheet(title, onDecline) {
        val isTv = BaanderTheme.form == Form.Tv
        val inset = if (isTv) 0.dp else 12.dp
        val gap = if (isTv) 20.dp else 16.dp
        if (text.isNotEmpty()) {
            Text(text, TextRole.Body, Modifier.padding(start = inset, end = inset, bottom = gap), color = BaanderTheme.colors.mutedForeground)
        }
        val answers = @Composable {
            Button(decline, onDecline, role = TextRole.Body)
            Button(accept, onAccept, kind = ButtonKind.Primary, role = TextRole.Body)
        }
        if (isTv) Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) { answers() } else Answers(Modifier.padding(horizontal = 4.dp), answers)
    }
}

/**
 * The buttons at the end of a sheet, as wide as each other. They share a line, unless a word of one has no room in its part of
 * it, as with a large text. Then each has a line of its own.
 */
@Composable
fun Answers(modifier: Modifier = Modifier, buttons: @Composable () -> Unit) = Layout(buttons, modifier) { answers, constraints ->
    val gap = 8.dp.roundToPx()
    val part = (constraints.maxWidth - gap * (answers.size - 1)) / answers.size
    if (answers.any { it.minIntrinsicWidth(Constraints.Infinity) > part }) {
        val placed = answers.map { it.measure(Constraints.fixedWidth(constraints.maxWidth)) }
        return@Layout layout(constraints.maxWidth, placed.sumOf { it.height } + gap * (placed.size - 1)) {
            var top = 0
            for (answer in placed) {
                answer.place(0, top)
                top += answer.height + gap
            }
        }
    }
    val height = answers.maxOf { it.minIntrinsicHeight(part) }
    val placed = answers.map { it.measure(Constraints(minWidth = part, maxWidth = part, minHeight = height)) }
    layout(constraints.maxWidth, placed.maxOf { it.height }) {
        placed.forEachIndexed { index, answer -> answer.placeRelative(index * (part + gap), 0) }
    }
}

/** So much of the window takes a sheet about the page below it. */
private const val SHEET_SHARE = 0.7f

private fun Modifier.noHigherThan(share: Float) = layout { measurable, room ->
    val sheet = measurable.measure(room.copy(minHeight = 0, maxHeight = (room.maxHeight * share).roundToInt()))
    layout(sheet.width, sheet.height) { sheet.place(0, 0) }
}

@Composable
private fun Overlay(title: String, onDismiss: () -> Unit, showsPage: Boolean, content: @Composable ColumnScope.() -> Unit) {
    val isTv = BaanderTheme.form == Form.Tv
    val shade = if (showsPage) Color.Transparent else if (isTv) BaanderTheme.colors.background.copy(alpha = 0.6f) else Color.Black.copy(alpha = 0.5f)
    val properties = DialogProperties(usePlatformDefaultWidth = false, decorFitsSystemWindows = false, scrimAlpha = 0f)
    val page = LocalView.current
    Dialog(onDismiss, properties) {
        val window = (LocalView.current.parent as DialogWindowProvider).window
        SideEffect {
            window.setWindowAnimations(0)
            // The volume keys do the same as on the page below, which can have a use for them.
            (window.callback as? AndroidDialog)?.setOnKeyListener { _, key, event ->
                (key == KeyEvent.KEYCODE_VOLUME_UP || key == KeyEvent.KEYCODE_VOLUME_DOWN) && page.rootView.dispatchKeyEvent(event)
            }
        }
        val shown = remember { Animatable(0f) }
        LaunchedEffect(shown) { shown.animateTo(1f, easeOut()) }
        Box(
            Modifier
                .fillMaxSize()
                .graphicsLayer { alpha = shown.value }
                .background(shade)
                .pointerInput(onDismiss) { detectTapGestures { onDismiss() } }
                .statusBarsPadding()
                .navigationBarsPadding()
                .imePadding(),
            contentAlignment = when (BaanderTheme.form) {
                Form.Phone -> Alignment.BottomCenter
                Form.Tablet -> Alignment.BottomEnd
                Form.Tv -> Alignment.Center
            },
        ) {
            val place = when (BaanderTheme.form) {
                Form.Phone -> Modifier.padding(start = 8.dp, top = 8.dp, end = 8.dp, bottom = 4.dp).widthIn(max = 480.dp).fillMaxWidth()
                Form.Tablet -> Modifier.padding(start = 16.dp, top = 8.dp, end = 16.dp, bottom = 4.dp).width(360.dp)
                Form.Tv -> Modifier.width(480.dp)
            }
            val inside = if (isTv) Modifier.padding(28.dp) else Modifier.padding(start = 8.dp, top = 16.dp, end = 8.dp, bottom = 8.dp)
            Column(
                place
                    .then(if (showsPage) Modifier.noHigherThan(SHEET_SHARE) else Modifier)
                    .graphicsLayer { translationY = (1f - shown.value) * 16.dp.toPx() }
                    .semantics { paneTitle = title }
                    // A press on the sheet is not one beside it.
                    .pointerInput(Unit) { detectTapGestures {} }
                    .overlaySurface(RoundedCornerShape(Radius.Xl))
                    .verticalScroll(rememberScrollState())
                    .then(inside),
                content = content,
            )
        }
    }
}

/** News that a person has to read, above the player strip. A screen reader reads it when it appears. */
@Composable
fun Notice(
    text: String,
    modifier: Modifier = Modifier,
    icon: Lucide = Lucide.TriangleAlert,
    isError: Boolean = false,
    action: String? = null,
    onAction: () -> Unit = {},
) {
    val colors = BaanderTheme.colors
    val shape = RoundedCornerShape(Radius.Lg)
    val isBeside = !BaanderTheme.hasLargeText
    Column(
        modifier
            .fillMaxWidth()
            .semantics { liveRegion = LiveRegionMode.Polite }
            // A press on it is not one on the page below.
            .pointerInput(Unit) { detectTapGestures {} }
            .background(colors.card, shape)
            .edge(colors.border, shape)
            .padding(horizontal = 16.dp, vertical = 12.dp),
        Arrangement.spacedBy(8.dp),
        Alignment.End,
    ) {
        Row(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
            Icon(icon, color = if (isError) colors.destructive else colors.accentText)
            Text(text, TextRole.BodySm, Modifier.weight(1f), colors.cardForeground)
            if (action != null && isBeside) SmallButton(action, onAction)
        }
        if (action != null && !isBeside) SmallButton(action, onAction)
    }
}
