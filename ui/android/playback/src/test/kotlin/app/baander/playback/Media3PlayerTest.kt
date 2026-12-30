package app.baander.playback

import android.content.Context
import android.os.Looper
import androidx.media3.common.Format
import androidx.media3.common.PlaybackException
import androidx.media3.common.audio.AudioProcessor
import androidx.media3.exoplayer.audio.AudioSink
import androidx.media3.exoplayer.audio.TeeAudioProcessor
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.ItemId
import app.baander.client.MediaTrack
import app.baander.client.PlayerAbility
import app.baander.client.PlayerEvents.End
import app.baander.client.PlayerItem
import app.baander.client.PlayerItem.Source
import app.baander.client.SoundStage
import app.baander.playback.sound.SoundStages
import java.io.IOException
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.TimeUnit
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.asResponseBody
import okio.Buffer
import okio.BufferedSource
import okio.Pipe
import okio.buffer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadows.ShadowSystemClock

/** The player on this computer, whose loudspeaker takes everything at once. The test's thread is the client's. */
@RunWith(AndroidJUnit4::class)
class Media3PlayerTest {
    private val stages = object : SoundStages {
        val applied = mutableListOf<Pair<ItemId, List<SoundStage>>>()
        override val processor: AudioProcessor = TeeAudioProcessor(object : TeeAudioProcessor.AudioBufferSink {
            override fun flush(sampleRateHz: Int, channelCount: Int, encoding: Int) {}
            override fun handleBuffer(buffer: ByteBuffer) {}
        })

        override fun apply(item: ItemId, stages: List<SoundStage>) {
            applied += item to stages
        }
    }
    private val context = ApplicationProvider.getApplicationContext<Context>()

    /** What the server sends for a file. The others are out of reach. */
    private val served = mutableMapOf<String, BufferedSource>()
    private val http = OkHttpClient.Builder().addInterceptor { chain ->
        val media = served[chain.request().url.pathSegments.last()] ?: throw IOException("Nothing is served there.")
        Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(200).message("OK")
            .body(media.asResponseBody(contentLength = -1)).build()
    }.build()
    private val player = Media3Player(context, Looper.getMainLooper(), http, stages)

    /** All but the positions. */
    private val told = mutableListOf<String>()
    private val positions = mutableListOf<Double>()

    private inner class Reports(private val item: ItemId) : ItemReports {
        override fun started() = tell("started")
        override fun settled() = tell("settled")
        override fun ended(end: End) = tell("ended $end")
        override fun position(seconds: Double) {
            positions += seconds
        }

        override fun duration(seconds: Double) = tell("duration $seconds")
        override fun sampleRate(rate: Int) = tell("rate $rate")
        override fun waiting(waiting: Boolean) = tell("waiting $waiting")
        override fun loading() = tell("loading")
        override fun needsBuffer() {}

        private fun tell(what: String) {
            told += "$item $what"
        }
    }

    @After
    fun end() = player.close()

    private fun song(id: ItemId, level: Double = 1.0, sound: List<SoundStage> = emptyList(), isVideo: Boolean = false) =
        PlayerItem(id, Source.Buffer(id), 0.0, level, sound, null, loops = false, staysAtEnd = false, isVideo)

    private fun wav(seconds: Double, rate: Int): ByteArray {
        val size = (seconds * rate).toInt() * 2
        return ByteBuffer.allocate(44 + size).order(ByteOrder.LITTLE_ENDIAN).put("RIFF".encodeToByteArray()).putInt(36 + size)
            .put("WAVEfmt ".encodeToByteArray()).putInt(16).putShort(1).putShort(1).putInt(rate).putInt(2 * rate).putShort(2).putShort(16)
            .put("data".encodeToByteArray()).putInt(size).array()
    }

    private fun open(item: PlayerItem, media: ByteArray = wav(1.0, 8000), paused: Boolean = false) {
        player.open(item, paused, Reports(item.id))
        arrives(item.id, media)
    }

    private fun append(item: PlayerItem, media: ByteArray = wav(1.0, 8000)) {
        assertTrue(player.append(item, Reports(item.id)))
        arrives(item.id, media)
    }

    private fun arrives(id: ItemId, media: ByteArray) {
        player.add(ByteBuffer.wrap(media), id)
        player.end(id, whole = true)
    }

    private fun until(what: String) {
        repeat(3000) {
            if (what in told) return
            pass(10)
        }
        error("Waited in vain for $what: $told")
    }

