package app.baander.design

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.scale
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/**
 * An icon without a name for a screen reader: the control or the text beside it says what it means. Its [line] is that wide
 * on the icon's square of 24.
 */
@Composable
fun Icon(
    icon: Lucide,
    modifier: Modifier = Modifier,
    size: Dp = 20.dp,
    color: Color = BaanderTheme.colors.foreground,
    solid: Boolean = false,
    line: Float = 2f,
) {
    Canvas(modifier.size(size)) {
        scale(this.size.width / 24f, Offset.Zero) {
            if (solid) drawPath(icon.path, color)
            drawPath(icon.path, color, style = Stroke(line, cap = StrokeCap.Round, join = StrokeJoin.Round))
        }
    }
}
