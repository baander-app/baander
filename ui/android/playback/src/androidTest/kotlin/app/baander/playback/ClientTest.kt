package app.baander.playback

import android.content.Context
import android.os.HandlerThread
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.BaanderClient
import app.baander.client.ClientServices
import app.baander.client.ConnectionId
import app.baander.client.DeviceDescription
import app.baander.client.HttpAnswer
import app.baander.client.HttpHeader
import app.baander.client.HttpRequest
import app.baander.client.KeyStoreState
import app.baander.client.Networking
import app.baander.client.PrivateStorage
import app.baander.client.PublicKey
import app.baander.client.RequestId
import app.baander.client.SigningKey
import app.baander.client.SigningKeyStore
import app.baander.client.SocketEvents
import app.baander.client.SocketRequest
import java.net.URI
import java.nio.ByteBuffer
import java.util.concurrent.CopyOnWriteArrayList
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.takeWhile
import kotlinx.coroutines.flow.toList
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.OkHttpClient
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** The client core orders, and the player plays: one song as it is and one that the server converts. */
@RunWith(AndroidJUnit4::class)
class ClientTest {
    @get:Rule
    internal val files = FileServer()
    private val thread = HandlerThread("client").apply { start() }
    private val player = Media3Player(ApplicationProvider.getApplicationContext<Context>(), thread.looper, OkHttpClient())
    private val asked = CopyOnWriteArrayList<String>()
    private val client by lazy { BaanderClient(Services(), thread.looper) }

    @After
    fun close() {
        client.close()
        player.close()
        thread.quitSafely()
        thread.join()
    }

    private fun json(text: String) = Json.parseToJsonElement(text).jsonObject

    /** What the server answers besides the converted song. */
    private fun answerTo(request: HttpRequest): String? {
        val path = URI(request.url).path.removeSuffix("/")
        return when {
            path == "/api/auth/login" ->
                """{"data":{"user":{"publicId":"user_anna","name":"Anna Sørensen","email":"anna@baander.app","roles":["ROLE_USER"],
                    "emailVerifiedAt":"2026-01-02T03:04:05Z"},"accessToken":"access","refreshToken":"refresh","expiresIn":900}}"""
            path == "/api/stream/delivery" -> {
                val wanted = json(request.body.decodeToString())
                val requestId = wanted["requestId"]?.jsonPrimitive?.content.orEmpty()
                val name = wanted.getValue("id").jsonPrimitive.content
                if (name == "converted") """{"kind":"encoded","requestId":"$requestId","url":null}"""
                else """{"kind":"original","requestId":"$requestId","url":"${files.address("$name.flac")}"}"""
            }
            path == "/api/devices" || path.startsWith("/api/user/") || path.startsWith("/api/activity/") -> """{"data":{}}"""
            else -> null
        }
    }

    private suspend fun start(vararg songs: String) {
        client.perform("server.set", json("""{"address":"https://music.baander.app"}"""))
        client.perform("session.login", json("""{"email":"anna@baander.app","password":"secret123"}"""))
        val tracks = songs.joinToString { """{"publicId":"$it","title":"$it"}""" }
        client.perform("queue.start", json("""{"sourceId":"album-1","name":"Gold","tracks":[$tracks],"index":0}"""))
    }

    private fun clientTest(body: suspend () -> Unit) = runBlocking { withTimeout(30.seconds) { body() } }

    private fun JsonObject.text(name: String) = get(name)?.jsonPrimitive?.content

    @Test
    fun theQueuePlaysToItsEnd() = clientTest {
        start("first", "converted")
        val states = client.watch<JsonObject>("playback")
            .takeWhile { it.text("kind") == "" || it.text("playing") == "true" || it.text("title") != "converted" }.toList()
        val played = states.filter { it.text("playing") == "true" }.map { it.text("title") }.distinct()
        assertEquals(listOf("first", "converted"), played)
        assertTrue(states.toString(), states.none { !it.text("message").isNullOrEmpty() })
        assertEquals(listOf("/api/stream/track"), asked.filter { it == "/api/stream/track" })
    }

    @Test
    fun aPauseAndAJumpReachThePlayer() = clientTest {
        start("converted")
        client.watch<JsonObject>("playback").first { it.text("playing") == "true" && it.text("canSeek") == "true" }
        client.perform("playback.pause")
        client.perform("playback.seek", json("""{"position":0.5}"""))
        client.watch<JsonObject>("playback.position").first { (it.text("position")?.toDouble() ?: 0.0) in 0.49..0.51 }
        client.perform("playback.play")
        client.watch<JsonObject>("playback.position").first { (it.text("position")?.toDouble() ?: 0.0) > 0.8 }
    }

    private inner class Services : ClientServices {
        override val networking = Network()
        override val storage = Memory()
        override val keyStores = listOf(Keys)
        override val player get() = this@ClientTest.player
        override val device = DeviceDescription("Stue", DeviceDescription.Kind.MOBILE, music = playableMusic())
        override fun log(line: String) {}
    }

    private inner class Network : Networking {
        override fun start(request: HttpRequest, answer: HttpAnswer) {
            val path = URI(request.url).path
            asked += path
            if (path == "/api/stream/track") {
                answer.head(200, listOf(HttpHeader("Content-Type", "audio/ogg")))
                asset("second.opus").asList().chunked(4000).forEach { answer.body(ByteBuffer.wrap(it.toByteArray())) }
                return answer.done()
            }
            // The live connection stays unanswered.
            val text = answerTo(request) ?: return
            answer.head(200, listOf(HttpHeader("Content-Type", "application/json")))
            answer.body(ByteBuffer.wrap(text.encodeToByteArray()))
            answer.done()
        }

        override fun cancel(request: RequestId) {}
        override fun open(request: SocketRequest, events: SocketEvents) {}
        override fun send(text: String, connection: ConnectionId) = false
        override fun close(connection: ConnectionId) {}
    }

    private class Memory : PrivateStorage {
        private val entries = mutableMapOf<String, ByteArray>()
        override fun read(name: String) = entries[name]
        override fun write(name: String, bytes: ByteArray) = entries.set(name, bytes)
        override fun remove(name: String) {
            entries -= name
        }

        override fun namesBeginningWith(prefix: String) = entries.keys.filter { it.startsWith(prefix) }
    }

    private object Keys : SigningKeyStore {
        private val key = object : SigningKey {
            override val publicKey = PublicKey.P256(ByteArray(32) { 1 }, ByteArray(32) { 2 })
            override fun signature(input: ByteArray) = ByteArray(64) { 3 }
        }
        override val state = KeyStoreState("test", "The test's own")
        override fun create(name: String) = key
        override fun load(name: String) = key
        override fun remove(name: String) {}
    }
}
