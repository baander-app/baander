package app.baander.design

import android.view.Window
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEvent
import androidx.compose.ui.test.ComposeUiTestConfig
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.junit4.ComposeContentTestRule
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performKeyInput
import androidx.compose.ui.test.performKeyPress
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.pressKey
import androidx.compose.ui.test.requestFocus
import androidx.compose.ui.unit.dp
import androidx.test.espresso.Espresso
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.shadows.ShadowDialog
import android.view.KeyEvent as NativeKeyEvent

private fun ComposeContentTestRule.showCardWithMenu(done: MutableList<String>) = setContent {
    BaanderTheme(Mood.Dark, form = Form.Phone) {
        Card(
            "Low Tide Radio",
            { done += "open" },
            Modifier.padding(40.dp).width(148.dp),
            menu = { listOf(MenuItem("Play next", Lucide.Play) { done += "play next" }, MenuItem("Go to artist") { done += "artist" }) },
        ) {}
    }
}

@RunWith(RobolectricTestRunner::class)
class OverlayByTouchTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val done = mutableListOf<String>()

    @Test
    fun holdingAnItemOpensItsMenuUnderTheFinger() {
        compose.showCardWithMenu(done)
        val card = compose.onNodeWithText("Low Tide Radio")
        card.performTouchInput { longClick(Offset(60f, 90f)) }

        val first = compose.onNodeWithText("Play next").fetchSemanticsNode()
        val fromCard = first.positionOnScreen - card.fetchSemanticsNode().positionOnScreen
        val toItsText = 5 * compose.density.density
        assertEquals(60f + toItsText, fromCard.x, 1f)
        assertEquals(90f + toItsText, fromCard.y, 1f)
        assertEquals(emptyList<String>(), done)

        compose.onNodeWithText("Play next").performClick()
        compose.onNodeWithText("Play next").assertDoesNotExist()
        assertEquals(listOf("play next"), done)
    }

    @Test
    fun theAnswersShareALineUntilAWordOfOneNeedsMoreThanItsPart() {
        var width by mutableStateOf(300.dp)
        compose.setContent {
            BaanderTheme(Mood.Dark, form = Form.Phone) {
                Answers(Modifier.width(width)) {
                    Button("Keep it", {})
                    Button("End subscription", {}, kind = ButtonKind.Primary)
                }
            }
        }
        fun place(label: String) = compose.onNodeWithText(label).fetchSemanticsNode().boundsInRoot
        fun assertBeside(part: Float) {
            assertEquals(part, place("Keep it").width / compose.density.density, 1f)
            assertEquals(part, place("End subscription").width / compose.density.density, 1f)
            assertEquals(place("Keep it").top, place("End subscription").top)
            assertEquals("Two lines of one make both higher.", place("Keep it").height, place("End subscription").height)
        }
        assertBeside(146f)
        width = 272.dp
        compose.waitForIdle()
        assertBeside(132f)
        width = 220.dp
        compose.waitForIdle()
        assertEquals(220f, place("Keep it").width / compose.density.density, 1f)
        assertEquals(8f, (place("End subscription").top - place("Keep it").bottom) / compose.density.density, 1f)
    }

    @Test
    fun aSheetLeavesTheVolumeKeysToThePageBelowIt() {
        val window = compose.activity.window
        val keys = mutableListOf<Int>()
        window.callback = object : Window.Callback by window.callback {
            override fun dispatchKeyEvent(event: NativeKeyEvent): Boolean = keys.add(event.keyCode)
        }
        compose.setContent { BaanderTheme(Mood.Dark, form = Form.Phone) { Sheet("Play on", {}) { Text("Study", TextRole.Body) } } }
        compose.onNodeWithText("Study").assertExists()
        compose.runOnUiThread {
            val sheet = checkNotNull(ShadowDialog.getLatestDialog().window).decorView
            for (key in listOf(NativeKeyEvent.KEYCODE_VOLUME_UP, NativeKeyEvent.KEYCODE_VOLUME_DOWN, NativeKeyEvent.KEYCODE_A)) {
                sheet.dispatchKeyEvent(NativeKeyEvent(NativeKeyEvent.ACTION_DOWN, key))
            }
        }
        assertEquals(listOf(NativeKeyEvent.KEYCODE_VOLUME_UP, NativeKeyEvent.KEYCODE_VOLUME_DOWN), keys)
    }

    @Test
    fun aPressBesideASheetClosesItAndOneOnItDoesNot() {
        compose.setContent {
            BaanderTheme(Mood.Dark, form = Form.Phone) {
                Sheet("Play on", { done += "close" }) { RadioRow("Living room TV", true, { done += "choose" }) }
            }
        }
        compose.onNodeWithText("Play on").performClick()
        compose.onNodeWithText("Living room TV").performClick()
        assertEquals(listOf("choose"), done)

        compose.onNodeWithText("Play on").performTouchInput {
            down(Offset(10f, -200f))
            up()
        }
        assertEquals(listOf("choose", "close"), done)
    }
}

