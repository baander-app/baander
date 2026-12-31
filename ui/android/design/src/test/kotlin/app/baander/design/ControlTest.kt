package app.baander.design

import android.view.WindowManager
import androidx.activity.ComponentActivity
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.autofill.ContentType
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.toPixelMap
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.input.InputModeManager
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertHasClickAction
import androidx.compose.ui.test.assertHasNoClickAction
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotDisplayed
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTouchHeightIsEqualTo
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performKeyInput
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.pressKey
import androidx.compose.ui.test.requestFocus
import androidx.compose.ui.test.withKeyDown
import androidx.compose.ui.unit.dp
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
class ControlTest {
    @get:Rule
    val compose = createComposeRule()

    private lateinit var input: InputModeManager
    private val colors = palette(Mood.Dark, Accent.Violet)

    /** The content with 10 dp around it, in which a focus ring has room. */
    private fun show(form: Form = Form.Phone, content: @Composable () -> Unit) {
        compose.setContent {
            input = LocalInputModeManager.current
            BaanderTheme(Mood.Dark, form = form) { Column(Modifier.testTag("page").background(BaanderTheme.colors.background).padding(10.dp)) { content() } }
        }
    }

    private fun useKeys() = compose.runOnIdle { input.requestInputMode(InputMode.Keyboard) }

    private fun colorOnPage(x: Float, y: Float): Color {
        val pixels = compose.onNodeWithTag("page").captureToImage().toPixelMap()
        val density = compose.density.density
        return pixels[(x * density).toInt(), (y * density).toInt()]
    }

    private fun SemanticsNodeInteraction.assertRole(role: Role) = assert(SemanticsMatcher.expectValue(SemanticsProperties.Role, role))

    @Test
    fun aControlShowsPressedAndFocusedAndKeepsTheRingWhenItIsSwitched() {
        var isOn by mutableStateOf(false)
        show { IconButton(Lucide.Shuffle, "Shuffle", { isOn = !isOn }, on = isOn) }
        val button = compose.onNodeWithContentDescription("Shuffle")
        assertEquals("no ring", Color.Black, colorOnPage(34f, 7f))

        useKeys()
        button.requestFocus()
        assertEquals("ring", colors.ring, colorOnPage(34f, 7f))

        button.performKeyInput { pressKey(Key.DirectionCenter) }
        button.assertIsOn()
        assertEquals("ring after the switch", colors.ring, colorOnPage(34f, 7f))
        assertEquals("selected", colors.selected, colorOnPage(34f, 14f))

        button.performTouchInput { down(center) }
        compose.mainClock.advanceTimeBy(200)
        assertEquals("pressed", colors.pressed, colorOnPage(34f, 14f))
        button.performTouchInput { up() }
        button.assertIsOff()
        assertEquals("neither", Color.Black, colorOnPage(34f, 14f))
    }

    @Test
    fun onlyTheMenuShowsTheFocusWhileItIsOpen() {
        show { ListRow("Late Bloom", {}, menu = { listOf(MenuItem("Play next") {}) }) }
        useKeys()
        val row = compose.onNodeWithText("Late Bloom")
        row.requestFocus()
        compose.focusTopWindow()
        assertEquals(colors.ring, colorOnPage(34f, 7f))

        row.performKeyInput { pressKey(Key.Menu) }
        compose.focusTopWindow()
        assertEquals(Color.Black, colorOnPage(34f, 7f))

        compose.onNodeWithText("Play next").performClick()
        compose.focusTopWindow()
        assertEquals(colors.ring, colorOnPage(34f, 7f))
    }

    @Test
    fun buttonsHaveTheirNameAndRoomForAFinger() {
        show {
            Button("Shuffle", {})
            Button("Not available", {}, enabled = false)
            IconButton(Lucide.Monitor, "Play on another device", {})
            PlayButton(playing = true, {}, large = false)
            Notice("The server cannot be reached.", action = "Try again")
        }
        compose.onNodeWithText("Shuffle").assertRole(Role.Button).assertHasClickAction().assertTouchHeightIsEqualTo(48.dp)
        compose.onNodeWithText("Not available").assertIsNotEnabled()
        compose.onNodeWithContentDescription("Play on another device").assertRole(Role.Button).assertTouchHeightIsEqualTo(48.dp)
        compose.onNodeWithContentDescription("Pause").assertRole(Role.Button).assertTouchHeightIsEqualTo(48.dp)
        compose.onNodeWithText("Try again").assertTouchHeightIsEqualTo(48.dp)
    }

