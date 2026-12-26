package app.baander.design

import org.junit.Assert.assertEquals
import org.junit.Test

class ScriptRulesTest {
    @Test
    fun theMostDemandingScriptSetsTheLineHeight() {
        assertEquals(ScriptRules.None, scriptRules("Lullaby для Łódź, 1:40"))
        assertEquals(ScriptRules(1.6f, tracked = false, isBurmese = false), scriptRules("Live in 東京"))
        assertEquals(ScriptRules(1.6f, tracked = false, isBurmese = false), scriptRules("밤편지"))
        assertEquals(ScriptRules(1.8f, tracked = false, isBurmese = false), scriptRules("夜 ภูเขา"))
        assertEquals(ScriptRules(2f, tracked = false, isBurmese = false), scriptRules("မြန်မာ and ภูเขา"))
    }

    @Test
    fun aTextThatIsAllBurmeseIsLarger() {
        assertEquals(ScriptRules(2f, tracked = false, isBurmese = true), scriptRules("မြန်မာ ၁၂၃, 4!"))
        assertEquals(ScriptRules(2f, tracked = false, isBurmese = false), scriptRules("မြန်မာ live"))
    }

    @Test
    fun aTimeHasHoursOnlyWhenItNeedsThem() {
        val times = listOf(0, 61, 3_599, 3_840).map { clock(kotlin.time.Duration.parse("${it}s")) }
        assertEquals(listOf("0:00", "1:01", "59:59", "1:04:00"), times)
    }
}
