package app.baander.playback.video

import android.net.Uri
import androidx.media3.common.C
import androidx.media3.datasource.DataSource
import androidx.media3.datasource.DataSpec
import androidx.media3.datasource.HttpDataSource.InvalidResponseCodeException
import androidx.media3.extractor.DefaultExtractorsFactory
import androidx.media3.extractor.Extractor
import androidx.media3.extractor.ForwardingExtractorsFactory
import androidx.media3.extractor.mkv.MatroskaExtractor
import androidx.media3.extractor.text.DefaultSubtitleParserFactory
import java.io.InterruptedIOException

/**
 * Waits for a part of a stream that the server has not made yet. Its answer is then 503 with the time to wait. ExoPlayer
 * would count such answers as failures and give up after the fourth one.
 */
internal class PatientSource(private val http: DataSource, private val pause: (seconds: Long) -> Unit = ::sleep) : DataSource by http {
    override fun open(dataSpec: DataSpec): Long {
        var left = LONGEST_WAIT_SECONDS
        while (true) {
            try {
                return http.open(dataSpec)
            } catch (refusal: InvalidResponseCodeException) {
                val wait = refusal.wait
                left -= wait ?: throw refusal
                if (left < 0) throw refusal
                pause(wait)
            }
        }
    }

    private val InvalidResponseCodeException.wait: Long?
        get() = if (responseCode != 503) null else headerFields.entries.firstOrNull { it.key.equals("Retry-After", ignoreCase = true) }
            ?.value?.firstOrNull()?.trim()?.toLongOrNull()?.coerceAtLeast(1)

    // Kotlin leaves out what an interface of Java has a body for.
    override fun getResponseHeaders(): Map<String, List<String>> = http.responseHeaders

    private companion object {
        /** As long as the core waits for the beginning of a stream. */
        const val LONGEST_WAIT_SECONDS = 90L
    }
}

/** ExoPlayer interrupts its loading threads when it needs the part no more. */
private fun sleep(seconds: Long) = try {
    Thread.sleep(seconds * 1000)
} catch (_: InterruptedException) {
    throw InterruptedIOException()
}

internal class FilmExtractors : ForwardingExtractorsFactory(DefaultExtractorsFactory()) {
    override fun createExtractors() = naming(super.createExtractors())

    override fun createExtractors(uri: Uri, responseHeaders: Map<String, List<String>>) = naming(super.createExtractors(uri, responseHeaders))

    private fun naming(extractors: Array<Extractor>): Array<Extractor> =
        extractors.map { if (it is MatroskaExtractor) NamesFrameRate() else it }.toTypedArray()

    /** Media3 1.12 reads how long a picture stands in a Matroska file, and does not pass it on. */
    private class NamesFrameRate : MatroskaExtractor(DefaultSubtitleParserFactory(), /* flags = */ 0) {
        override fun endMasterElement(id: Int) {
            val track = if (id == TRACK_ENTRY) getCurrentTrack(id) else null
            super.endMasterElement(id)
            val duration = track?.defaultSampleDurationNs ?: return
            // It has no format when Media3 cannot read it.
            @Suppress("USELESS_ELVIS") val format = track.format ?: return
            if (track.type != C.TRACK_TYPE_VIDEO || duration <= 0) return
            track.format = format.buildUpon().setFrameRate((C.NANOS_PER_SECOND.toDouble() / duration).toFloat()).build()
        }
    }

    private companion object {
        const val TRACK_ENTRY = 0xAE
    }
}
