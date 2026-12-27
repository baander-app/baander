package app.baander

import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.lifecycle.SavedStateHandle
import app.baander.client.ClientFailure
import com.github.takahirom.roborazzi.ExperimentalRoborazziApi
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.util.TimeZone
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

/**
 * Compares every page outside the library with its picture in `src/test/screenshots`, on a phone in both looks and on a
 * tablet in the dark one.
 */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class PageScreenshotTest(private val page: Sample, private val screen: Screen, private val isDark: Boolean, private val textSize: Int) {
    enum class Screen(val qualifiers: String) { Phone("w412dp-h892dp-hdpi"), Tablet("w1280dp-h800dp-land-mdpi") }

    /** How a page comes about: what the core shows, where the app opens, what is pressed, and what tells that it is there. */
    enum class Sample(val pressed: List<String>, val shown: String, val prepare: TestApp.() -> Unit) {
        FindServer(emptyList(), "Find your server", {}),
        Servers(emptyList(), "Study", {
            allowNetwork()
            core.show(
                "servers.nearby",
                """{"servers":[{"name":"Living room server","url":"$PUBLIC_SERVER"},{"name":"Study","url":"$HOME_SERVER"}]}""",
            )
        }),
        ServersWithoutNetwork(listOf("Type an address instead"), "Your servers", {}),
        NoServer(listOf("Connect"), "There is no Bånder server at this address.", {
            allowNetwork()
            left("Servers", address = "https://baander.app")
            core.refuse("server.check", "There is no Bånder server at this address.", "no_baander_server")
        }),
        NetworkBlocked(emptyList(), "Open settings", { left("Servers", "NetworkBlocked") }),
        SignIn(listOf("Living room server"), HOME_NOTICE, {
            allowNetwork()
            left("Servers", email = "mira@baander.app")
            core.show("servers.nearby", """{"servers":[{"name":"Living room server","url":"$HOME_SERVER"}]}""")
            core.answer("server.check") { homeServer("Living room server") }
        }),
        Code(listOf("Sign in", "Continue"), "That code was not accepted. Wait for the next code and try again.", {
            left("Servers", "SignIn", email = "mira@baander.app")
            core.show("session", session(PUBLIC_SERVER))
            var tries = 0
            core.answer("session.login") {
                throw if (tries++ == 0) ClientFailure("", "AUTH_TOTP_REQUIRED", 401)
                else ClientFailure("That code was not accepted. Wait for the next code and try again.", "AUTH_INVALID_CREDENTIALS", 401)
            }
        }),
        NoKeys(emptyList(), "Nobody can sign in on this device", {
            keyStore = keyStore.copy(usable = false, summary = "This device cannot keep the key of a sign-in. Android’s key storage failed.")
        }),
        VerifyEmail(listOf("Send the email again"), "A new link is on its way. Check your inbox and spam folder.", {
            core.show("session", session(PUBLIC_SERVER, """{"id":"user_1","name":"Mira","email":"mira@baander.app","awaitsVerification":true}"""))
            core.answer("session.resendVerificationEmail") { """{"message":"A new link is on its way. Check your inbox and spam folder."}""" }
        }),
        NoLibrary(emptyList(), "Nothing to play yet", {
            signedIn()
            core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":[]}}""")
        }),
        HomeWithoutServer(emptyList(), "The server cannot be reached.", {
            signedIn()
            core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":null}}""")
            core.show("library.libraries", """{"rows":[],"failure":{"message":"The server cannot be reached.","code":"server_unreachable"}}""")
        }),
        Settings(listOf("Settings"), "Limit on mobile data", { signedIn() }),
        QualityLimit(listOf("Settings", "Limit on mobile data"), "1080p", { signedIn() }),
        Equalizer(listOf("Settings", "Equalizer"), "Rock", { signedIn() }),
        ReplaceOwnCurve(listOf("Settings", "Equalizer", "Rock"), "Replace your own settings?", {
            signedIn()
            core.show("settings.audio", """{"payload":${FLAT_SOUND.replace("FLAT", "")},"loaded":true}""")
        }),
        WithoutEffect(listOf("Settings", "No effect on this device"), "They change nothing here.", { signedIn() }),
        Appearance(listOf("Settings", "Appearance"), "Accent color", { signedIn() }),
        Devices(listOf("Settings", "Devices"), "Bedroom TV", { signedIn() }),
        SignOutDevice(listOf("Settings", "Devices", "Bedroom TV"), "Sign out Bedroom TV?", { signedIn() }),
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun thePageLooksAsRecorded() {
        TimeZone.setDefault(TimeZone.getTimeZone("Europe/Copenhagen"))
        RuntimeEnvironment.setQualifiers("en-rUS-${screen.qualifiers.substringBeforeLast('-')}-${if (isDark) "night" else "notnight"}-${screen.qualifiers.substringAfterLast('-')}")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        val app = TestApp().apply(page.prepare)
        var drawing by mutableIntStateOf(0)
        compose.setContent { key(drawing) { app.Content() } }
        if (page == Sample.Code) app.start.password.edit { append("correct horse") }
        for (label in page.pressed) {
            if (label == "Continue") app.start.code.edit { append("482193") }
            press(label)
        }
        await(page.shown)
        if (page == Sample.SignIn) app.start.password.edit { append("correct horse") }
        if (page == Sample.Code) {
            app.start.code.edit { append("4821") }
            // Robolectric does not always draw a field again whose text has changed. A new one is drawn with its text.
            compose.runOnIdle { drawing++ }
        }
        // Without it the picture can miss a last change of a text that leaves everything in its place.
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/$page-$screen-${if (isDark) "Dark" else "Light"}-$textSize.png")
        compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    private fun await(text: String) =
        compose.waitUntil(text, 10_000) { compose.onAllNodes(hasText(text, substring = true)).fetchSemanticsNodes().isNotEmpty() }

    private fun press(label: String) {
        if (label == "Settings") {
            await("Music")
            val way = if (screen == Screen.Phone) hasContentDescription(label) else hasText("Account and settings")
            return compose.onNode(way).performClick().let {}
        }
        await(label)
        val target = compose.onNode(hasText(label) and hasClickAction())
        val scrolling = compose.onAllNodes(hasText(label) and hasClickAction() and hasAnyAncestor(hasScrollAction()))
        if (scrolling.fetchSemanticsNodes().isNotEmpty()) target.performScrollTo()
        target.performClick()
        compose.waitForIdle()
    }

    companion object {
        @JvmStatic
        @Parameters(name = "{0}, {1}, dark {2}, {3} percent")
        fun cases() = Sample.entries.flatMap { page ->
            Screen.entries.flatMap { screen ->
                val looks = if (screen == Screen.Phone) listOf(true, false) else listOf(true)
                looks.flatMap { isDark -> listOf(100, 200).map { arrayOf<Any>(page, screen, isDark, it) } }
            }
        }
    }
}