    private fun pass(millis: Long) {
        shadowOf(Looper.getMainLooper()).idleFor(millis, TimeUnit.MILLISECONDS)
        // ExoPlayer has threads of its own.
        Thread.sleep(1)
    }

    /** ExoPlayer plays all it has while the client's thread is busy, so that its news still waits there. */
    private fun playUnheard() {
        player.setPaused(1, false)
        repeat(300) {
            ShadowSystemClock.advanceBy(10, TimeUnit.MILLISECONDS)
            Thread.sleep(1)
        }
        assertFalse(shadowOf(Looper.getMainLooper()).isIdle)
    }

    @Test
    fun `a song follows the other, each with its news in order`() {
        open(song(1), wav(2.0, 8000))
        append(song(2), wav(1.0, 16_000))
        until("2 ended FINISHED")
        val news = listOf(
            "1 started", "1 rate 8000", "1 settled", "1 duration 2.0", "1 ended FINISHED",
            "2 started", "2 rate 16000", "2 settled", "2 duration 1.0", "2 ended FINISHED",
        )
        assertEquals(news, told.distinct())
    }

    @Test
    fun `the end of a song that was replaced changes nothing`() {
        open(song(1), paused = true)
        until("1 started")
        playUnheard()
        open(song(2))
        until("2 ended FINISHED")
        assertEquals(emptyList<String>(), told.filter { it.startsWith("1 ended") })
        assertEquals(1, told.count { it == "2 started" })
    }

    @Test
    fun `an order that names the song before is for the one that plays`() {
        open(song(1))
        append(song(2))
        until("2 started")
        player.setPaused(1, true)
        assertFalse(player.exo.playWhenReady)
        player.close(1)
        assertEquals(0, player.exo.mediaItemCount)
    }

    @Test
    fun `another following song plays also when the player had just moved on to the first`() {
        open(song(1), paused = true)
        append(song(2))
        until("1 started")
        playUnheard()
        player.dropFollowing()
        append(song(3))
        until("3 ended FINISHED")
        assertEquals(1, told.count { it == "1 ended FINISHED" })
        assertFalse("2 started" in told)
    }

    @Test
    fun `a song that comes after the end still plays`() {
        open(song(1))
        until("1 ended FINISHED")
        append(song(2))
        until("2 ended FINISHED")
        assertEquals(1, told.count { it == "1 ended FINISHED" })
    }

    @Test
    fun `a song that cannot be read fails under its own name, and the next one opens`() {
        open(song(1))
        append(song(2), ByteArray(5000) { it.toByte() })
        until("2 ended FAILED")
        assertTrue("1 ended FINISHED" in told)
        open(song(3))
        until("3 ended FINISHED")
    }

    private fun fileAt(name: String, start: Double = 0.0) = song(1).copy(source = Source.Address("https://media.baander.app/$name"), start = start)

    /** FFmpeg wrote it into a pipe, and no player can jump in such a file. */
    private fun serveWithoutPlaces() {
        served["without-places.mka"] = Buffer().write(checkNotNull(javaClass.getResource("/without-places.mka")).readBytes())
    }

    @Test
    fun `a file without places plays from its beginning only`() {
        serveWithoutPlaces()
        player.open(fileAt("without-places.mka"), paused = false, Reports(1))
        until("1 ended FINISHED")
        assertTrue("1 started" in told)
    }

    @Test
    fun `a file without places fails where another place was asked for, and tells none before that`() {
        serveWithoutPlaces()
        player.open(fileAt("without-places.mka", start = 1.5), paused = false, Reports(1))
        until("1 ended NO_PLACES")
        pass(3000)
        assertEquals(listOf("1 ended NO_PLACES"), told.filterNot { it == "1 loading" })
        assertEquals(emptyList<Double>(), positions)
    }

    @Test
    fun `a jump in a file without places fails instead of beginning again`() {
        serveWithoutPlaces()
        player.open(fileAt("without-places.mka"), paused = true, Reports(1))
        until("1 started")
        player.seek(1, 1.5)
        assertEquals("1 ended NO_PLACES", told.last())
        player.setPaused(1, false)
        repeat(100) { pass(10) }
        assertEquals(emptyList<Double>(), positions)
    }

