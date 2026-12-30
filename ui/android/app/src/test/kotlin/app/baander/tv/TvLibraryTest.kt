package app.baander.tv

import android.view.KeyEvent
import androidx.activity.ComponentActivity
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithText
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.playing.SamplePlaying.serveLyrics
import app.baander.playing.SamplePlaying.showSong
import app.baander.playing.SamplePlaying.showStation
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The library on a TV with a remote. [Remote.focused] fails whenever not exactly one element has the focus. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w960dp-h540dp-land-xhdpi")
class TvLibraryTest {
    @get:Rule(order = 0)
    val device = TvDevice()

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<ComponentActivity>()
    private val remote = Remote(compose)
    private val tv by lazy { tvOf(member("Grethe", isActive = true)) }

    private fun open(): TestApp {
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        return tv
    }

    @Test
    fun everyPageHasOneFocusedElementWhenItOpensAndBackReturnsToTheOneBefore() {
        open()
        // Along the row, down to the next one, and into an album
        remote.right()
        assertTrue(remote.focused.startsWith("Glass Harbour"))
        remote.down()
        val album = remote.focused
        remote.ok()
        remote.awaitFocus("Play")
        remote.right(); remote.right()
        val song = remote.focused
        assertTrue(song, song.contains("3:"))
        remote.back()
        remote.awaitFocus(album)

        remote.up(); remote.up()
        remote.awaitFocus("Albums")
        remote.ok()
        remote.awaitFocus("Brushes on Slate")
        remote.right(); remote.down()
        val inGrid = remote.focused
        remote.ok()
        remote.awaitFocus("Play")
        remote.back()
        remote.awaitFocus(inGrid)
        remote.back()
        remote.awaitFocus("Albums")
    }

