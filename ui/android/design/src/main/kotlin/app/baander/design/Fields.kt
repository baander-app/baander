package app.baander.design

import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicSecureTextField
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.InputTransformation
import androidx.compose.foundation.text.input.KeyboardActionHandler
import androidx.compose.foundation.text.input.OutputTransformation
import androidx.compose.foundation.text.input.TextFieldDecorator
import androidx.compose.foundation.text.input.TextFieldLineLimits
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.TextObfuscationMode
import androidx.compose.foundation.text.input.insert
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.autofill.ContentType
import androidx.compose.ui.focus.FocusDirection
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.isShiftPressed
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onPreviewKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.contentType
import androidx.compose.ui.semantics.error
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/** The lines of a field for a longer text that are in sight before it scrolls. */
private const val MostLines = 8

/** The Tab key leads out of a field, also one of several lines, which would otherwise take it as a character. */
@Composable
private fun Modifier.leftByTab(): Modifier {
    val focus = LocalFocusManager.current
    return onPreviewKeyEvent { event ->
        if (event.key != Key.Tab) return@onPreviewKeyEvent false
        if (event.type == KeyEventType.KeyDown) focus.moveFocus(if (event.isShiftPressed) FocusDirection.Previous else FocusDirection.Next)
        true
    }
}

/**
 * A field for one line of text, or for a longer text of at least so many [lines]. Its [label] stands above it. A field that
 * needs no visible label, such as the search, sets [showLabel] to false and still gives its name to a screen reader. [error]
 * says below the field what is wrong.
 */
@Composable
fun Field(
    state: TextFieldState,
    label: String,
    modifier: Modifier = Modifier,
    showLabel: Boolean = true,
    placeholder: String = "",
    icon: Lucide? = null,
    error: String? = null,
    keyboardOptions: KeyboardOptions = KeyboardOptions.Default,
    onSubmit: (() -> Unit)? = null,
    lines: Int = 1,
) {
    val interactions = rememberInteractions()
    BasicTextField(
        state,
        modifier = modifier.reaching(LocalReach.current).fieldSemantics(label, showLabel, error).then(if (lines > 1) Modifier.leftByTab() else Modifier),
        textStyle = inputStyle(),
        keyboardOptions = keyboardOptions,
        onKeyboardAction = onSubmit?.let { submit -> KeyboardActionHandler { submit() } },
        lineLimits = if (lines == 1) TextFieldLineLimits.SingleLine else TextFieldLineLimits.MultiLine(lines, MostLines),
        interactionSource = interactions,
        cursorBrush = cursor(),
        decorator = { input ->
            FieldFrame(interactions, label.takeIf { showLabel }, error, icon) {
                val place = Modifier.weight(1f).padding(vertical = if (lines == 1) 0.dp else 12.dp)
                Box(place, contentAlignment = if (lines == 1) Alignment.CenterStart else Alignment.TopStart) {
                    if (state.text.isEmpty()) Text(placeholder, TextRole.Body, color = BaanderTheme.colors.mutedForeground, cut = true)
                    input()
                }
            }
        },
    )
}

/** A field that hides what is typed until the person asks to see it. */
@Composable
fun PasswordField(
    state: TextFieldState,
    label: String,
    modifier: Modifier = Modifier,
    error: String? = null,
    onSubmit: (() -> Unit)? = null,
) {
    val interactions = rememberInteractions()
    var shown by rememberSaveable { mutableStateOf(false) }
    SecretWindow(shown)
    val frame = TextFieldDecorator { input ->
        FieldFrame(interactions, label, error, icon = null, endsInButton = true) {
            Box(Modifier.weight(1f), contentAlignment = Alignment.CenterStart) { input() }
            IconButton(Lucide.Eye, stringResource(R.string.design_show_password), onClick = { shown = !shown }, on = shown)
        }
    }
    BasicSecureTextField(
        state,
        modifier = modifier.semantics { contentType = ContentType.Password }.fieldSemantics(label, showLabel = true, error),
        textStyle = inputStyle(),
        keyboardOptions = KeyboardOptions(
            autoCorrectEnabled = false,
            keyboardType = KeyboardType.Password,
            // Enter on a real keyboard submits only with an action of its own.
            imeAction = if (onSubmit == null) ImeAction.Default else ImeAction.Done,
        ),
        onKeyboardAction = onSubmit?.let { submit -> KeyboardActionHandler { submit() } },
        interactionSource = interactions,
        cursorBrush = cursor(),
        decorator = frame,
        textObfuscationMode = if (shown) TextObfuscationMode.Visible else TextObfuscationMode.System,
    )
}

