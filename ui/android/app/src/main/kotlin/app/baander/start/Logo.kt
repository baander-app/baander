package app.baander.start

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.scale
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import app.baander.design.BaanderTheme

/** The colors of the cassette in `ui/web/public/logo.svg`, which has a set for each ground. */
private enum class Cassette(
    val top: Color, val bottom: Color, val panel: Color, val reel: Color, val screw: Color, val tape: Color, val tapeAlpha: Float, val label: Color,
) {
    OnLight(
        Color(0xFF60A5FA), Color(0xFF2563EB), Color(0xFF3B82F6), Color(0xFF1E40AF), Color(0xFF1E40AF), Color(0xFF93C5FD), 0.65f, Color(0xFF60A5FA),
    ),
    OnDark(
        Color(0xFFFFFFFF), Color(0xFFE2E8F0), Color(0xFFF1F5F9), Color(0xFFCBD5E1), Color(0xFF94A3B8), Color(0xFF3B82F6), 0.7f, Color(0xFF94A3B8),
    ),
}

private val Hub = Color(0xFF0F172A)

@Composable
fun Logo(modifier: Modifier = Modifier, size: Dp = 72.dp) {
    val colors = if (BaanderTheme.colors.isDark) Cassette.OnDark else Cassette.OnLight
    Canvas(modifier.size(size)) { scale(this.size.width / 512, Offset.Zero) { cassette(colors) } }
}

private fun DrawScope.cassette(colors: Cassette) {
    plate(Brush.verticalGradient(listOf(colors.top, colors.bottom), 96f, 416f), 56, 96, 400, 320, 28)
    plate(SolidColor(colors.panel), 72, 136, 368, 248, 16)
    for (x in listOf(156f, 356f)) {
        drawCircle(colors.screw, 11f, Offset(x, 124f))
        drawCircle(colors.reel, 62f, Offset(x, 240f))
        drawCircle(Hub, 20f, Offset(x, 240f))
        for (spoke in listOf(Offset(0f, -42f), Offset(34f, 20f), Offset(-34f, 20f))) drawCircle(Hub, 7f, Offset(x, 240f) + spoke)
    }
    plate(SolidColor(colors.reel), 140, 318, 232, 44, 8)
    plate(SolidColor(colors.tape), 166, 336, 180, 4, 2, colors.tapeAlpha)
    plate(SolidColor(colors.label), 172, 374, 168, 2, 1, 0.4f)
    plate(SolidColor(colors.label), 196, 382, 120, 2, 1, 0.25f)
    for (x in listOf(68, 426)) plate(SolidColor(colors.screw), x, 400, 18, 10, 3)
}

private fun DrawScope.plate(brush: Brush, x: Int, y: Int, width: Int, height: Int, radius: Int, alpha: Float = 1f) =
    drawRoundRect(brush, Offset(x.toFloat(), y.toFloat()), Size(width.toFloat(), height.toFloat()), CornerRadius(radius.toFloat()), alpha)