    @Test
    fun choicesSayWhatIsChosen() {
        var isLimited by mutableStateOf(true)
        show {
            SwitchRow("Limit on mobile data", isLimited, { isLimited = it }, subtitle = "720p for video")
            Switch(false, {}, "Loudness normalization")
            RadioRow("English subtitles", true, {})
            CheckRow("Study", false, {})
        }
        val limit = compose.onNodeWithText("Limit on mobile data").assertRole(Role.Switch).assertIsOn()
        limit.performClick().assertIsOff()
        compose.onNodeWithContentDescription("Loudness normalization").assertRole(Role.Switch).assertTouchHeightIsEqualTo(48.dp)
        compose.onNodeWithText("English subtitles").assertRole(Role.RadioButton).assertIsSelected()
        compose.onNodeWithText("Study").assertRole(Role.Checkbox).assertIsOff()
    }

    @Test
    fun placesAreTabsAndTheOpenOneIsSelected() {
        val opened = mutableListOf<Int>()
        show {
            Tabs(listOf("Home", "Albums"), 1, opened::add)
            BottomWords(listOf("Music", "Movies"), 0, opened::add)
            SidebarEntry("Artists", {}, level = SidebarLevel.Section, isCurrent = true)
        }
        compose.onNodeWithText("Albums").assertRole(Role.Tab).assertIsSelected().assertTouchHeightIsEqualTo(48.dp)
        compose.onNodeWithText("Music").assertRole(Role.Tab).assertIsSelected().assertTouchHeightIsEqualTo(48.dp)
        compose.onNodeWithText("Artists").assertRole(Role.Tab).assertIsSelected().assertTouchHeightIsEqualTo(48.dp)
        compose.onNodeWithText("Home").performClick()
        compose.onNodeWithText("Movies").performClick()
        assertEquals(listOf(0, 1), opened)
    }

    @Test
    fun theOpenTabIsInViewOnATv() {
        var current by mutableStateOf(6)
        val sections = listOf("Home", "Albums", "Artists", "Songs", "Playlists", "Genres", "Favorites")
        show(Form.Tv) { Box(Modifier.width(240.dp)) { Tabs(sections, current, {}) } }
        compose.onNodeWithText("Favorites").assertIsDisplayed()
        compose.onNodeWithText("Home").assertIsNotDisplayed()

        current = 0
        compose.onNodeWithText("Home").assertIsDisplayed()
    }

    @Test
    fun tabsThatDoNotFitGoOnInAnotherRow() {
        val sections = listOf("Home", "Albums", "Artists", "Songs", "Playlists", "Genres", "Favorites")
        var current by mutableStateOf(0)
        show { Box(Modifier.width(240.dp)) { Tabs(sections, current, {}) } }
        fun places() = sections.map { compose.onNodeWithText(it).assertIsDisplayed().assertTouchHeightIsEqualTo(48.dp).getUnclippedBoundsInRoot() }
        val places = places()
        assertTrue(places.last().top > places.first().top)
        assertTrue("None is cut.", places.all { it.right <= 250.dp })
        for (open in sections.indices) {
            current = open
            assertEquals("Each keeps its place while ${sections[open]} is open.", places, places())
        }
    }

    @Test
    fun aRowThatLeadsNowhereTakesNoPress() {
        show { ListRow("Part One", {}, enabled = false) }
        compose.onNodeWithText("Part One").assertHasNoClickAction()
    }

