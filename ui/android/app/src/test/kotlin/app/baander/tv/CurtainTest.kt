package app.baander.tv

import android.view.inspector.WindowInspector
import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.lifecycle.Lifecycle
import app.baander.await
import kotlinx.coroutines.flow.MutableStateFlow
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** What somebody sees who opens the app on a TV that was hidden, and perhaps switched off. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w960dp-h540dp-land-xhdpi")
class CurtainTest {
    @get:Rule(order = 0)
    val device = TvDevice()

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<ComponentActivity>()
    private val remote = Remote(compose)
    private val tv = tvOf(member("Grethe", isActive = true, hasPin = true), member("Jon"))
    private val isUpToDate = MutableStateFlow(true)
    private lateinit var curtain: Curtain

    private fun open() {
        compose.runOnUiThread { curtain = Curtain(compose.activity, tv.household, isUpToDate) }
        compose.setContent { tv.OnTv(curtain::open) }
        compose.waitForIdle()
    }

    /** Whether it lies over every window of the app, or over none. */
    private fun isClosed(): Boolean = compose.runOnIdle {
        val covered = WindowInspector.getGlobalWindowViews().map { it.foreground != null }.distinct()
        assertEquals(listOf(curtain.isClosed), covered)
        curtain.isClosed
    }

    private fun home() {
        compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)
        isUpToDate.value = false
        assertTrue(isClosed())
    }

    private fun comeBack() {
        compose.activityRule.scenario.moveToState(Lifecycle.State.RESUMED)
        assertTrue(isClosed())
    }

    /** With a menu of the member open, which has a window of its own. */
    private fun openMenu() {
        open()
        assertFalse(isClosed())
        remote.awaitFocus("Low Tide Radio")
        remote.menu()
        compose.await("Add to queue")
        assertEquals(2, WindowInspector.getGlobalWindowViews().size)
    }

    @Test
    fun whoeverOpensATvThatWasOffSeesThePickerAndNothingOfTheMemberBefore() {
        openMenu()
        home()
        comeBack()
        tv.core.show("members", household(member("Grethe", asks = "pin"), member("Jon")))
        isUpToDate.value = true
        compose.waitForIdle()
        assertFalse(isClosed())
        compose.onNodeWithText("Who’s listening?").assertIsDisplayed()
        for (text in listOf("Add to queue", "Low Tide Radio")) assertEquals(text, 0, compose.onAllNodesWithText(text).fetchSemanticsNodes().size)
    }

    @Test
    fun whoeverOnlyWentHomeGoesOnWhereTheyWere() {
        openMenu()
        repeat(2) {
            home()
            comeBack()
            isUpToDate.value = true
            compose.waitForIdle()
            assertFalse(isClosed())
            compose.onNodeWithText("Add to queue").assertIsDisplayed()
        }
    }

    @Test
    fun aTvThatIsSwitchedOffAndOnBeforeTheAppIsHiddenClosesToo() {
        open()
        isUpToDate.value = false
        assertTrue(isClosed())
        isUpToDate.value = true
        assertFalse(isClosed())
    }

    @Test
    fun thePinsOfAGroupDoNotWaitForTheNextPerson() {
        tv.core.show("members", household(member("Grethe", asks = "pin"), member("Jon")))
        open()
        val household = tv.household
        compose.runOnIdle {
            household.chooseSeveral()
            for (each in household.household!!.members) household.toggle(each)
            household.startTogether()
            household.enterPin(household.pages.last() as HouseholdPage.Pin, "1111")
        }
        compose.waitUntil { tv.core.last("together.start") != null }
        tv.core.calls.clear()
        compose.runOnIdle { household.chooseSeveral() }

        home()
        comeBack()
        isUpToDate.value = true
        compose.waitForIdle()
        assertEquals(listOf<HouseholdPage>(HouseholdPage.Who), household.pages.toList())
        compose.runOnIdle {
            household.chooseSeveral()
            assertEquals(emptyList<String>(), household.chosen.toList())
            household.toggle(household.household!!.member("grethe")!!)
            household.startTogether()
        }
        compose.await("PIN of Grethe")
        assertEquals(null, tv.core.last("together.start"))
    }
}