/** Android has kept these pages and texts of an earlier time. */
private fun TestApp.left(vararg pages: String, address: String = "", email: String = "") {
    saved = SavedStateHandle(
        mapOf(
            "start" to Bundle().apply {
                putStringArrayList("pages", arrayListOf(*pages))
                putString("address", address)
                putString("email", email)
            },
        ),
    )
}

private fun TestApp.signedIn() {
    core.show("session", session(PUBLIC_SERVER, MIRA))
    core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":["music"]}}""")
    core.show("playback.qualityLimit", LIMIT)
    core.show("playback.unavailableSettings", """{"settings":["crossfade"]}""")
    core.show("settings.audio", """{"payload":${FLAT_SOUND.replace("FLAT", "ROCK").replace("false", "true")},"loaded":true}""")
    core.show(
        "devices.signedIn",
        """{"rows":[
            {"chainId":"1","deviceName":"Living room TV","clientName":"Bånder TV","lastUsedAt":"2026-12-26T18:00:00+00:00"},
            {"chainId":"2","deviceName":"Bedroom TV","clientName":"Bånder TV","lastUsedAt":"2026-12-19T18:00:00+00:00"},
            {"chainId":"3","deviceName":"Symfonium","clientName":"Symfonium","lastUsedAt":"2026-11-02T18:00:00+00:00"},
            {"chainId":"4","deviceName":"Study","clientName":"Bånder TV","lastUsedAt":null}]}""",
    )
}
