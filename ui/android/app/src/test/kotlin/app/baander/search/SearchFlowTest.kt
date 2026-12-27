package app.baander.search

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.press
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class SearchFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also(SampleLibrary::into).also(SampleLibrary::answerSearches)
    private val core = app.core

    private fun search(words: String) {
        compose.setContent { app.Content() }
        compose.press("Search")
        compose.onNodeWithContentDescription("Search your library").performTextInput(words)
    }

    @Test
    fun aSearchFindsMusicFilmsSeriesAndStations() {
        search("harb")
        for (found in listOf("Glass Harbour", "Harbour Watch", "Harbour 88")) compose.await(found)
        assertEquals(1, core.followed.count { it == "search.music" })
        compose.press("Glass Harbour")
        compose.await("Boats We Didn’t Take")
        compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }
        compose.await("Harbour 88")
        compose.onNodeWithText("harb").assertIsDisplayed()
    }

    @Test
    fun onePartThatFailsLeavesTheOthersWithAWayToTryAgain() {
        core.serve("search.movies") { """{"value":null,"failure":{"message":"Could not search movies. Try again.","code":"server_error"}}""" }
        search("harb")
        compose.await("Could not search movies. Try again.")
        compose.await("Glass Harbour")
        compose.await("Harbour Watch")
        compose.press("Try again")
        assertEquals("search.movies retry", core.calls.last())
    }

    @Test
    fun whatHasArrivedIsShownWhileTheRestIsOnItsWay() {
        core.serve("series.list") { """{"rows":[],"loading":true}""" }
        search("harb")
        compose.await("Glass Harbour")
        assertTrue(compose.onAllNodesWithText("Nothing in your library", substring = true).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun wordsThatNothingMatchesAreNamed() {
        search("zebra")
        compose.await("Nothing in your library matches “zebra”.")
        compose.onNodeWithContentDescription("Search your library").performTextClearance()
        compose.await("Recent")
        compose.awaitGone("Nothing in your library matches “zebra”.")
        compose.await("Low Tide Radio")
    }

    @Test
    fun anAccountWithMusicOnlySearchesNoFilms() {
        core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":["music"]}}""")
        search("harb")
        compose.await("Glass Harbour")
        assertTrue("search.movies" !in core.followed && "series.list" !in core.followed)
        compose.onNodeWithText("Search").assertIsSelected()
    }
}

/** Finds what has the words in its name. */
fun SampleLibrary.answerSearches(app: TestApp) = with(app.core) {
    serve("search.music") { asked ->
        val words = asked.getValue("q").jsonPrimitive.content
        val albums = albums.filter { it.title.contains(words, ignoreCase = true) }.map(::albumRow)
        val songs = songsNamed(words)
        value("""{"artists":[],"albums":[${albums.joinToString()}],"songs":[${songs.joinToString()}]}""")
    }
    serve("search.movies") { asked -> value("""{"movies":[${moviesNamed(asked.getValue("q").jsonPrimitive.content).joinToString()}]}""") }
    serve("series.list") { asked -> list(seriesNamed(asked["q"]?.jsonPrimitive?.content.orEmpty())) }
    serve("radio.stations") { asked -> list(stationsNamed(asked["q"]?.jsonPrimitive?.content.orEmpty())) }
}
