package app.baander.design

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.RememberObserver
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithCache
import androidx.compose.ui.draw.innerShadow
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/** The surfaces that ask for the well. The last one holds it, and the one before gets it back when that leaves. */
@Stable
internal class Wells {
    private val claims = mutableStateListOf<Claim>()

    fun claim() = Claim()

    inner class Claim : RememberObserver {
        /** Whether this surface holds the well. One that is only now being composed is about to be the last. */
        val isHeld get() = claims.lastOrNull() === this || this !in claims

        override fun onRemembered() {
            claims += this
        }

        override fun onForgotten() {
            claims -= this
        }

        override fun onAbandoned() = Unit
    }
}

/**
 * The recessed surface for what plays and its position. One surface of a screen holds the well at a time: a second one
 * takes it over, and the first lies flat until it gets the well back. Quiet text in it has `wellSecondaryText`.
 */
@Composable
fun Well(modifier: Modifier = Modifier, radius: Dp = Radius.Lg, content: @Composable BoxScope.() -> Unit) {
    val colors = BaanderTheme.colors
    val shade = if (colors.isDark) WellShade.Dark else WellShade.Light
    val wells = checkNotNull(LocalWells.current) { "A well needs a BaanderTheme around it." }
    val claim = remember(wells) { wells.claim() }
    val presence by animateFloatAsState(if (claim.isHeld) 1f else 0f, easeOut(WellMeasures.Handoff), label = "well")
    Box(
        modifier
            .drawWithCache {
                val corner = CornerRadius(radius.toPx())
                val lip = WellMeasures.Lip.toPx()
                val face = Brush.verticalGradient(
                    0f to Color.Black.copy(alpha = shade.depth),
                    WellMeasures.Fade to Color.Black.copy(alpha = 0f),
                    WellMeasures.Fade to Color.White.copy(alpha = 0f),
                    1f to Color.White.copy(alpha = WellMeasures.Lift),
                )
                onDrawBehind {
                    drawRoundRect(Color.White, Offset(0f, lip), size, corner, alpha = shade.lip * presence)
                    drawRoundRect(colors.muted, cornerRadius = corner)
                    drawRoundRect(face, cornerRadius = corner, alpha = presence)
                }
            }
            .innerShadow(RoundedCornerShape(radius)) {
                this.radius = blur(WellMeasures.EdgeBlur).toPx()
                offset = Offset(0f, WellMeasures.EdgeOffset.toPx())
                color = Color.Black
                alpha = shade.edge * presence
            },
        content = content,
    )
}
