package app.baander.playback

import android.net.Uri
import androidx.media3.common.C
import androidx.media3.common.DataReader
import androidx.media3.extractor.DefaultExtractorInput
import androidx.media3.extractor.Extractor
import androidx.media3.extractor.ExtractorOutput
import androidx.media3.extractor.DiscardingTrackOutput
import androidx.media3.extractor.PositionHolder
import androidx.media3.extractor.SeekMap
import androidx.media3.extractor.mp4.Mp4Extractor
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class SongExtractorsTest {
    /** Each jump is a request to the server. */
    @Test
    fun `a book is ready to play before any of its chapters is read`() {
        val book = checkNotNull(javaClass.getResource("/chapters.m4a")).readBytes()
        val extractor = SongExtractors().createExtractors(Uri.parse("https://music.baander.app/book.m4a"), emptyMap())
            .first { it.underlyingImplementation is Mp4Extractor }
        var map: SeekMap? = null
        extractor.init(object : ExtractorOutput {
            override fun track(id: Int, type: Int) = DiscardingTrackOutput()
            override fun endTracks() {}
            override fun seekMap(seekMap: SeekMap) {
                map = seekMap
            }
        })

        var jumps = 0
        val position = PositionHolder()
        var input = inputOf(book, at = 0)
        while (map == null) {
            if (extractor.read(input, position) != Extractor.RESULT_SEEK) continue
            jumps++
            input = inputOf(book, position.position.toInt())
        }
        assertEquals(0, jumps)
        assertEquals(6_000_000.0, map!!.durationUs.toDouble(), 100_000.0)
    }

    private fun inputOf(book: ByteArray, at: Int): DefaultExtractorInput {
        val rest = book.inputStream(at, book.size - at)
        return DefaultExtractorInput(DataReader { target, offset, length -> rest.read(target, offset, length).let { if (it < 0) C.RESULT_END_OF_INPUT else it } }, at.toLong(), book.size.toLong())
    }
}