    @Test
    fun aRowIsReadAsOneItemAndSaysThatItPlays() {
        show { ListRow("Glass Harbour", {}, subtitle = "Lily Broberg", time = "4:03", isPlaying = true) }
        compose.onNodeWithText("Glass Harbour")
            .assertRole(Role.Button)
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Playing"))
            .assert(SemanticsMatcher("has the artist and the time") { node ->
                node.config[SemanticsProperties.Text].map { it.text } == listOf("Glass Harbour", "Lily Broberg", "4:03")
            })
    }

    @Test
    fun aFieldIsNamedByItsLabelAndSaysWhatIsWrong() {
        val email = TextFieldState()
        val password = TextFieldState("correct horse")
        show {
            Field(email, "Email", error = "This is not an email address.")
            Field(TextFieldState(), "Search", showLabel = false, placeholder = "Search your library")
            PasswordField(password, "Password")
        }
        compose.onNodeWithText("Password").assert(SemanticsMatcher.expectValue(SemanticsProperties.ContentType, ContentType.Password))
        compose.onNodeWithText("Email")
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.Error, "This is not an email address."))
            .performTextInput("grethe@baander.app")
        assertEquals("grethe@baander.app", email.text.toString())
        compose.onNodeWithContentDescription("Search").assertExists()

        val secret = compose.onNodeWithText("Password").assert(SemanticsMatcher.keyIsDefined(SemanticsProperties.Password))
        val hidden = secret.captureToImage().toPixelMap().buffer
        compose.onNodeWithContentDescription("Show password").assertIsOff().performClick().assertIsOn()
        assertFalse("The password is still hidden.", hidden.contentEquals(secret.captureToImage().toPixelMap().buffer))
    }

    @Test
    fun theTabKeyLeadsOutOfAFieldOfSeveralLines() {
        val note = TextFieldState("Show Ghita")
        show {
            Field(note, "Note", showLabel = false, lines = 3)
            Button("Save", {})
        }
        useKeys()
        val field = compose.onNodeWithContentDescription("Note")
        field.requestFocus()
        field.performKeyInput {
            pressKey(Key.Enter)
            pressKey(Key.Tab)
        }
        compose.onNodeWithText("Save").assertIsFocused()
        assertEquals("Show Ghita\n", note.text.toString())
        compose.onNodeWithText("Save").performKeyInput { withKeyDown(Key.ShiftLeft) { pressKey(Key.Tab) } }
        field.assertIsFocused()
    }

    @Test
    fun theArrowsLandOnTheOpenEntryOfTheRail() {
        show(Form.Tv) {
            Row {
                TvRail(listOf("Music", "Movies", "TV", "Radio"), 3, {})
                TvTile("Low Tide Radio", {}) {}
            }
        }
        useKeys()
        val tile = compose.onNodeWithText("Low Tide Radio")
        tile.requestFocus()
        tile.performKeyInput { pressKey(Key.DirectionLeft) }
        compose.onNodeWithText("Radio").assertIsFocused()

        compose.onNodeWithText("Radio").performKeyInput { pressKey(Key.DirectionUp) }
        compose.onNodeWithText("TV").assertIsFocused()
    }

    @Test
    fun aPageCanGiveTheFocusToAnyEntryOfTheRail() {
        val places = List(3) { FocusRequester() }
        show(Form.Tv) { TvRail(listOf("Music", "Movies", "TV"), 0, {}, places = places) }
        useKeys()
        compose.runOnIdle { places[2].requestFocus() }
        compose.onNodeWithText("TV").assertIsFocused()
        compose.runOnIdle { places[0].requestFocus() }
        compose.onNodeWithText("Music").assertIsFocused()
    }

    @Test
    fun somebodyWhoSharesATvIsChosenWithAnotherAndHasAMenu() {
        val done = mutableListOf<String>()
        var chosen by mutableStateOf<Boolean?>(null)
        show(Form.Tv) { PersonTile("Grethe", { done += "press" }, note = "PIN", icon = Lucide.Lock, isChosen = chosen, menu = { listOf(MenuItem("Sign out") { done += "out" }) }) }
        val tile = compose.onNodeWithText("Grethe")
        tile.assertRole(Role.Button)
        tile.assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.Selected))
        tile.performClick()
        tile.performTouchInput { longClick() }
        compose.onNodeWithText("Sign out").performClick()
        assertEquals(listOf("press", "out"), done)
        chosen = true
        tile.assertIsSelected()
    }

    @Test
    fun aCodeHasSixDigitsAlsoWhenItIsPasted() {
        val code = TextFieldState()
        show { CodeField(code, "Code", error = "That code was not accepted.") }
        val field = compose.onNodeWithContentDescription("Code")
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.ContentType, AuthenticatorCode))
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.Error, "That code was not accepted."))
        field.performTextInput("Code: 482 1")
        assertEquals("4821", code.text.toString())
        field.performTextInput("9375")
        assertEquals("482193", code.text.toString())
        compose.onNodeWithText("That code was not accepted.").assert(SemanticsMatcher.keyIsDefined(SemanticsProperties.LiveRegion))
    }

    @Test
    fun enterOnAKeyboardSubmitsAPasswordAndACode() {
        val submitted = mutableListOf<String>()
        show {
            PasswordField(TextFieldState("correct horse"), "Password", onSubmit = { submitted += "password" })
            CodeField(TextFieldState("482193"), "Code", onSubmit = { submitted += "code" })
        }
        compose.onNodeWithText("Password").performClick().performKeyInput { pressKey(Key.Enter) }
        compose.onNodeWithContentDescription("Code").performClick().performKeyInput { pressKey(Key.Enter) }
        assertEquals(listOf("password", "code"), submitted)
    }

    @Test
    fun aSwitchRowWithMoreToItOpensThatFromItsText() {
        var isLimited by mutableStateOf(true)
        var opened = 0
        show { SwitchRow("Limit on mobile data", isLimited, { isLimited = it }, subtitle = "720p for video", onOpen = { opened++ }) }
        compose.onNodeWithText("Limit on mobile data").assertRole(Role.Button).performClick()
        assertEquals("opened", 1, opened)
        val switch = compose.onNodeWithContentDescription("Limit on mobile data").assertRole(Role.Switch).assertTouchHeightIsEqualTo(48.dp)
        switch.assertIsOn().performClick().assertIsOff()
        assertEquals("opened by the switch", 1, opened)
    }

    @Test
    fun theButtonOfAPersonShowsTheirFirstLetterAndSaysWhatItOpens() {
        show {
            PersonButton("signe", "Settings", {})
            BackBar("Devices", {})
        }
        compose.onNodeWithContentDescription("Settings").assertRole(Role.Button).assertTouchHeightIsEqualTo(48.dp)
        compose.onNodeWithContentDescription("Back").assertRole(Role.Button).assertTouchHeightIsEqualTo(48.dp)
        val initials = listOf("signe", " Østen", "\uD83C\uDFA7 Anna", "李雷", "").map(::initialOf)
        assertEquals(listOf("S", "Ø", "\uD83C\uDFA7", "李", ""), initials)
    }
}

/** What stays out of screenshots and of the list of recent apps. */
@RunWith(RobolectricTestRunner::class)
class SecretWindowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val isSecret get() = compose.runOnIdle { compose.activity.window.attributes.flags and WindowManager.LayoutParams.FLAG_SECURE != 0 }

    @Test
    fun aPasswordIsSecretWhileItIsShownAndACodeAlways() {
        var hasPassword by mutableStateOf(true)
        var hasCode by mutableStateOf(false)
        compose.setContent {
            BaanderTheme(Mood.Dark, form = Form.Phone) {
                Column {
                    if (hasPassword) PasswordField(TextFieldState("correct horse"), "Password")
                    if (hasCode) CodeField(TextFieldState(), "Code")
                }
            }
        }
        assertFalse("hidden password", isSecret)
        compose.onNodeWithContentDescription("Show password").performClick()
        assertTrue("shown password", isSecret)

        // The page with the code comes before the one with the password has gone.
        hasCode = true
        assertTrue(isSecret)
        hasPassword = false
        assertTrue("code", isSecret)
        hasCode = false
        assertFalse("neither", isSecret)
    }
}
