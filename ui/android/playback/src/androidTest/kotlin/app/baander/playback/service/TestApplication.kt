package app.baander.playback.service

import android.app.Activity
import android.app.Application
import android.os.Bundle
import app.baander.playback.TestClient
import java.nio.ByteBuffer
import java.nio.ByteOrder
import kotlin.concurrent.thread
import kotlin.math.PI
import kotlin.math.sin
import kotlinx.coroutines.MainScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.launch
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import mockwebserver3.SocketEffect
import okio.Buffer

/** An app with a client whose songs are tones. The name of a song ends with its seconds, as in `gold-60`. */
class TestApplication : Application(), PlaybackHost {
    private val songs = MockWebServer()
    private var isServing = false
    internal lateinit var running: TestClient
        private set
    private var keeper: PlaybackKeeper? = null

    /** The server of [TestClient] knows no other devices, so a test moves playback here. */
    val devices = MutableStateFlow(Devices(connected = true))

    override val playback get() = keeper ?: begin()

    /** The first page or service begins it, and each test anew. */
    private fun begin(): PlaybackKeeper {
        serve()
        running = TestClient(this) { "http://localhost:${songs.port}/$it" }
        devices.value = Devices(connected = true)
        val core = object : PlaybackCore by ClientPlaybackCore(running.client) {
            override val devices = this@TestApplication.devices
        }
        return PlaybackKeeper(this, core).also { keeper = it }
    }

    fun end() {
        keeper?.close() ?: return
        keeper = null
        running.close()
    }

    private fun serve() {
        if (isServing) return
        isServing = true
        songs.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest) =
                if (running.isReachable) MockResponse.Builder().body(Buffer().write(toneOf(request.url.pathSegments.last()))).build()
                else MockResponse.Builder().onRequestStart(SocketEffect.CloseSocket()).build()
        }
        // Android lets nothing use the network on the main thread.
        thread { songs.start() }.join()
    }

    /** A WAV file in mono. */
    private fun toneOf(song: String): ByteArray {
        val samples = song.substringAfterLast('-').toInt() * RATE
        return ByteBuffer.allocate(44 + samples * 2).order(ByteOrder.LITTLE_ENDIAN).run {
            put("RIFF".encodeToByteArray()).putInt(36 + samples * 2).put("WAVEfmt ".encodeToByteArray())
            putInt(16).putShort(1).putShort(1).putInt(RATE).putInt(RATE * 2).putShort(2).putShort(16)
            put("data".encodeToByteArray()).putInt(samples * 2)
            repeat(samples) { putShort((8000 * sin(2 * PI * 440 * it / RATE)).toInt().toShort()) }
            array()
        }
    }

    private companion object {
        const val RATE = 22_050
    }
}

/**
 * A page of that app. From a shell, outside of a test and its privileges, it plays songs in a circle:
 * `am start -n app.baander.playback.test/app.baander.playback.service.PageActivity --es songs gold-60,silver-60`.
 * With `--ez moves true` playback is on its way between devices.
 */
class PageActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val app = application as TestApplication
        app.playback
        if (intent.getBooleanExtra("moves", false)) app.devices.value = Devices(connected = true, transfer = "preparing")
        val songs = intent.getStringExtra("songs")?.split(",") ?: return
        MainScope().launch {
            app.running.start(*songs.toTypedArray())
            app.running.client.perform("queue.toggleRepeat")
        }
    }
}
