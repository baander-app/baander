package app.baander.settings

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.test.espresso.Espresso
import app.baander.FLAT_SOUND
import app.baander.LIMIT
import app.baander.MIRA
import app.baander.PUBLIC_SERVER
import app.baander.TestApp
import app.baander.design.Accent
import app.baander.design.Mood
import app.baander.session
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The settings of somebody who is signed in. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class SettingsFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core

    @Before
    fun signIn() {
        core.show("session", session(PUBLIC_SERVER, MIRA))
        core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":["music"]}}""")
    }

    private fun open() {
        compose.setContent { app.Content() }
        await("Music")
        compose.onNodeWithContentDescription("Settings").performClick()
        await("Appearance")
    }

    private fun await(text: String) = compose.waitUntil(10_000) { compose.onAllNodes(hasText(text)).fetchSemanticsNodes().isNotEmpty() }
    private fun awaitCall(name: String, parameters: String) = compose.waitUntil("$name $parameters", 10_000) { core.last(name) == parameters }
    private fun press(text: String) = compose.onNodeWithText(text).performScrollTo().performClick()

    @Test
    fun withoutAPlayerThePageHasWhatNeedsNone() {
        open()
        compose.onNodeWithText("Limit on mobile data").assertDoesNotExist()
        compose.onNodeWithText("No effect on this device").assertDoesNotExist()
        for (row in listOf("Equalizer", "Loudness normalization", "Devices", "Server", "Sign out")) compose.onNodeWithText(row).performScrollTo().assertIsDisplayed()
        compose.onNodeWithText("Follows the system", useUnmergedTree = true).assertExists()
        compose.onNodeWithText(PUBLIC_SERVER, useUnmergedTree = true).assertExists()
    }

    @Test
    fun theLimitIsSwitchedInTheListAndChosenOnItsPage() {
        core.show("playback.qualityLimit", LIMIT)
        open()
        await("Limit on mobile data")
        compose.onNodeWithText("720p for video, 160 kbps for music", useUnmergedTree = true).assertExists()
        compose.onNodeWithContentDescription("Limit on mobile data").assertIsOn().performClick()
        awaitCall("playback.setQualityLimit", """{"on":false}""")

        press("Limit on mobile data")
        await("1080p")
        compose.onNodeWithText("720p").assertIsSelected()
        press("1080p")
        awaitCall("playback.setQualityLimit", """{"video":1080}""")
        press("96 kbps")
        awaitCall("playback.setQualityLimit", """{"music":96}""")
    }

    @Test
    fun theSettingsWithoutEffectAreNamed() {
        core.show("playback.unavailableSettings", """{"settings":["crossfeed","crossfade"]}""")
        open()
        await("No effect on this device")
        compose.onNodeWithText("Crossfeed, Crossfade", useUnmergedTree = true).assertExists()
        press("No effect on this device")
        await("Crossfeed")
    }

    @Test
    fun aPresetOfTheEqualizerIsSavedAtOnce() {
        core.answer("equalizer.change") { """{"settings":{"preset":"ROCK"},"changed":true}""" }
        open()
        compose.onNodeWithText("On, Flat", useUnmergedTree = true).assertExists()
        press("Equalizer")
        await("Rock")
        compose.onNodeWithText("Flat").assertIsSelected()
        press("Rock")
        awaitCall("equalizer.save", """{"settings":{"preset":"ROCK"}}""")
        assertEquals("""{"settings":$FLAT_SOUND,"change":{"eqMode":"graphic","preset":"ROCK"}}""", core.last("equalizer.change"))

        compose.onNode(hasText("Equalizer") and isToggleable()).performClick()
        awaitCall("settings.audio.change", """{"enabled":false}""")
    }

    @Test
    fun aCurveOfTheirOwnIsReplacedOnlyWhenThePersonSaysSo() {
        core.show("settings.audio", """{"payload":${FLAT_SOUND.replaceFirst("\"gain\":0", "\"gain\":3.5")},"loaded":true}""")
        core.answer("equalizer.change") { """{"settings":{"preset":"ROCK"},"changed":true}""" }
        open()
        compose.onNodeWithText("On, Your own settings", useUnmergedTree = true).assertExists()
        press("Equalizer")
        await("Your own settings")
        press("Rock")
        await("Replace your own settings?")
        press("Not now")
        compose.onNodeWithText("Replace your own settings?").assertDoesNotExist()
        assertNull(core.last("equalizer.save"))

        press("Rock")
        await("Replace your own settings?")
        press("Replace")
        awaitCall("equalizer.save", """{"settings":{"preset":"ROCK"}}""")
    }

    @Test
    fun loudnessNormalizationIsASwitchInTheList() {
        open()
        press("Loudness normalization")
        awaitCall("settings.audio.change", """{"normalizationEnabled":true}""")
        core.show("settings.audio", """{"payload":{"normalizationEnabled":true},"loaded":true}""")
        compose.onNodeWithText("Loudness normalization").assertIsOn()
    }

    @Test
    fun settingsThatAnotherDeviceHasChangedAreAskedAbout() {
        core.show("settings.audio", """{"payload":$FLAT_SOUND,"loaded":true,"conflict":7}""")
        open()
        await("Which sound settings do you want?")
        press("Use mine")
        awaitCall("settings.audio.keep", "{}")
    }

    @Test
    fun whatTheServerRefusesIsSaid() {
        core.refuse("settings.audio.change", "The server is being updated.")
        open()
        press("Loudness normalization")
        await("The server is being updated.")
    }

    @Test
    fun aThemeThatIsPickedStopsFollowingTheSystem() {
        open()
        press("Appearance")
        await("Follow the system")
        compose.onNodeWithText("Follow the system").assertIsOn()
        press("Warm")
        awaitCall("settings.saveThemeMood", """{"mood":"warm"}""")
        compose.onNodeWithText("Warm").assertIsSelected()
        compose.onNodeWithText("Follow the system").performScrollTo().assertIsOff()
        press("Emerald")
        awaitCall("settings.saveAccentColor", """{"color":"emerald"}""")

        Espresso.pressBack()
        await("Server")
        compose.onNodeWithText("Warm", useUnmergedTree = true).assertExists()
        // The next start has it before the server has answered.
        assertEquals(Look(follows = false, Mood.Warm, Accent.Emerald), LookStore(compose.activity).read())
    }

    @Test
    fun aTvIsSignedOutFromTheListOfDevices() {
        core.show(
            "devices.signedIn",
            """{"rows":[{"chainId":"chain-1","deviceName":"Living room TV","clientName":"Bånder TV","lastUsedAt":"2026-12-24T18:00:00+00:00"},
                {"chainId":"chain-2","deviceName":"Study","clientName":"Study","lastUsedAt":null}]}""",
        )
        open()
        compose.onNodeWithText("Signed in on 2 TVs and apps", useUnmergedTree = true).assertExists()
        press("Devices")
        await("Living room TV")
        compose.onNodeWithText("Bånder TV · Last used Dec 24, 2026", useUnmergedTree = true).assertExists()
        compose.onNodeWithText("Not used yet", useUnmergedTree = true).assertExists()
        press("Living room TV")
        await("Sign out Living room TV?")
        press("Sign out")
        awaitCall("devices.signOut", """{"chainId":"chain-1"}""")
        compose.waitUntil(10_000) { "devices.signedIn refresh" in core.calls }
    }

    @Test
    fun signingOutLeadsToTheSignInAndTheNextPersonBeginsAtTheLibrary() {
        core.answer("session.logout") {
            core.show("session", session(PUBLIC_SERVER))
            "null"
        }
        open()
        press("Sign out")
        await("Password")
        core.show("session", session(PUBLIC_SERVER, """{"id":"user_2","name":"Signe"}"""))
        await("Music")
        // The core goes on with what it has read for the first account until that is no longer followed.
        compose.onNodeWithContentDescription("Settings").performClick()
        await("Appearance")
        for (name in listOf("devices.signedIn", "settings.audio", "library.libraries")) assertEquals(name, 2, core.followed.count { it == name })
    }

    @Test
    fun pressingBackTwiceAtOnceGoesBackOnce() {
        open()
        press("Devices")
        await("No TV or other app is signed in")
        compose.mainClock.autoAdvance = false
        repeat(2) { compose.onNodeWithContentDescription("Back").performClick() }
        compose.mainClock.autoAdvance = true
        await("Appearance")
        compose.waitForIdle()
        compose.onNodeWithText("Appearance").assertIsDisplayed()
    }

    @Test
    fun aProblemStaysOnItsPage() {
        core.refuse("settings.audio.change", "The server is being updated.")
        open()
        press("Loudness normalization")
        await("The server is being updated.")
        press("Devices")
        await("No TV or other app is signed in")
        compose.onNodeWithText("The server is being updated.").assertDoesNotExist()
    }

    @Test
    fun aProblemDoesNotComeAlongWithAndroidsBack() {
        core.show("devices.signedIn", """{"rows":[{"chainId":"chain-1","deviceName":"Living room TV","clientName":"Bånder TV","lastUsedAt":null}]}""")
        core.refuse("devices.signOut", "The server is being updated.")
        open()
        press("Devices")
        await("Living room TV")
        press("Living room TV")
        await("Sign out Living room TV?")
        press("Sign out")
        await("The server is being updated.")
        Espresso.pressBack()
        await("Appearance")
        compose.onNodeWithText("The server is being updated.").assertDoesNotExist()
    }

    @Test
    fun theServerIsChangedFromTheSettingsAndBackLeadsToThem() {
        app.allowNetwork()
        open()
        press("Server")
        await("Or type an address")
        Espresso.pressBack()
        await("Appearance")
    }
}
