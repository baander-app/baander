package app.baander.reading

import android.icu.text.DateFormatSymbols
import android.icu.text.DateTimePatternGenerator
import android.icu.util.ULocale
import app.baander.core.parametersOf
import kotlinx.serialization.json.JsonObject

/** How this device writes the day or the month of an issue, as the client core takes it. The dates are those of the Gregorian calendar everywhere. */
internal fun dateWords(device: ULocale = ULocale.getDefault(ULocale.Category.FORMAT)): JsonObject {
    val locale = device.setKeywordValue("calendar", "gregorian")
    val patterns = DateTimePatternGenerator.getInstance(locale)
    val names = DateFormatSymbols.getInstance(locale)
    return parametersOf(
        "day" to patterns.getBestPattern("yMMMMd"),
        "month" to patterns.getBestPattern("yMMMM"),
        "months" to names.getMonths(DateFormatSymbols.FORMAT, DateFormatSymbols.WIDE).toList(),
        "monthsAlone" to names.getMonths(DateFormatSymbols.STANDALONE, DateFormatSymbols.WIDE).toList(),
    )
}