/** The digits of a code. */
private const val CodeLength = 6

/** Android's name for the code of an authenticator app, which is none that arrives in a message. */
internal val AuthenticatorCode = ContentType("2faAppOTPCode")

/** Keeps the digits of what is typed or pasted. */
private val CodeDigits = InputTransformation {
    val typed = asCharSequence().toString()
    val digits = typed.filter { it in '0'..'9' }.take(CodeLength)
    if (digits != typed) replace(0, length, digits)
}

private val CodeInTwoParts = OutputTransformation { if (length > CodeLength / 2) insert(CodeLength / 2, " ") }

/** The six digits of an authenticator app. [label] is its name for a screen reader. No picture of the screen shows them. */
@Composable
fun CodeField(
    state: TextFieldState,
    label: String,
    modifier: Modifier = Modifier,
    error: String? = null,
    onSubmit: (() -> Unit)? = null,
) {
    val interactions = rememberInteractions()
    SecretWindow(true)
    BasicTextField(
        state,
        modifier = modifier.semantics { contentType = AuthenticatorCode }.fieldSemantics(label, showLabel = false, error),
        inputTransformation = CodeDigits,
        textStyle = codeStyle(),
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.NumberPassword, imeAction = ImeAction.Done),
        onKeyboardAction = onSubmit?.let { submit -> KeyboardActionHandler { submit() } },
        lineLimits = TextFieldLineLimits.SingleLine,
        interactionSource = interactions,
        cursorBrush = cursor(),
        outputTransformation = CodeInTwoParts,
        decorator = { input ->
            FieldFrame(interactions, null, error, icon = null, minHeight = 64.dp) {
                // As wide as the field, so that its text is in the middle of it.
                Box(Modifier.weight(1f), propagateMinConstraints = true) { input() }
            }
        },
    )
}

/** As high as the text, in the middle of a line that is twice as high. */
@Composable
private fun cursor(): Brush {
    val color = BaanderTheme.colors.foreground
    return Brush.verticalGradient(0.2f to Color.Transparent, 0.2f to color, 0.8f to color, 0.8f to Color.Transparent)
}

private fun Modifier.fieldSemantics(label: String, showLabel: Boolean, error: String?) = semantics {
    if (!showLabel) contentDescription = label
    if (error != null) error(error)
}

/** Between the frame of a field and the edges of a low bar around it. */
private val LowBarGap = 4.dp

@Composable
private fun FieldFrame(
    interactions: MutableInteractionSource,
    label: String?,
    error: String?,
    icon: Lucide?,
    endsInButton: Boolean = false,
    minHeight: Dp = if (BaanderTheme.form == Form.Tv) 42.dp else TouchSize,
    content: @Composable RowScope.() -> Unit,
) {
    val colors = BaanderTheme.colors
    val reach = LocalReach.current
    val isInLowBar = reach != Reach.None
    Column(if (isInLowBar) Modifier.within(reach).padding(vertical = LowBarGap) else Modifier) {
        if (label != null) Text(label, TextRole.BodySm, Modifier.padding(bottom = 6.dp), weight = 500)
        Row(
            Modifier
                .fillMaxWidth()
                .defaultMinSize(minHeight = if (isInLowBar) LowBarHeight - LowBarGap * 2 else minHeight)
                .states(interactions, Look.of(colors, rest = colors.background).copy(hover = colors.background, pressed = colors.background))
                .edge(colors.inputBoundary, RoundedCornerShape(Radius.Md))
                .padding(start = 14.dp, end = if (endsInButton) 0.dp else 14.dp),
            horizontalArrangement = Arrangement.spacedBy(10.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            if (icon != null) Icon(icon, color = colors.mutedForeground)
            content()
        }
        if (error != null) {
            val spoken = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
            Text(error, TextRole.BodySm, spoken.padding(top = 12.dp), color = colors.destructive)
        }
    }
}
