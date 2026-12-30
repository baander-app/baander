package app.baander.playback

import android.content.Context
import android.os.Handler
import android.os.HandlerThread
import androidx.media3.common.Timeline
import androidx.media3.common.audio.AudioProcessor
import androidx.media3.common.audio.BaseAudioProcessor
import androidx.test.core.app.ApplicationProvider
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.client.BufferId
import app.baander.client.ItemId
import app.baander.client.MediaTrack
import app.baander.client.PlayerEvents.End
import app.baander.client.PlayerItem
import app.baander.client.PlayerItem.Source
import app.baander.client.SoundStage
import app.baander.playback.sound.SoundStages
import java.io.ByteArrayOutputStream
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.Callable
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.FutureTask
import java.util.concurrent.TimeUnit
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import okhttp3.OkHttpClient
import okio.Buffer
import org.junit.rules.ExternalResource

internal fun asset(name: String): ByteArray =
    InstrumentationRegistry.getInstrumentation().context.assets.open(name).use { it.readBytes() }

internal fun song(id: ItemId, source: Source = Source.Buffer(id), start: Double = 0.0, sound: List<SoundStage> = emptyList(), isVideo: Boolean = false) =
    PlayerItem(id, source, start, level = 1.0, sound, frameRate = null, loops = false, staysAtEnd = false, isVideo)

/** What the player has told about one item, in words. */
internal class Told : FilmReports {
    private val words = CopyOnWriteArrayList<String>()
    val all: List<String> get() = words
    val positions = CopyOnWriteArrayList<Double>()

    @Volatile
    var duration: Double? = null

    @Volatile
    var buffersAskedFor = 0

    @Volatile
    var frameRate: Double? = null

    @Volatile
    var tracks = emptyList<MediaTrack>()

    val hasStarted get() = "started" in words
    val end get() = words.lastOrNull { it.startsWith("ended") }

    override fun started() = tell("started")
    override fun settled() = tell("settled")
    override fun ended(end: End) = tell("ended $end")
    override fun sampleRate(rate: Int) = tell("rate $rate")
    override fun waiting(waiting: Boolean) = tell(if (waiting) "waits" else "goes on")
    override fun loading() {}

    override fun position(seconds: Double) {
        positions += seconds
    }

    override fun duration(seconds: Double) {
        duration = seconds
    }

    override fun needsBuffer() {
        buffersAskedFor++
    }

    override fun buffered(seconds: Double) {}

    override fun frameRate(rate: Double) {
        frameRate = rate
    }

    override fun highDynamicRange(shown: Boolean) = check(!shown) { "No test film has it." }
    override fun passthrough(used: Boolean) = check(!used) { "No emulator has a receiver." }

    override fun contents(tracks: List<MediaTrack>) {
        this.tracks = tracks
        tell("contents")
    }

    private fun tell(what: String) {
        words += what
    }
}

/** Stands in for the sound stages and keeps what reaches them, which is all that is heard. */
internal class Recording : SoundStages {
    private class Part(val item: ItemId?, val rate: Int, val channels: Int) {
        val bytes = ByteArrayOutputStream()
    }

    val applied = CopyOnWriteArrayList<Pair<ItemId, List<SoundStage>>>()

    /** One for each song and each jump. */
    private val parts = mutableListOf<Part>()

    override fun apply(item: ItemId, stages: List<SoundStage>) {
        applied += item to stages
    }

    override val processor: AudioProcessor = object : BaseAudioProcessor() {
        override fun onConfigure(inputAudioFormat: AudioProcessor.AudioFormat) = inputAudioFormat

        override fun onFlush(streamMetadata: AudioProcessor.StreamMetadata) = synchronized(parts) {
            parts += Part(itemOf(streamMetadata), inputAudioFormat.sampleRate, inputAudioFormat.channelCount)
        }

        override fun queueInput(inputBuffer: ByteBuffer) {
            val bytes = ByteArray(inputBuffer.remaining()).also(inputBuffer::get)
            synchronized(parts) { parts.last().bytes.write(bytes) }
            replaceOutputBuffer(bytes.size).put(bytes).flip()
        }
    }

    private fun itemOf(stream: AudioProcessor.StreamMetadata): ItemId? {
        val period = stream.timeline.getPeriodByUid(stream.periodUid ?: return null, Timeline.Period())
        return stream.timeline.getWindow(period.windowIndex, Timeline.Window()).mediaItem.mediaId.toLong()
    }

    /** The first channel of an item, or of all of them one after the other, full scale being 1. */
    fun samplesOf(item: ItemId? = null): FloatArray = synchronized(parts) {
        parts.filter { item == null || it.item == item }.flatMap(::samplesOf).toFloatArray()
    }

    private fun samplesOf(part: Part): List<Float> {
        val all = ByteBuffer.wrap(part.bytes.toByteArray()).order(ByteOrder.LITTLE_ENDIAN).asShortBuffer()
        return List(all.remaining() / part.channels) { all[it * part.channels] / 32768f }
    }

    /** How many waves a second has where the player went on after its last jump. */
    fun pitchAfterJump(): Double = synchronized(parts) {
        val part = parts.last { it.bytes.size() > 0 }
        val samples = samplesOf(part).take(part.rate / 4)
        return samples.zipWithNext().count { (one, next) -> one < 0 && next >= 0 } * part.rate / samples.size.toDouble()
    }
}

/** A player on a thread like the client's. The tests order as the core does. */
internal class PlayerRule : ExternalResource() {
    val recording = Recording()
    private lateinit var thread: HandlerThread
    private lateinit var player: Media3Player

    override fun before() {
        thread = HandlerThread("client").apply { start() }
        player = Media3Player(ApplicationProvider.getApplicationContext<Context>(), thread.looper, OkHttpClient(), recording)
    }

    override fun after() {
        player.close()
        thread.quitSafely()
        thread.join()
    }

    fun <Value> order(what: Media3Player.() -> Value): Value {
        val task = FutureTask(Callable { player.what() })
        Handler(thread.looper).post(task)
        return task.get(10, TimeUnit.SECONDS)
    }

    fun open(item: PlayerItem): Told = Told().also { told -> order { open(item, paused = false, told) } }
    fun openFilm(item: PlayerItem, paused: Boolean = false): Told = Told().also { told -> order { openFilm(item, paused, told) } }
    fun append(item: PlayerItem): Told = Told().also { told -> order { check(append(item, told)) } }

    fun position(item: ItemId): Double = order { position(item) }
}

/** Serves the test's files with their length, as a Bånder server does with an original file. */
internal class FileServer : ExternalResource() {
    private val web = MockWebServer()

    override fun before() {
        web.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest) =
                MockResponse.Builder().body(Buffer().write(asset(request.url.pathSegments.last()))).build()
        }
        web.start()
    }

    override fun after() = web.close()

    fun address(name: String) = web.url("/$name").toString()
}

internal fun Media3Player.arrives(buffer: BufferId, bytes: ByteArray) {
    add(ByteBuffer.wrap(bytes), buffer)
    end(buffer, whole = true)
}

internal fun until(what: String, seconds: Int = 15, holds: () -> Boolean) {
    val end = System.nanoTime() + seconds * 1_000_000_000L
    while (!holds()) {
        check(System.nanoTime() < end) { "Waited in vain for $what." }
        Thread.sleep(5)
    }
}
