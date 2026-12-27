package app.baander.settings

import app.baander.design.Mood
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** The same answers as `settings/appearance.cpp` of the client core gives. */
class LookTest {
    @Test
    fun theLookFollowsTheSystemUntilAMoodIsPickedHereOrTheAccountHasALightOne() {
        assertTrue(Look().followsSystem)
        assertTrue(Look(mood = Mood.Dark).followsSystem)
        assertFalse(Look(mood = Mood.Warm).followsSystem)
        assertTrue(Look(follows = true, mood = Mood.Warm).followsSystem)
        assertFalse(Look(follows = false).followsSystem)
    }

    @Test
    fun aLightSystemGetsTheLightMoodOfTheAccount() {
        assertEquals(Mood.Dark, Look().moodShown(systemIsDark = true))
        assertEquals(Mood.Balanced, Look().moodShown(systemIsDark = false))
        assertEquals(Mood.Dark, Look(follows = true, mood = Mood.Warm).moodShown(systemIsDark = true))
        assertEquals(Mood.Warm, Look(follows = true, mood = Mood.Warm).moodShown(systemIsDark = false))
        assertEquals(Mood.Cool, Look(follows = false, mood = Mood.Cool).moodShown(systemIsDark = true))
        assertEquals(Mood.Dark, Look(follows = false).moodShown(systemIsDark = false))
    }
}
