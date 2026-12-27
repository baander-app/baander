package app.baander.playback.video

import androidx.media3.common.text.Cue
import androidx.media3.extractor.text.CuesWithTiming
import androidx.media3.extractor.text.SubtitleParser.OutputOptions
import androidx.media3.extractor.text.webvtt.WebvttParser

/** The texts of a WebVTT file. Media3 names what is on the screen for each time in which that stays the same. */
internal class SubtitleTexts private constructor(private val shown: List<CuesWithTiming>) {
    /** Those at this time, in microseconds from the beginning of the film. */
    fun at(timeUs: Long): List<Cue> = shown.lastOrNull { it.startTimeUs <= timeUs }?.takeIf { timeUs < it.endTimeUs }?.cues.orEmpty()

    /** When others follow, or none. Null after the last one. */
    fun changeAfter(timeUs: Long): Long? = shown.firstOrNull { it.endTimeUs > timeUs }?.run { if (startTimeUs > timeUs) startTimeUs else endTimeUs }

    companion object {
        /** Null for a file that is no WebVTT. */
        fun of(file: ByteArray): SubtitleTexts? {
            val shown = mutableListOf<CuesWithTiming>()
            try {
                WebvttParser().parse(file, OutputOptions.allCues(), shown::add)
            } catch (_: IllegalArgumentException) {
                return null
            }
            return SubtitleTexts(shown.sortedBy { it.startTimeUs })
        }
    }
}
