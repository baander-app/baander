package app.baander

import androidx.compose.animation.ContentTransform
import androidx.compose.animation.EnterTransition
import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.FiniteAnimationSpec
import androidx.compose.animation.core.snap
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInHorizontally
import androidx.compose.animation.slideOutHorizontally
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.dp
import androidx.navigation3.runtime.NavEntry
import androidx.navigation3.ui.NavDisplay
import app.baander.design.BaanderTheme

/**
 * Shows the last of the [pages]. A new one comes in from the side over the one before it. Back takes it away again, and
 * the back gesture as far as the finger has moved.
 */
@Composable
fun <Page : Any> PageStack(pages: List<Page>, onBack: () -> Unit, content: @Composable (Page) -> Unit) {
    val distance = with(LocalDensity.current) { 24.dp.roundToPx() }
    val comes = ContentTransform(
        fadeIn(easeOut(ENTER)) + slideInHorizontally(easeOut(ENTER)) { distance },
        // It stays where it is until it is covered.
        fadeOut(snap(delayMillis = ENTER)),
    )
    val leaves = ContentTransform(EnterTransition.None, fadeOut(easeOut(LEAVE)) + slideOutHorizontally(easeOut(LEAVE)) { distance })
    NavDisplay(
        backStack = pages,
        onBack = onBack,
        transitionSpec = { comes },
        popTransitionSpec = { leaves },
        predictivePopTransitionSpec = { leaves },
        entryProvider = { page ->
            // One page covers the other while it moves.
            NavEntry(page) { Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background)) { content(page) } }
        },
    )
}

private const val ENTER = 120
private const val LEAVE = 100

private fun <T> easeOut(milliseconds: Int): FiniteAnimationSpec<T> = tween(milliseconds, easing = EaseOut)
