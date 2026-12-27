package app.baander.library

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollToIndex
import androidx.lifecycle.Lifecycle
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.press
import app.baander.pressTab
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** What somebody finds who left the app and comes back to it, while the core reads everything again. */
@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ComingBackTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also(SampleLibrary::into)
    private val core = app.core

    private fun open() {
        compose.setContent { app.Content() }
        compose.await("Recently played")
    }

    private fun leave() = compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)

    private fun comeBack() {
        compose.activityRule.scenario.moveToState(Lifecycle.State.RESUMED)
        compose.waitForIdle()
    }

    /** The core has an empty state with this failure for whoever follows it anew. */
    private fun fail(vararg names: String, message: String = UNREACHABLE, status: Int? = null) {
        for (name in names) core.serve(name) { """{"rows":[],"value":null,"failure":{"message":"$message","code":"code","status":$status}}""" }
    }

    private fun hasNot(text: String) = assertTrue(text, compose.onAllNodesWithText(text).fetchSemanticsNodes().isEmpty())

    @Test
    fun theLibraryStandsWhereItWasBeforeTheServerHasAnswered() {
        core.serve("library.albums") { asked ->
            val page = asked["page"]?.toString()?.toInt() ?: 1
            val rows = ((page - 1) * 100 until page * 100).map { """{"publicId":"slate","title":"Album $it","artistName":"Somebody"}""" }
            SampleLibrary.list(rows, total = 1000)
        }
        open()
        compose.pressTab("Albums")
        compose.await("Album 0")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(700)
        compose.await("Album 700")

        leave()
        core.isAnswering = false
        comeBack()
        for (step in listOf("before", "after")) {
            compose.onNodeWithText("Album 700").assertIsDisplayed()
            compose.onNode(hasText("Movies") and isSelectable()).assertIsDisplayed()
            compose.onNodeWithText("Albums").assertIsSelected()
            core.isAnswering = true
            compose.waitForIdle()
        }
    }

    @Test
    fun aSeriesStaysAtTheSeasonAndTheEpisodeThatWereOpen() {
        var opensAt = "s2"
        core.serve("series.series") {
            SampleLibrary.value(
                """{"publicId":"watch","name":"Harbour Watch","seasonCountText":"2 seasons","opensAt":"$opensAt",
                    "tabs":[{"key":"s1","label":"Season 1","number":1},{"key":"s2","label":"Season 2","number":2}]}""",
            )
        }
        val seasons = mutableSetOf<String>()
        core.serve("series.episodes") { asked ->
            seasons += asked["season"].toString()
            SampleLibrary.list((1..if (seasons.last() == "\"s2\"") 40 else 2).map { """{"publicId":"e$it","displayName":"Episode called $it","numberText":"No. $it"}""" })
        }
        open()
        compose.press("TV")
        compose.pressTab("Shows")
        core.isAnswering = false
        compose.press("Harbour Watch")
        // The core has the series before it knows where the person is in it.
        compose.await("2 seasons")
        assertEquals(emptySet<String>(), seasons)
        core.isAnswering = true
        compose.await("Episode called 1")
        compose.onNodeWithText("Season 2").assertIsSelected()
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(30)
        compose.onNodeWithText("Episode called 30").assertIsDisplayed()

        leave()
        core.isAnswering = false
        // Meanwhile they have watched the last episode of the season on another device.
        opensAt = "s1"
        comeBack()
        for (step in listOf("before", "after")) {
            compose.onNodeWithText("Episode called 30").assertIsDisplayed()
            core.isAnswering = true
            compose.waitForIdle()
        }
        assertEquals(setOf("\"s2\""), seasons)
    }

    @Test
    fun anAlbumThatCannotBeReadAgainStaysAndSaysSo() {
        open()
        compose.pressTab("Albums")
        compose.press("Ferry Hours")
        compose.await("First Boat")
        leave()
        fail("library.album")
        comeBack()
        compose.onNodeWithText(UNREACHABLE).assertIsDisplayed()
        compose.onNodeWithText("First Boat").assertIsDisplayed()
        compose.press("Try again")
        assertEquals("library.album retry", core.calls.last { it.endsWith("retry") })

        SampleLibrary.into(app)
        core.changed()
        compose.awaitGone(UNREACHABLE)
        compose.onNodeWithText("First Boat").assertIsDisplayed()
    }

    @Test
    fun anAlbumThatIsGoneOrNotAllowedAnyMoreDoesNotStay() {
        open()
        compose.pressTab("Albums")
        for (status in listOf(404, 403)) {
            compose.press("Ferry Hours")
            compose.await("First Boat")
            leave()
            fail("library.album", message = "There is no album for you here.", status = status)
            comeBack()
            compose.onNodeWithText("There is no album for you here.").assertIsDisplayed()
            hasNot("First Boat")
            SampleLibrary.into(app)
            core.changed()
            compose.await("First Boat")
            compose.press("Back")
        }
    }

    @Test
    fun aListAndAStartPageThatCannotBeReadAgainStayAndSaySo() {
        open()
        compose.pressTab("Genres")
        compose.await("Electronic")
        leave()
        fail("library.genres", "activity.recent", "library.albums", "library.playlists", "activity.notPlayed", "favorites.albums")
        comeBack()
        compose.onNodeWithText("Electronic").assertIsDisplayed()
        compose.onNodeWithText(UNREACHABLE).assertIsDisplayed()

        compose.pressTab("Home")
        compose.onNodeWithText("Recently played").assertIsDisplayed()
        compose.onNodeWithText(UNREACHABLE).assertIsDisplayed()
        compose.press("Try again")
        assertEquals(5, core.calls.count { it.endsWith("retry") })

        // What was never read has nothing to stay.
        compose.pressTab("Albums")
        compose.onNodeWithText(UNREACHABLE).assertIsDisplayed()
    }

    private companion object {
        const val UNREACHABLE = "The server cannot be reached."
    }
}
