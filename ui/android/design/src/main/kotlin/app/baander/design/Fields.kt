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
import androidx.compose.foundation.text.input.KeyboardActionHandler
import androidx.compose.foundation.text.input.TextFieldDecorator
import androidx.compose.foundation.text.input.TextFieldLineLimits
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.TextObfuscationMode
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.error
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp

/**
 * A field for one line of text. Its [label] stands above it. A field that needs no visible label, such as the search,
 * sets [showLabel] to false and still gives its name to a screen reader. [error] says below the field what is wrong.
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
) {
    val interactions = rememberInteractions()
    BasicTextField(
        state,
        modifier = modifier.fieldSemantics(label, showLabel, error),
        textStyle = inputStyle(),
        keyboardOptions = keyboardOptions,
        onKeyboardAction = onSubmit?.let { submit -> KeyboardActionHandler { submit() } },
        lineLimits = TextFieldLineLimits.SingleLine,
        interactionSource = interactions,
        cursorBrush = cursor(),
        decorator = { input ->
            FieldFrame(interactions, label.takeIf { showLabel }, error, icon) {
                Box(Modifier.weight(1f), contentAlignment = Alignment.CenterStart) {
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
    val frame = TextFieldDecorator { input ->
        FieldFrame(interactions, label, error, icon = null, endsInButton = true) {
            Box(Modifier.weight(1f), contentAlignment = Alignment.CenterStart) { input() }
            IconButton(Lucide.Eye, stringResource(R.string.design_show_password), onClick = { shown = !shown }, on = shown)
        }
    }
    BasicSecureTextField(
        state,
        modifier = modifier.fieldSemantics(label, showLabel = true, error),
        textStyle = inputStyle(),
        onKeyboardAction = onSubmit?.let { submit -> KeyboardActionHandler { submit() } },
        interactionSource = interactions,
        cursorBrush = cursor(),
        decorator = frame,
        textObfuscationMode = if (shown) TextObfuscationMode.Visible else TextObfuscationMode.System,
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

@Composable
private fun FieldFrame(
    interactions: MutableInteractionSource,
    label: String?,
    error: String?,
    icon: Lucide?,
    endsInButton: Boolean = false,
    content: @Composable RowScope.() -> Unit,
) {
    val colors = BaanderTheme.colors
    val height = if (BaanderTheme.form == Form.Tv) 42.dp else TouchSize
    Column {
        if (label != null) Text(label, TextRole.BodySm, Modifier.padding(bottom = 6.dp), weight = 500)
        Row(
            Modifier
                .fillMaxWidth()
                .defaultMinSize(minHeight = height)
                .states(interactions, Look.of(colors, rest = colors.background).copy(hover = colors.background, pressed = colors.background))
                .edge(colors.inputBoundary, RoundedCornerShape(Radius.Md))
                .padding(start = 14.dp, end = if (endsInButton) 0.dp else 14.dp),
            horizontalArrangement = Arrangement.spacedBy(10.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            if (icon != null) Icon(icon, color = colors.mutedForeground)
            content()
        }
        if (error != null) Text(error, TextRole.BodySm, Modifier.padding(top = 12.dp), color = colors.destructive)
    }
}
