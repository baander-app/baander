package app.baander.design

import android.content.pm.PackageManager
import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.FiniteAnimationSpec
import androidx.compose.animation.core.tween
import androidx.compose.foundation.LocalIndication
import androidx.compose.foundation.LocalOverscrollFactory
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.text.selection.LocalTextSelectionColors
import androidx.compose.foundation.text.selection.TextSelectionColors
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.ReadOnlyComposable
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/** The layout of a device: the size of a window tells a phone from a tablet, and Android itself says what a TV is. */
enum class Form { Phone, Tablet, Tv }

/** The first width that is no phone's, as in the web app. */
private val TabletWidth = 768.dp

/** Most phones are wider than [TabletWidth] on their side. A lower window than this is one of those. */
private val TabletHeight = 480.dp

private val LocalPalette = compositionLocalOf { palette(Mood.Dark, Accent.Violet) }
private val LocalAccent = compositionLocalOf { Accent.Violet }
private val LocalForm = compositionLocalOf { Form.Phone }
private val LocalIsBeside = compositionLocalOf { false }

object BaanderTheme {
    val colors: Palette
        @Composable @ReadOnlyComposable get() = LocalPalette.current

    val form: Form
        @Composable @ReadOnlyComposable get() = LocalForm.current

    /** The free space at the sides of a page. */
    val pageMargin: Dp
        @Composable @ReadOnlyComposable get() = if (form == Form.Tablet && !LocalIsBeside.current) Space.Lg else Space.Md

    /** Text that Android shows so large that two things which stand beside each other need a line each. */
    val hasLargeText: Boolean
        @Composable @ReadOnlyComposable get() = LocalDensity.current.fontScale > 1.3f
}

/** Something beside the page of a tablet, no wider than a phone, that has the margin of a phone's page. */
@Composable
fun BesidePage(content: @Composable () -> Unit) = CompositionLocalProvider(LocalIsBeside provides true, content = content)

/**
 * Bånder's look for everything in [content]. Without a [mood] it follows the system's light setting, and a TV is always
 * dark. A part of a page that is dark in every look, such as the video player, stands in a theme of its own.
 */
@Composable
fun BaanderTheme(
    mood: Mood = if (isSystemInDarkTheme()) Mood.Dark else Mood.Balanced,
    accent: Accent = LocalAccent.current,
    form: Form = currentForm(),
    content: @Composable () -> Unit,
) {
    val shownMood = if (form == Form.Tv) Mood.Dark else mood
    val colors = remember(shownMood, accent) { palette(shownMood, accent) }
    val indication = remember(colors) { StateIndication(Radius.Md, mutableStateOf(Look.of(colors))) }
    val selection = remember(colors) { TextSelectionColors(colors.primary, colors.primary.copy(alpha = 0.4f)) }
    val wells = LocalWells.current ?: remember { Wells() }
    CompositionLocalProvider(
        LocalPalette provides colors,
        LocalAccent provides accent,
        LocalForm provides form,
        LocalWells provides wells,
        LocalIndication provides indication,
        LocalTextSelectionColors provides selection,
        // Android's own effect glows or stretches at the end of a list.
        LocalOverscrollFactory provides null,
        content = content,
    )
}

@Composable
private fun currentForm(): Form {
    val packages = LocalContext.current.packageManager
    val isTv = remember(packages) { packages.hasSystemFeature(PackageManager.FEATURE_LEANBACK) }
    val window = LocalWindowInfo.current.containerDpSize
    return when {
        isTv -> Form.Tv
        window.width < TabletWidth || window.height < TabletHeight -> Form.Phone
        else -> Form.Tablet
    }
}

/** The one curve of the design. Android's "Remove animations" ends every animation at once. */
internal fun <T> easeOut(milliseconds: Int = 120): FiniteAnimationSpec<T> = tween(milliseconds, easing = EaseOut)

/** The radius for a shadow that CSS blurs by [css]: Android's blur of the same number reaches further. */
internal fun blur(css: Dp): Dp = css * 0.866f

internal val LocalWells = staticCompositionLocalOf<Wells?> { null }
