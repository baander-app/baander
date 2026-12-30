package app.baander.tv

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import app.baander.HOME_SERVER
import app.baander.TestApp
import app.baander.await
import app.baander.awaitPictures
import app.baander.checkAccessibility
import app.baander.playing.SamplePlaying.serveLyrics
import app.baander.playing.SamplePlaying.showSong
import app.baander.viewing.SampleFilm
import com.github.takahirom.roborazzi.ExperimentalRoborazziApi
import com.github.takahirom.roborazzi.captureScreenRoboImage
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

/** Compares every page of the TV with its picture in `src/test/screenshots`. */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class TvScreenshotTest(private val page: Sample, private val textSize: Int) {
    /** How a page comes about: what it shows when it is there, the keys that lead to it, and what the core has. */
    enum class Sample(val shown: String, val way: Remote.() -> Unit = {}, val prepare: TestApp.() -> Unit = {}) {
        Servers("Living room server", { awaitFocus("Living room") }, {
            allowNetwork()
            core.show("members", household(server = ""))
            core.show("servers.nearby", """{"servers":[{"name":"Living room server","url":"$HOME_SERVER"}]}""")
        }),
        Code("HRBR-4821", { awaitFocus("Cancel") }, {
            core.show("members", household())
            core.show("members.pair", """{"state":"waiting","code":{"userCode":"HRBR-4821","address":"https://music.baander.app/device","qr":${modules()}}}""")
        }),
        Picker("Jonas", { awaitFocus("Grethe") }, { core.show("members", household(member("Grethe"), member("Signe", asks = "pin"), member("Jonas"))) }),
        Together("The TV shows the pages of Grethe.", { awaitFocus("Grethe"); down(); ok(); awaitFocus("Grethe"); ok(); right(); ok() }, {
            core.show("members", household(member("Grethe"), member("Signe", asks = "pin"), member("Jonas")))
        }),
        Pin("That PIN is incorrect.", { awaitFocus("Signe"); ok(); awaitFocus("1"); ok(); repeat(4) { down() }; ok(); awaitFocus("Continue") }, {
            core.show("members", household(member("Signe", asks = "pin")))
            core.refuse("members.unlock", "That PIN is incorrect. 4 attempts left.", "pin_wrong")
        }),
        Music("Recently played"),
        Albums("Brushes on Slate", { goUpTo("Albums"); awaitFocus("Brushes on Slate") }),
        Songs("After the Frost", { goUpTo("Songs"); awaitFocus("After the Frost") }),
        Album("Antenna Hill", { ok(); awaitFocus("Play") }),
        Artist("1 album", { goUpTo("Artists"); awaitFocus("Buster Larsen"); ok(); awaitFocus("Play") }),
        Playlist("5 songs · 20 min", { down(); down(); ok(); awaitFocus("Play") }),
        SongMenu("Play next", { ok(); awaitFocus("Play"); right(); right(); menu(); awaitFocus("Play next") }),
        Movies("Continue watching", { go(Entry.Movies); awaitFocus("The Lamp Keeper") }),
        Movie("Start over", { go(Entry.Movies); awaitFocus("The Lamp Keeper"); down(); ok(); awaitFocus("Resume") }),
        Tv("Up next", { go(Entry.Tv); awaitFocus("Harbour Watch") }),
        Series("Fog Signal", { go(Entry.Tv); awaitFocus("Harbour Watch"); down(); ok(); awaitFocus("Resume") }),
        Radio("Station Amager", { go(Entry.Radio); awaitFocus("Radio Kysten") }),
        Countries("Norway", { go(Entry.Radio); awaitFocus("Radio Kysten"); up(); ok(); awaitFocus("a") }),
        Search("Albums", {
            go(Entry.Search); awaitFocus("a"); right(); down(); ok(); up(); left(); ok()
        }),
        NowPlaying("If I break you with a pebble", { go(Entry.NowPlaying); awaitFocus("Pause") }, {
            core.serveLyrics()
            core.showSong()
        }),
        Queue("Boats We Didn’t Take", { go(Entry.NowPlaying); awaitFocus("Pause"); right(); right(); if (focused != "Queue") down(); ok(); down() }, { core.showSong(1) }),
        Film("A Light on Skerry Nine", { awaitFocus("Pause") }, { SampleFilm(core).tell("canSkipIntro" to true) }),
        FilmTracks("Subtitles", { awaitFocus("Pause"); right(); right(); right(); ok(); awaitFocus("Dansk") }, { SampleFilm(core).tell() }),
        FilmEnds("Up next: Slack Water", { awaitFocus("Cancel") }, { SampleFilm(core).tell("nextEpisode" to """{"title":"Slack Water","seconds":8}""") }),
        FilmFailed("Try again", { awaitFocus("Try again") }, { SampleFilm(core).tell("state" to "error", "error" to "The server cannot be reached.") }),
        Send("Switch to Signe?", { awaitFocus("Decline") }, {
            core.show("members.send", """{"question":{"member":"signe","name":"Signe","title":"Switch to Signe?","message":"Signe sent a movie to this TV.","secondsLeft":23}}""")
        }),
        SendFailed("What Signe sent does not play", { awaitFocus("Close") }, {
            core.show("members.send", """{"failure":{"name":"Signe","message":"Signe's send could not be played (unknown).",
                "interrupted":{"member":"grethe","name":"Grethe","position":754,"resumeText":"Resume Grethe's movie"}}}""")
        }),
        Settings("Crossfade", { go(Entry.Settings); awaitFocus("Your PIN") }),
        SignOut("Sign Grethe out of this TV?", { go(Entry.Settings); awaitFocus("Your PIN"); down(); ok(); awaitFocus("Not now") }),
        WithoutServer("The server cannot be reached.", { awaitFocus("Try again") }, {
            core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":null}}""")
            core.show("library.libraries", """{"rows":[],"failure":{"message":"The server cannot be reached.","code":"server_unreachable"}}""")
        }),
    }

    @get:Rule(order = 0)
    val device = TvDevice()

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun thePageLooksAsRecorded() {
        RuntimeEnvironment.setQualifiers("en-rUS-w960dp-h540dp-land-notnight-hdpi")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        val tv = tvOf(member("Grethe", isActive = true)).apply(page.prepare)
        val remote = Remote(compose)
        compose.setContent { tv.OnTv() }
        compose.waitForIdle()
        if (tv.household.pages.isEmpty() && tv.household.serverPages.isEmpty() && page !in BEGINS_ELSEWHERE) remote.awaitFocus("Low Tide Radio")
        page.way(remote)
        compose.await(page.shown)
        if (tv.household.household?.active != null) compose.awaitPictures(tv.gretheOnTv.covers)
        remote.giveFocusToTopWindow()
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Tv$page-$textSize.png")
        compose.checkAccessibility(isTv = true)
    }

    companion object {
        /** What lies over the start page of the music from the beginning. */
        private val BEGINS_ELSEWHERE = listOf(Sample.WithoutServer, Sample.Film, Sample.FilmTracks, Sample.FilmEnds, Sample.FilmFailed, Sample.Send, Sample.SendFailed)

        @JvmStatic
        @Parameters(name = "{0}, {1} percent")
        fun cases() = Sample.entries.flatMap { page -> listOf(100, 200).map { arrayOf<Any>(page, it) } }
    }
}

/** Something like a QR code. */
private fun modules(): String = (0 until 29).joinToString(prefix = "[", postfix = "]") { y ->
    (0 until 29).joinToString(prefix = "[", postfix = "]") { x -> "${x in 2..26 && y in 2..26 && (x * 7 + y * 13 + x * y) % 3 == 0}" }
}
