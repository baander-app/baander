package app.baander.playback

import android.net.Uri
import androidx.media3.datasource.ByteArrayDataSource
import androidx.media3.datasource.DataSpec
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class StationPlaylistsTest {
    private fun follow(address: String, content: String): String =
        StationPlaylists { ByteArrayDataSource(content.encodeToByteArray()) }.resolveDataSpec(DataSpec(Uri.parse(address))).uri.toString()

    @Test
    fun `the first stream of a playlist takes its place`() {
        val pls = "[playlist]\r\nNumberOfEntries=2\r\nTitle1=http is not here\r\nFile1=https://radio.baander.app/live\r\nFile2=https://b.baander.app/\r\n"
        assertEquals("https://radio.baander.app/live", follow("https://radio.baander.app/listen.pls?sid=1", pls))
        val m3u = "#EXTM3U\n#EXTINF:-1,Bånder\nhttp://radio.baander.app:8000/;stream\n"
        assertEquals("http://radio.baander.app:8000/;stream", follow("http://radio.baander.app/LISTEN.M3U", m3u))
    }

    @Test
    fun `every other address stays`() {
        val stream = "https://radio.baander.app/live.mp3"
        assertEquals(stream, follow(stream, "File1=https://b.baander.app/"))
        val endless = "https://radio.baander.app/live.m3u"
        assertEquals("It sends its sound under this name.", endless, follow(endless, "\u0000".repeat(100_000) + "\nhttps://b.baander.app/"))
    }
}