    @Test
    fun `bytes that arrive are told once a second while the song opens or waits`() {
        val news = { told.count { it == "1 loading" } }
        val media = Buffer().write(wav(20.0, 8000))
        val sent = Pipe(media.size)
        val sink = sent.sink.buffer()
        fun send(bytes: Int) {
            sink.write(media, bytes.toLong())
            sink.flush()
        }
        // ExoPlayer reads them on a thread of its own, for which this one waits.
        fun dripUntil(count: Int): Int {
            var tenths = 0
            while (news() < count) {
                check(++tenths < 1000) { "Waited in vain for news: $told" }
                send(1)
                pass(100)
            }
            return tenths
        }
        served["slow.wav"] = sent.source.buffer()
        player.open(fileAt("slow.wav"), paused = true, Reports(1))
        dripUntil(1)
        val tenths = dripUntil(4)
        assertTrue("$tenths tenths of a second", tenths >= 28)
        repeat(20) { pass(100) }
        val before = news()
        repeat(100) { pass(100) }
        assertEquals("Nothing arrives any more.", before, news())

        send(16_000 * 8)
        until("1 started")
        val whileOpening = news()
        repeat(30) {
            send(100)
            pass(100)
        }
        assertEquals("It has enough.", whileOpening, news())
        player.setPaused(1, false)
        until("1 waiting true")
        dripUntil(whileOpening + 1)
    }

    @Test
    fun `without an output no other version of a song is asked for`() {
        fun endFor(cause: Exception) = endOf(PlaybackException("", cause, PlaybackException.ERROR_CODE_AUDIO_TRACK_INIT_FAILED))
        assertEquals(End.NO_OUTPUT, endFor(AudioSink.InitializationException(0, 44_100, 12, 2, 4096, Format.Builder().build(), false, null)))
        assertEquals(End.FAILED, endFor(AudioSink.ConfigurationException("", Format.Builder().build())))
    }

    @Test
    fun `volume, mute and the level of the song make the loudness`() {
        open(song(1, level = 0.5))
        append(song(2, level = 0.8))
        player.setVolume(0.5)
        assertEquals(0.25f, player.exo.volume)
        player.setLevel(1, 1.0)
        assertEquals(0.5f, player.exo.volume)
        player.setMuted(true)
        assertEquals(0f, player.exo.volume)
        until("2 started")
        assertEquals(0f, player.exo.volume)
        player.setMuted(false)
        assertEquals(0.4f, player.exo.volume)
    }

    @Test
    fun `the speed leaves the pitch as it is`() {
        player.setSpeed(1.05)
        assertEquals(1.05f, player.exo.playbackParameters.speed)
        assertEquals(1f, player.exo.playbackParameters.pitch)
    }

    @Test
    fun `each song brings its sound stages, also one that waits behind another`() {
        assertTrue(PlayerAbility.PROCESSING in player.abilities)
        val quiet = listOf(SoundStage.Gain(0.5))
        open(song(1, sound = quiet))
        append(song(2, sound = emptyList()))
        player.setSound(1, emptyList())
        assertEquals(listOf(1L to quiet, 2L to emptyList(), 1L to emptyList()), stages.applied)

        Media3Player(context, Looper.getMainLooper(), OkHttpClient()).use {
            assertFalse(PlayerAbility.PROCESSING in it.abilities)
        }
    }

    @Test
    fun `a client that ends ends the music`() {
        open(song(1), paused = true)
        until("1 started")
        playUnheard()
        val before = told.toList()
        player.close()
        repeat(100) { pass(10) }
        assertEquals(before, told)
    }

    @Test
    fun `a film ends the music, and music ends the film`() {
        open(song(1), paused = true)
        until("1 started")
        val film = song(2, isVideo = true).copy(source = Source.Address("https://media.baander.app/film.mkv"))
        player.openFilm(film, paused = true, FilmTold())
        assertEquals(0, player.exo.mediaItemCount)
        assertEquals(1, player.films.exo?.mediaItemCount)
        open(song(3), paused = true)
        assertNull("It would keep the decoders.", player.films.exo)
        until("3 started")
    }

    @Test
    fun `volume and mute hold for films too`() {
        player.setVolume(0.5)
        val film = song(1, level = 0.5, isVideo = true).copy(source = Source.Address("https://media.baander.app/film.mkv"))
        player.openFilm(film, paused = true, FilmTold())
        assertEquals(0.25f, player.films.exo?.volume)
        player.setMuted(true)
        assertEquals(0f, player.films.exo?.volume)
        player.setMuted(false)
        player.setLevel(1, 1.0)
        assertEquals(0.5f, player.films.exo?.volume)
    }

    private inner class FilmTold : ItemReports by Reports(0), FilmReports {
        override fun buffered(seconds: Double) {}
        override fun frameRate(rate: Double) {}
        override fun highDynamicRange(shown: Boolean) {}
        override fun passthrough(used: Boolean) {}
        override fun contents(tracks: List<MediaTrack>) {}
    }
}
