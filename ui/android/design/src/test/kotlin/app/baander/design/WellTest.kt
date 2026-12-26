package app.baander.design

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.toPixelMap
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.unit.dp
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

@RunWith(RobolectricTestRunner::class)
class WellTest {
    @get:Rule
    val compose = createComposeRule()

    /** The recessed face is darker at its upper than at its lower edge, and a flat one is the same everywhere. */
    private fun isRecessed(tag: String): Boolean {
        val pixels = compose.onNodeWithTag(tag).captureToImage().toPixelMap()
        val middle = pixels.width / 2
        return pixels[middle, pixels.height / 4].red < pixels[middle, pixels.height * 3 / 4].red
    }

    @Test
    fun oneSurfaceOfAScreenHoldsTheWell() {
        var paneIsOpen by mutableStateOf(false)
        compose.setContent {
            BaanderTheme(Mood.Balanced) {
                Column {
                    Well(Modifier.testTag("console").size(200.dp, 80.dp)) {}
                    if (paneIsOpen) {
                        // A part that is dark in every look has a theme of its own on the same screen.
                        BaanderTheme(Mood.Dark) { Well(Modifier.testTag("pane").size(200.dp, 80.dp)) {} }
                    }
                }
            }
        }
        assertEquals(true, isRecessed("console"))

        paneIsOpen = true
        assertEquals(false to true, isRecessed("console") to isRecessed("pane"))

        paneIsOpen = false
        assertEquals(true, isRecessed("console"))
    }

    @Test
    fun ofTwoSurfacesThatAppearTogetherOneHoldsTheWell() {
        compose.setContent {
            BaanderTheme(Mood.Dark) {
                Column {
                    Well(Modifier.testTag("first").size(200.dp, 80.dp)) { Box(Modifier.fillMaxSize()) }
                    Well(Modifier.testTag("second").size(200.dp, 80.dp)) { Box(Modifier.fillMaxSize()) }
                }
            }
        }
        assertEquals(false to true, isRecessed("first") to isRecessed("second"))
    }
}
