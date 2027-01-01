package app.baander.core

import android.content.Context
import android.icu.text.DateFormat
import android.icu.text.DateFormatSymbols
import android.icu.text.DateTimePatternGenerator
import android.icu.util.TimeZone as IcuTimeZone
import android.icu.util.ULocale
import android.text.format.DateFormat.is24HourFormat
import java.time.Instant
import java.time.OffsetDateTime
import java.time.format.DateTimeParseException
import java.util.Date
import java.util.TimeZone
import kotlinx.serialization.json.JsonObject

/** How this device writes the days and months of issues and episodes, as the client core takes it. The dates are those of the Gregorian calendar everywhere. */
internal fun dateWords(device: ULocale = ULocale.getDefault(ULocale.Category.FORMAT)): JsonObject {
    val locale = device.gregorian()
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

/** A time of the server. Before Android 14 `Instant` itself reads no offset such as `+00:00`. */
internal fun instantOf(text: String): Instant? = try {
    OffsetDateTime.parse(text).toInstant()
} catch (_: DateTimeParseException) {
    null
}

/** The day and the time of a moment as this device writes them, such as "28 Dec 2026, 18:03". */
internal fun dayAndTime(moment: Instant, context: Context): String {
    val locale = ULocale.getDefault(ULocale.Category.FORMAT).gregorian()
    val parts = if (is24HourFormat(context)) "yMMMdHm" else "yMMMdhm"
    val format = DateFormat.getInstanceForSkeleton(parts, locale)
    // ICU keeps the zone that it met first, and the zone of the device can change.
    format.timeZone = IcuTimeZone.getTimeZone(TimeZone.getDefault().id)
    return format.format(Date.from(moment))
}

private fun ULocale.gregorian() = setKeywordValue("calendar", "gregorian")