@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
class OverlayByKeysTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>(ComposeUiTestConfig(inputMode = InputMode.Keyboard))

    private val done = mutableListOf<String>()

    @Test
    fun theMenuKeyOpensTheMenuWithItsFirstEntryFocused() {
        compose.showCardWithMenu(done)
        val card = compose.onNodeWithText("Low Tide Radio")
        for (key in listOf(Key.Menu, Key.F10)) {
            card.requestFocus()
            card.performKeyInput {
                if (key == Key.F10) keyDown(Key.ShiftLeft)
                pressKey(key)
                if (key == Key.F10) keyUp(Key.ShiftLeft)
            }
            compose.onNodeWithText("Play next").assertIsFocused().performKeyInput { pressKey(Key.DirectionDown) }
            compose.onNodeWithText("Go to artist").assertIsFocused()

            Espresso.pressBack()
            compose.onNodeWithText("Go to artist").assertDoesNotExist()
            card.assertIsFocused()
        }
        assertEquals(emptyList<String>(), done)
    }

    @Test
    fun holdingOkOnARemoteOpensTheMenu() {
        compose.showCardWithMenu(done)
        val card = compose.onNodeWithText("Low Tide Radio")
        card.requestFocus()
        card.performKeyInput { keyDown(Key.DirectionCenter) }
        compose.mainClock.advanceTimeBy(1_000)
        val first = compose.onNodeWithText("Play next").assertIsFocused()

        // Android sends the rest of the held key to the window of the menu.
        val held = { action: Int, repeat: Int -> KeyEvent(NativeKeyEvent(0, 0, action, NativeKeyEvent.KEYCODE_DPAD_CENTER, repeat)) }
        first.performKeyPress(held(NativeKeyEvent.ACTION_DOWN, 1))
        first.performKeyPress(held(NativeKeyEvent.ACTION_UP, 0))
        assertEquals(emptyList<String>(), done)

        first.performKeyInput { pressKey(Key.DirectionCenter) }
        assertEquals(listOf("play next"), done)
    }

    @Test
    fun aQuestionStartsOnTheAnswerThatChangesNothingAndBackGivesIt() {
        var asks by mutableStateOf(true)
        compose.setContent {
            BaanderTheme(form = Form.Tv) {
                if (asks) {
                    Question(
                        "Signe wants to play The Lamp Keeper here",
                        "Your music stops and this TV changes to Signe.",
                        accept = "Play",
                        onAccept = { done += "accept" },
                        decline = "Decline",
                        onDecline = {
                            done += "decline"
                            asks = false
                        },
                    )
                }
            }
        }
        compose.onNodeWithText("Decline").assertIsFocused()

        Espresso.pressBack()
        compose.onNodeWithText("Decline").assertDoesNotExist()
        assertEquals(listOf("decline"), done)
    }
}
