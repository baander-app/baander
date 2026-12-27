package app.baander.playback.video

import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class SubtitleTextsTest {
    private val texts = checkNotNull(
        SubtitleTexts.of(
            """
            WEBVTT

            00:01.000 --> 00:04.000
            One

            00:02.000 --> 00:03.000
            Two

            00:10.000 --> 00:11.000
            Three
            """.trimIndent().encodeToByteArray(),
        ),
    )

    private fun at(seconds: Double) = texts.at((seconds * 1_000_000).toLong()).map { it.text.toString() }
    private fun changeAfter(seconds: Double) = texts.changeAfter((seconds * 1_000_000).toLong())?.let { it / 1_000_000.0 }

    @Test
    fun `each text is there for its time, also beside another one`() {
        val shown = listOf(0.0, 1.0, 2.5, 3.0, 4.0, 10.5, 11.0, -500.0).map(::at)
        assertEquals(listOf("", "One", "One Two", "One", "", "Three", "", ""), shown.map { it.joinToString(" ") })
    }

    @Test
    fun `the next change is a text that comes or one that goes`() {
        assertEquals(listOf(1.0, 2.0, 3.0, 4.0, 10.0, 11.0, null), listOf(-500.0, 1.0, 2.5, 3.0, 4.0, 10.0, 11.0).map(::changeAfter))
    }

    @Test
    fun `another kind of file has no texts`() = assertNull(SubtitleTexts.of("[Script Info]".encodeToByteArray()))
}
