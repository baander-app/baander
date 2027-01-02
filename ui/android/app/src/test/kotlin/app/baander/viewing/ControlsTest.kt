package app.baander.viewing

import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performMouseInput
import androidx.compose.ui.unit.dp
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

@RunWith(RobolectricTestRunner::class)
class ControlsTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    /** Compose tells of a resting mouse again after each new layout, which would bring controls back that have gone. */
    @Test
    fun aMouseThatRestsOnOneKeepsThemThereAllTheTime() {
        val seen = mutableListOf<Boolean>()
        compose.mainClock.autoAdvance = false
        compose.setContent {
            val controls = rememberControls(staysFor = false, time = 4_000)
            LaunchedEffect(controls) { snapshotFlow { controls.isShown }.collect { seen += it } }
            Box(Modifier.fillMaxSize()) { Box(Modifier.size(48.dp).keepsThere(controls).testTag("control")) }
        }
        val control = compose.onNodeWithTag("control")
        control.performMouseInput { moveTo(center) }
        compose.mainClock.advanceTimeBy(12_000)
        assertEquals(listOf(true), seen)
        control.performMouseInput { moveTo(bottomRight * 4f) }
        compose.mainClock.advanceTimeBy(5_000)
        assertEquals(listOf(true, false), seen)
    }
}
