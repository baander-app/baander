package app.baander.reading

import androidx.activity.ComponentActivity
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.junit4.AndroidComposeTestRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onNodeWithContentDescription
import app.baander.TestApp
import app.baander.await
import app.baander.press

/** An issue that is open at page 12 in the app of a test, or a comic, and what the core hears of it. */
class OpenIssue(private val compose: AndroidComposeTestRule<*, out ComponentActivity>) {
    val app = TestApp()
    val core = app.core
    val reading = SampleReading(core).also { it.into(app) }

    /** The controls stay, as long as the test does not ask for less. */
    fun open(shown: String = "Page 12 of 64", title: String = "Harbour Weekly", controlsRest: Int = 3_600_000) {
        reading.controlsRest = controlsRest
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.press("Reading")
        compose.press(title)
        awaitPages(shown)
    }

    fun pages(shown: String): SemanticsNodeInteraction = compose.onNodeWithContentDescription(shown)
    fun isThere(label: String) = compose.onAllNodesWithContentDescription(label).fetchSemanticsNodes().isNotEmpty()
    fun awaitPages(shown: String) = compose.waitUntil(shown, 10_000) { isThere(shown) }
    fun count(name: String) = core.calls.count { it.startsWith("$name ") }

    /** What the core was told of the fingers. */
    fun phases() = core.calls.filter { it.startsWith("reading.touch ") }.map { it.substringAfter("\"phase\":\"").substringBefore('"') }

    /** Where the core last heard that the window over the strip stands, in dp. */
    fun told(): Offset? = core.last("reading.scrolled")?.let {
        Offset(it.substringAfter("\"left\":").substringBefore(',').toFloat(), it.substringAfter("\"top\":").substringBefore('}').toFloat())
    }
}
