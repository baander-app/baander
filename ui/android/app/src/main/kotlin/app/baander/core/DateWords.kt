package app.baander.core

import android.icu.text.DateFormatSymbols
import android.icu.text.DateTimePatternGenerator
import android.icu.util.ULocale
import java.util.TimeZone
import kotlinx.serialization.json.JsonObject

/** How this device writes the days and months of issues and episodes, as the client core takes it. The dates are those of the Gregorian calendar everywhere. */
internal fun dateWords(device: ULocale = ULocale.getDefault(ULocale.Category.FORMAT)): JsonObject {
    val locale = device.setKeywordValue("calendar", "gregorian")
    val patterns = DateTimePatternGenerator.getInstance(locale)
    val names = DateFormatSymbols.getInstance(locale)
    return parametersOf(
        "day" to patterns.getBestPattern("yMMMMd"),
        "month" to patterns.getBestPattern("yMMMM"),
        "months" to names.getMonths(DateFormatSymbols.FORMAT, DateFormatSymbols.WIDE).toList(),
        "shortMonths" to names.getMonths(DateFormatSymbols.FORMAT, DateFormatSymbols.ABBREVIATED).toList(),
        "monthsAlone" to names.getMonths(DateFormatSymbols.STANDALONE, DateFormatSymbols.WIDE).toList(),
    )
}

/** The minutes that the clock of this device is ahead of UTC now. The client core has no time zone of its own. */
internal fun utcOffset(): Int = TimeZone.getDefault().getOffset(System.currentTimeMillis()) / 60_000
