package app.baander.core

import android.content.Context
import android.icu.util.ULocale
import androidx.test.core.app.ApplicationProvider
import java.time.Instant
import java.util.TimeZone
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

@RunWith(RobolectricTestRunner::class)
class DateWordsTest {
    private fun patterns(language: String) = Item(dateWords(ULocale.forLanguageTag(language))).run { text("day") to text("month") }

    @Test
    fun aDayAndAMonthAreWrittenAsInEachCountry() {
        assertEquals("MMMM d, y" to "MMMM y", patterns("en-US"))
        assertEquals("d MMMM y" to "MMMM y", patterns("en-GB"))
        assertEquals("d. MMMM y" to "MMMM y", patterns("da-DK"))
        assertEquals("y年M月d日" to "y年M月", patterns("ja-JP"))
    }

    @Test
    fun aMonthOfAnIssueIsOneOfTheGregorianCalendar() {
        // Thailand counts its years otherwise, and Iran its months too.
        for (language in listOf("th-TH", "fa-IR")) {
            val words = Item(dateWords(ULocale.forLanguageTag(language)))
            assertEquals(language, 12, words.texts("months").size)
            assertEquals(language, false, 'G' in words.text("day"))
        }
        assertEquals("ژانویهٔ", Item(dateWords(ULocale.forLanguageTag("fa-IR"))).texts("months").first())
    }

    @Test
    fun aTimeIsThatOfTheZoneInWhichTheDeviceIsNow() {
        val context = ApplicationProvider.getApplicationContext<Context>()
        val before = TimeZone.getDefault()
        fun timeIn(zone: String): String {
            TimeZone.setDefault(TimeZone.getTimeZone(zone))
            return dayAndTime(Instant.parse("2026-12-28T17:03:00Z"), context)
        }
        try {
            for ((zone, time) in listOf("Europe/Copenhagen" to "6:03", "UTC" to "5:03", "Asia/Tokyo" to "2:03")) {
                val words = timeIn(zone)
                assertEquals("$zone: $words", true, time in words)
            }
        } finally {
            TimeZone.setDefault(before)
        }
    }

    @Test
    fun aMonthAloneCanHaveAnotherFormThanAfterADay() {
        val words = Item(dateWords(ULocale.forLanguageTag("pl-PL")))
        assertEquals("sty", words.texts("shortMonths").first())
        assertEquals("stycznia" to "styczeń", words.texts("months").first() to words.texts("monthsAlone").first())
    }
}
