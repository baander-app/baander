package app.baander.design

import android.content.pm.PackageManager
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshots.Snapshot
import androidx.compose.ui.Modifier
import androidx.compose.ui.MotionDurationScale
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.toPixelMap
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.ComposeUiTestConfig
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.test.core.app.ApplicationProvider
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.RuntimeEnvironment
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
class ThemeTest {
    /** 0 is what Android's "Remove animations" sets. */
    private object NoAnimations : MotionDurationScale {
        override val scaleFactor = 0f
    }

    @get:Rule
    val compose = createComposeRule(ComposeUiTestConfig(effectContext = NoAnimations))

    private fun shown(): Pair<Form, Color> {
        lateinit var result: Pair<Form, Color>
        compose.setContent { BaanderTheme { result = BaanderTheme.form to BaanderTheme.colors.background } }
        compose.waitForIdle()
        return result
    }

    private fun background(mood: Mood) = palette(mood, Accent.Violet).background

    @Test
    @Config(qualifiers = "w412dp-h915dp-notnight")
    fun aPhoneInLightIsBalanced() = assertEquals(Form.Phone to background(Mood.Balanced), shown())

    @Test
    @Config(qualifiers = "w800dp-h1280dp-night")
    fun aTabletInDarkIsDark() = assertEquals(Form.Tablet to background(Mood.Dark), shown())

    @Test
    @Config(qualifiers = "w914dp-h411dp-land-night")
    fun aPhoneHeldSidewaysStaysAPhone() = assertEquals(Form.Phone, shown().first)

    @Test
    @Config(qualifiers = "w960dp-h540dp-notnight")
    fun aTvIsAlwaysDark() {
        val packages = ApplicationProvider.getApplicationContext<android.app.Application>().packageManager
        shadowOf(packages).setSystemFeature(PackageManager.FEATURE_LEANBACK, true)
        assertEquals(Form.Tv to background(Mood.Dark), shown())
    }

    private fun showWords(width: Dp, words: List<String> = listOf("Music", "Movies", "TV", "Radio", "Search")): List<Dp> {
        compose.setContent { BaanderTheme(form = Form.Phone) { Box(Modifier.width(width)) { BottomWords(words, 0, {}, Modifier.fillMaxWidth()) } } }
        return words.map { word ->
            val node = compose.onNodeWithText(word)
            val layout = node.fetchSemanticsNode().layoutInfo
            assertTrue("$word is cut", layout.width >= layout.coordinates.size.width)
            node.getUnclippedBoundsInRoot().top
        }
    }

    @Test
    fun theBottomWordsShareARow() = assertEquals(1, showWords(360.dp).distinct().size)

    @Test
    fun theBottomWordsTakeTwoRowsWhenOneCutsThem() {
        RuntimeEnvironment.setFontScale(2f)
        assertEquals(listOf(0, 0, 0, 1, 1), rowsOf(showWords(360.dp)))
    }

    private val everyWord = listOf("Music", "Movies", "TV", "Radio", "Podcasts", "Audiobooks", "Reading", "Search")
    private fun rowsOf(tops: List<Dp>) = tops.map { tops.distinct().sorted().indexOf(it) }

    @Test
    fun eightBottomWordsStandInTwoEvenRows() = assertEquals(listOf(0, 0, 0, 0, 1, 1, 1, 1), rowsOf(showWords(360.dp, everyWord)))

    @Test
    fun theBottomWordsTakeAsManyRowsAsALargeTextNeeds() {
        RuntimeEnvironment.setFontScale(2f)
        // Three of the long words have no room beside each other here.
        assertEquals(listOf(0, 0, 0, 0, 1, 1, 2, 2), rowsOf(showWords(360.dp, everyWord)))
    }

    @Test
    fun theRowsAreEvenWhereEveryWordFitsSo() {
        RuntimeEnvironment.setFontScale(2f)
        assertEquals(listOf(0, 0, 0, 1, 1, 1, 2, 2), rowsOf(showWords(412.dp, everyWord)))
    }

    @Test
    fun nothingMovesWhenAnimationsAreOff() {
        var isOn by mutableStateOf(false)
        compose.setContent { BaanderTheme(Mood.Dark, form = Form.Phone) { Box(Modifier.testTag("switch")) { Switch(isOn, { isOn = it }, "Limit") } } }
        compose.waitForIdle()
        compose.mainClock.autoAdvance = false
        isOn = true
        Snapshot.sendApplyNotifications()
        repeat(3) { compose.mainClock.advanceTimeByFrame() }
        val pixels = compose.onNodeWithTag("switch").captureToImage().toPixelMap()
        val atEnd = pixels[pixels.width * 36 / 52, pixels.height / 2]
        assertEquals(palette(Mood.Dark, Accent.Violet).primaryForeground, atEnd)
    }
}