    @Test
    fun goingBackWhileTheNextPageStillComesInKeepsTheFocus() {
        open()
        remote.right()
        compose.mainClock.autoAdvance = false
        remote.pressAtOnce(KeyEvent.KEYCODE_DPAD_CENTER)
        compose.waitForIdle()
        // The album has begun to come in and lies over the start page after 120 milliseconds.
        compose.mainClock.advanceTimeBy(64)
        compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }
        compose.mainClock.autoAdvance = true
        remote.awaitFocus("Glass Harbour")
    }

    @Test
    fun theRailLandsOnTheOpenEntryAndBackLeadsThereFromAPage() {
        open()
        remote.go(Entry.Movies)
        remote.awaitFocus("The Lamp Keeper")
        remote.down()
        remote.left()
        assertEquals("Movies", remote.focused)
        compose.onNode(hasText("Movies") and hasClickAction() and SemanticsMatcher.keyIsDefined(SemanticsProperties.Selected)).assertIsSelected()
        remote.right()
        assertTrue("Back from the rail the focus is where it was: ${remote.focused}", remote.focused.contains("20"))
        remote.back()
        assertEquals("Movies", remote.focused)
        assertTrue(compose.activity.onBackPressedDispatcher.hasEnabledCallbacks().not())
    }

    @Test
    fun theOpenEntryLeadsBackFromADetailPageToItsStart() {
        open()
        remote.ok()
        remote.awaitFocus("Play")
        remote.left()
        assertEquals("Music", remote.focused)
        remote.ok()
        compose.await("Recently played")
    }

    @Test
    fun aListThatChangesLeavesTheFocusOnWhatHasComeInThePlaceOfTheLostOne() {
        var hidden = setOf<String>()
        tv.core.serve("activity.recent") { SampleLibrary.list(SampleLibrary.recentAlbums().filter { row -> hidden.none { it in row } }) }
        open()
        remote.right()
        assertTrue(remote.focused.startsWith("Glass Harbour"))
        // The last one of the row and the one in front of it go.
        hidden = setOf("Glass Harbour", "Neon Cartography")
        tv.core.changed()
        remote.awaitFocus("Low Tide Radio")
        // The whole row goes, and the next one takes its place.
        hidden = hidden + "Low Tide Radio"
        tv.core.changed()
        compose.awaitGone("Recently played")
        assertFalse(remote.isOnRail)
    }

    @Test
    fun backFindsTheSameElementAtAnotherPlace() {
        var order = SampleLibrary.recentAlbums()
        tv.core.serve("activity.recent") { SampleLibrary.list(order) }
        open()
        remote.right()
        remote.ok()
        remote.awaitFocus("Play")
        // What was played last comes first.
        order = listOf(order[1], order[0], order[2])
        tv.core.changed()
        remote.back()
        remote.awaitFocus("Glass Harbour")
        val first = remote.bounds.left
        remote.right()
        assertTrue(remote.focused.startsWith("Low Tide Radio") && remote.bounds.left > first)
    }

    @Test
    fun aRowThatComesFirstTakesTheFocusOnlyBeforeAKeyWasPressed() {
        var isThere = false
        tv.core.serve("activity.recent") { SampleLibrary.list(if (isThere) SampleLibrary.recentAlbums() else emptyList()) }
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Neon Cartography")
        isThere = true
        tv.core.changed()
        remote.awaitFocus("Low Tide Radio")
        isThere = false
        tv.core.changed()
        remote.awaitFocus("Neon Cartography")
        remote.right()
        val chosen = remote.focused
        isThere = true
        tv.core.changed()
        compose.await("Recently played")
        assertEquals(chosen, remote.focused)
    }

    @Test
    fun aPageThatCannotBeReadOffersToTryAgainAndHandsTheFocusOnWhenItIsThere() {
        val down = """{"rows":[],"value":null,"loading":false,"failure":{"message":"The server cannot be reached.","code":"server_unreachable"}}"""
        for (name in listOf("viewing.continueWatching", "viewing.upNext", "series.list")) tv.core.serve(name) { down }
        open()
        remote.go(Entry.Tv)
        compose.await("The server cannot be reached.")
        remote.awaitFocus("Try again")
        remote.ok()
        assertTrue("series.list retry" in tv.core.calls)
        SampleLibrary.into(tv)
        tv.core.show("members", household(member("Grethe", isActive = true)))
        tv.core.changed()
        remote.awaitFocus("Harbour Watch")
    }

    @Test
    fun anEpisodeInProgressStandsAboveTheNextOnes() {
        val begun = """{"titleKind":"episode","titleId":"signal-1","videoId":"video-signal","title":"Static","seriesTitle":"Signal Hill","label":"S01 E01","positionSeconds":60,"resumes":true}"""
        tv.core.serve("viewing.continueWatching") { asked -> SampleLibrary.list(if (asked["kind"]?.jsonPrimitive?.content == "episode") listOf(begun) else emptyList()) }
        open()
        remote.go(Entry.Tv)
        compose.await("Continue watching")
        remote.awaitFocus("Signal Hill")
        remote.down()
        assertTrue(remote.focused.startsWith("Harbour Watch"))
    }

    @Test
    fun whatCannotBeReadAgainStaysAndSaysSoAboveIt() {
        val message = "The server cannot be reached."
        val down = """{"rows":[],"value":null,"loading":false,"failure":{"message":"$message","code":"server_unreachable"}}"""
        open()
        remote.right()
        remote.ok()
        remote.awaitFocus("Play")
        tv.core.serve("library.album") { down }
        tv.core.changed()
        compose.await(message)
        assertEquals("Play", remote.focused)
        remote.up()
        assertEquals("Try again", remote.focused)
        remote.ok()
        assertEquals("library.album retry", tv.core.calls.last { it.endsWith("retry") })

        SampleLibrary.into(tv)
        tv.core.show("members", household(member("Grethe", isActive = true)))
        tv.core.changed()
        compose.awaitGone(message)
        remote.awaitFocus("1 | Glass Harbour")

        // A start page keeps its rows in the same way.
        remote.back()
        tv.core.serve("activity.recent") { down }
        tv.core.changed()
        compose.await(message)
        compose.await("Recently played")
    }

    @Test
    fun aSeriesOpensAtTheSeasonOfTheMemberAndStaysThere() {
        var opensAt = "null"
        tv.core.serve("series.series") {
            SampleLibrary.value(
                """{"publicId":"watch","name":"Harbour Watch","seasonCountText":"2 seasons","opensAt":$opensAt,
                    "tabs":[{"key":"s1","label":"Season 1","number":1},{"key":"s2","label":"Season 2","number":2}]}""",
            )
        }
        val seasons = mutableSetOf<String>()
        tv.core.serve("series.episodes") { asked ->
            seasons += asked["season"].toString()
            SampleLibrary.list(listOf("""{"publicId":"e1","displayName":"First of ${asked["season"].toString().trim('"')}","numberText":"No. 1"}"""))
        }
        open()
        remote.go(Entry.Tv)
        remote.awaitFocus("Harbour Watch")
        remote.down()
        remote.ok()
        compose.awaitGone("Up next")
        compose.await("2 seasons")
        assertEquals(emptySet<String>(), seasons)
        opensAt = "\"s2\""
        tv.core.changed()
        compose.await("First of s2")

        // The member watches on elsewhere.
        opensAt = "\"s1\""
        tv.core.changed()
        compose.waitForIdle()
        compose.await("First of s2")
        assertEquals(setOf("\"s2\""), seasons)
    }

    /** What the core is asked for with this [name] by a press of OK. */
    private fun askedByOk(name: String): String {
        val calls = { tv.core.calls.filter { it.startsWith("$name ") } }
        val before = calls().size
        val pressed = remote.focused
        remote.ok()
        return calls().drop(before).singleOrNull()?.substringAfter(' ') ?: throw AssertionError("OK on $pressed led to ${calls().drop(before)} and not to one $name")
    }

    @Test
    fun whatIsChosenPlaysThroughTheCore() {
        open()
        remote.ok()
        remote.awaitFocus("Play")
        assertTrue(askedByOk("queue.start").contains("album"))
        remote.right(); remote.right()
        assertTrue(remote.focused, "Breakwater" in remote.focused)
        assertTrue(""""index":1""" in askedByOk("music.tracks"))

        remote.go(Entry.Movies)
        remote.awaitFocus("The Lamp Keeper")
        remote.down()
        remote.ok()
        remote.awaitFocus("Resume")
        remote.right()
        assertEquals("Start over", remote.focused)
        assertEquals("""{"videoId":"video-lamp","titleKind":"movie","titleId":"lamp","title":"The Lamp Keeper","position":0.0}""", askedByOk("video.open"))

        remote.go(Entry.Tv)
        remote.awaitFocus("Harbour Watch")
        assertTrue(""""titleId":"s1-e4"""" in askedByOk("video.open"))
        remote.down()
        remote.ok()
        remote.awaitFocus("Resume S01 E04")
        remote.right()
        remote.down()
        assertTrue(remote.focused, remote.focused.startsWith("The Long Mole"))
        assertTrue(""""titleId":"s1-e5"""" in askedByOk("video.open"))

        remote.go(Entry.Radio)
        remote.awaitFocus("Radio Kysten")
        assertTrue("kysten" in askedByOk("radio.play"))
    }

    @Test
    fun theMenuOfAnItemHasNothingThatChangesPlaylists() {
        open()
        remote.menu()
        compose.await("Add to queue")
        remote.awaitFocus("Play next")
        assertTrue(compose.onAllNodes(hasText("Add to playlist…")).fetchSemanticsNodes().isEmpty())
        remote.down()
        remote.ok()
        assertTrue(tv.core.last("queue.add")!!.contains(""""next":false"""))
        remote.awaitFocus("Low Tide Radio")
        compose.await("Added to the queue.")
    }

    @Test
    fun theRemoteFindsAnAlbumAFilmAndASeriesAndTheServerIsNotAskedForTheSearchThatItRefuses() {
        tv.core.serve("movies.list") { asked ->
            SampleLibrary.list(SampleLibrary.moviesNamed(asked["q"]?.jsonPrimitive?.content.orEmpty()))
        }
        open()
        remote.go(Entry.Search)
        remote.awaitFocus("a")
        // A wrong letter first
        remote.right()
        remote.ok()
        repeat(6) { remote.down() }
        while (remote.focused != "Delete") remote.right()
        remote.ok()
        while (remote.focused != "8") remote.left()
        repeat(5) { remote.up() }
        remote.right()
        assertEquals("h", remote.focused)
        remote.ok()
        remote.up(); remote.left()
        assertEquals("a", remote.focused)
        remote.ok()
        compose.await("ha")
        compose.await("Glass Harbour")
        assertEquals("a", remote.focused)

        repeat(6) { remote.right() }
        remote.awaitFocus("Glass Harbour")
        val found = mutableListOf(remote.focused)
        repeat(3) {
            remote.down()
            found += remote.focused
        }
        assertTrue("$found", found.any { it.startsWith("Orchard Rules") } && found.any { it.startsWith("Harbour Watch") })
        assertFalse("search.movies" in tv.core.followed)

        val last = remote.focused
        remote.ok()
        remote.awaitFocus("Resume S01 E04")
        remote.back()
        remote.awaitFocus(last)
        compose.await("ha")
    }

    @Test
    fun playAndPauseWorkOnEveryPageAndNowPlayingHasNext() {
        open()
        remote.go(Entry.NowPlaying)
        compose.await("Nothing is playing.")
        assertEquals("Now playing", remote.focused)

        tv.core.show("playback", """{"kind":"song","id":"tide-1","title":"Antenna Hill","subtitle":"Nordgående Tog","playing":true,"canSkip":true,"artworkUrl":"/covers/tide","message":""}""")
        remote.awaitFocus("Pause")
        remote.playPause()
        assertTrue(tv.core.calls.last().startsWith("playback.toggle"))
        remote.right()
        assertEquals("Next", remote.focused)
        remote.ok()
        assertTrue(tv.core.calls.last().startsWith("playback.next"))

        tv.core.serveLyrics()
        tv.core.showSong()
        compose.await("Mend yourself before the tide can teach")
        compose.onNodeWithText("If I break you with a pebble").assertIsSelected()
        tv.core.show("playback.position", """{"position":70.5}""")
        compose.await("Mend yourself")
        compose.onNodeWithText("Mend yourself before the tide can teach").assertIsSelected()
        remote.up()
        remote.awaitFocus("Position")
        remote.right()
        assertEquals("""{"position":80.5}""", tv.core.last("playback.seek"))
        remote.down()
        while (remote.focused != "Queue") remote.right()
        remote.ok()
        remote.down()
        remote.down()
        assertTrue(remote.focused, remote.focused.startsWith(SampleLibrary.albums[3].songs[1]))
        remote.ok()
        assertEquals("""{"index":1}""", tv.core.last("queue.playAt"))

        tv.core.showStation()
        compose.await("Radio Kysten")
        compose.await("Live")
        remote.awaitFocus("Pause")
        remote.right()
        assertEquals("A station has nothing before or after it.", "Pause", remote.focused)

        remote.go(Entry.Settings)
        val before = tv.core.calls.count { it.startsWith("playback.toggle") }
        remote.playPause()
        assertEquals(before + 1, tv.core.calls.count { it.startsWith("playback.toggle") })
    }

    @Test
    fun aMemberChoosesCountriesForTheRadio() {
        tv.core.serve("radio.starredStations") { SampleLibrary.list(emptyList()) }
        tv.core.serve("radio.countries") { SampleLibrary.countries() }
        open()
        remote.go(Entry.Radio)
        remote.awaitFocus("Countries")
        compose.await("Choose a country, and your server fetches its stations.")
        remote.ok()
        remote.awaitFocus("a")
        repeat(6) { remote.right() }
        while (!remote.focused.startsWith("Denmark")) remote.up()
        remote.ok()
        assertEquals("""{"countryCode":"DK"}""", tv.core.last("radio.subscribe"))
    }

    @Test
    fun theRadioAsksForACountryOnlyWhenTheServerHasToldThatNoneIsChosen() {
        val choose = "Choose a country, and your server fetches its stations."
        val problem = "Your subscriptions could not be loaded."
        val hasNot = { text: String -> assertEquals(text, 0, compose.onAllNodes(hasText(text)).fetchSemanticsNodes().size) }
        tv.core.serve("radio.starredStations") { SampleLibrary.list(emptyList()) }
        tv.core.serve("radio.countries") { SampleLibrary.countries() }
        tv.core.beSlow()
        for (name in tv.core.slow) if (!name.startsWith("radio.")) tv.core.arrive(name)
        open()
        remote.go(Entry.Radio)
        compose.waitForIdle()
        hasNot(choose)
        tv.core.arrive("radio.starredStations")
        compose.waitForIdle()
        hasNot(choose)

        tv.core.serve("radio.countries") {
            SampleLibrary.countries().replace(""""subscriptionsKnown":true,"subscriptionsFailure":""""", """"subscriptionsKnown":false,"subscriptionsFailure":"$problem"""")
        }
        tv.core.arrive("radio.countries")
        compose.await(problem)
        hasNot(choose)
        while (remote.focused != "Try again") remote.down()
        remote.ok()
        assertEquals("radio.countries retry", tv.core.calls.last())

        // The stations that the member has starred stay beside it.
        tv.core.serve("radio.starredStations") { SampleLibrary.list(SampleLibrary.stationsNamed("Kysten")) }
        tv.core.changed()
        compose.await("Radio Kysten")
        compose.await(problem)

        tv.core.serve("radio.starredStations") { SampleLibrary.list(emptyList()) }
        tv.core.serve("radio.countries") { SampleLibrary.countries() }
        tv.core.changed()
        compose.await(choose)
        hasNot(problem)
    }

    @Test
    fun aStationShowsItsLetterBecauseTheAppLoadsPicturesFromTheServerOnly() {
        open()
        tv.core.showStation()
        remote.go(Entry.NowPlaying)
        remote.awaitFocus("Pause")
        compose.await("Radio Kysten")
        assertEquals(emptyList<String>(), tv.core.calls.filter { "radio.baander.app" in it })
    }

    @Test
    fun aGridStandsWhereItWasWhenAnAlbumOfItIsLeft() {
        tv.core.serve("library.albums") { asked -> SampleLibrary.manyAlbums(asked) }
        open()
        remote.goUpTo("Albums")
        remote.awaitFocus("Album 0")
        repeat(60) { remote.down() }
        val album = remote.focused
        assertTrue(album, album.startsWith("Album 30"))
        remote.ok()
        remote.awaitFocus("Play")
        tv.core.isAnswering = false
        remote.back()
        remote.awaitFocus(album)
    }

    @Test
    fun anAccountWithMusicOnlyHasNoEntriesForTheRest() {
        tv.core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":["music"]}}""")
        open()
        remote.left()
        remote.down()
        assertEquals("Radio", remote.focused)
    }

    @Test
    fun aTvNeverOffersMagazinesPodcastsOrAudiobooks() {
        val others = """"ebooks","podcasts","audiobooks""""
        tv.core.show("library.mediaTypes", """{"value":{"types":["music",$others],"filled":["music",$others]}}""")
        open()
        remote.left()
        remote.down()
        assertEquals("Radio", remote.focused)
        remote.down()
        assertEquals("Search", remote.focused)
        // For a TV an account that sees nothing else has no library.
        tv.core.show("library.mediaTypes", """{"value":{"types":["music",$others],"filled":[$others]}}""")
        compose.await("Nothing to play yet")
        compose.await("no music, films or series")
        remote.go(Entry.Search)
        tv.gretheOnTv.search.field.edit { append("harb") }
        compose.await("Harbour 88")
        for (search in listOf("search.reading", "search.podcasts", "search.audiobooks")) assertTrue(search, search !in tv.core.followed)
    }

    @Test
    fun aTitleThatOneOfAGroupCannotSeeSaysSo() {
        open()
        tv.core.show("together", """{"members":["grethe","jon"],"starter":"grethe","warning":"Jon cannot see this movie, so Jon gets no progress."}""")
        remote.go(Entry.Movies)
        remote.awaitFocus("The Lamp Keeper")
        remote.down()
        remote.ok()
        compose.await("Jon cannot see this movie, so Jon gets no progress.")
        assertEquals("""{"titleKind":"movie","titleId":"lamp"}""", tv.core.last("together.look"))
    }

    @Test
    fun textAndControlsKeepTheMarginsOfTheTv() {
        open()
        for (entry in Entry.entries - Entry.Who) {
            remote.go(entry)
            compose.waitForIdle()
            val outside = compose.onAllNodes(hasText("", substring = true) or hasClickAction()).fetchSemanticsNodes().filter { node ->
                val place = node.boundsInRoot
                // What a list goes on with below or beside the margin comes in when it is chosen.
                val isWhole = place.width >= node.size.width - 1 && place.height >= node.size.height - 1
                isWhole && !place.isInside(Rect(96f, 54f, 1824f, 1026f)) && !node.isInScrolledRow()
            }
            assertEquals("$entry", emptyList<String>(), outside.map { "${it.config.getOrNull(SemanticsProperties.Text)} ${it.boundsInRoot}" })
        }
    }

    private fun Rect.isInside(other: Rect) = left >= other.left && top >= other.top && right <= other.right && bottom <= other.bottom

    private fun SemanticsNode.isInScrolledRow(): Boolean = generateSequence(parent) { it.parent }.any { it.config.contains(SemanticsActions.ScrollBy) }
}
