package app.baander.playback

import android.content.Context
import android.graphics.Bitmap
import android.graphics.Color
import android.os.HandlerThread
import app.baander.client.BaanderClient
import app.baander.client.ClientServices
import app.baander.client.ConnectionId
import app.baander.client.DeviceDescription
import app.baander.client.HttpAnswer
import app.baander.client.HttpHeader
import app.baander.client.HttpProblem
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
import java.io.ByteArrayOutputStream
import java.io.File
import java.net.URI
import java.net.URLDecoder
import java.net.URLEncoder
import java.nio.ByteBuffer
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.OkHttpClient

internal fun json(text: String) = Json.parseToJsonElement(text).jsonObject
internal fun JsonObject.text(name: String) = get(name)?.jsonPrimitive?.content

/**
 * The client core of one person with the app's player, and a server that answers as far as playing needs it. The server
 * sends a song as the file that [addressOf] names, and the song `converted` itself. The book `tones` has two such files of a
 * minute, with a chapter that begins in the middle of the first one.
 */
internal class TestClient(context: Context, private val addressOf: (song: String) -> String) : AutoCloseable {
    private val folder = File(context.noBackupFilesDir, "client")
    private val thread = HandlerThread("client").apply { start() }
    private val player = Media3Player(context, thread.looper, OkHttpClient())

    /** The paths and queries that the client asked for. */
    val asked = CopyOnWriteArrayList<String>()

    /** Whether the server answers. */
    @Volatile
    var isReachable = true

    val client = BaanderClient(Services(), thread.looper)

    suspend fun start(vararg songs: String) {
        client.perform("server.set", json("""{"address":"https://music.baander.app"}"""))
        client.perform("session.login", json("""{"email":"anna@baander.app","password":"secret123"}"""))
        val tracks = songs.joinToString { """{"publicId":"$it","title":"$it","albumId":"gold"}""" }
        client.perform("queue.start", json("""{"sourceId":"album-1","name":"Gold","tracks":[$tracks],"index":0}"""))
    }

    override fun close() {
        client.close()
        player.close()
        thread.quitSafely()
        thread.join()
        folder.deleteRecursively()
    }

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
                else """{"kind":"original","requestId":"$requestId","url":"${addressOf(name)}"}"""
            }
            path == "/api/audiobooks/tones" -> """{"data":{"publicId":"tones","title":"The Book of Tones","listening":{"position":null,"speed":1.5}}}"""
            path == "/api/spoken-items/tones" ->
                """{"data":{"publicId":"tones","title":"The Book of Tones","byline":"Ellen Winther","coverUrl":"/api/albums/gold/cover","duration":120,
                    "files":[{"publicId":"low-60","start":0,"duration":60},{"publicId":"high-60","start":60,"duration":60}],
                    "chapters":[{"title":"Low Tide","start":0,"end":30},{"title":"Fog","start":30,"end":120}]}}"""
            path == "/live" -> """{"status":"alive","checks":[]}"""
            path == "/api/devices" || path.startsWith("/api/user/") || path.startsWith("/api/audiobooks/") || path.startsWith("/api/activity/") -> """{"data":{}}"""
            else -> null
        }
    }

    /** A large and blue one. */
    private fun cover(): ByteArray = ByteArrayOutputStream().also {
        Bitmap.createBitmap(1500, 1500, Bitmap.Config.ARGB_8888).apply { eraseColor(Color.BLUE) }.compress(Bitmap.CompressFormat.PNG, 100, it)
    }.toByteArray()

    private inner class Services : ClientServices {
        override val networking = Network()
        override val storage = Entries(folder)
        override val keyStores = listOf(Keys)
        override val player get() = this@TestClient.player
        override val device = DeviceDescription("Stue", DeviceDescription.Kind.MOBILE, music = playableMusic())
        override fun log(line: String) {}
    }

    private inner class Network : Networking {
        override fun start(request: HttpRequest, answer: HttpAnswer) {
            val url = URI(request.url)
            asked += listOfNotNull(url.path, url.query).joinToString("?")
            if (!isReachable) return answer.fail(HttpProblem.UNREACHABLE, "")
            if (url.path == "/api/stream/track") {
                answer.head(200, listOf(HttpHeader("Content-Type", "audio/ogg")))
                asset("second.opus").asList().chunked(4000).forEach { answer.body(ByteBuffer.wrap(it.toByteArray())) }
                return answer.done()
            }
            if (url.path == "/api/albums/gold/cover") {
                answer.head(200, listOf(HttpHeader("Content-Type", "image/png")))
                answer.body(ByteBuffer.wrap(cover()))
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

    /** Each entry is a file, so that it outlives the app. */
    private class Entries(private val folder: File) : PrivateStorage {
        private fun fileOf(name: String) = File(folder, URLEncoder.encode(name, "UTF-8"))
        override fun read(name: String) = fileOf(name).takeIf(File::exists)?.readBytes()
        override fun write(name: String, bytes: ByteArray) {
            folder.mkdirs()
            fileOf(name).writeBytes(bytes)
        }

        override fun remove(name: String) {
            fileOf(name).delete()
        }

        override fun namesBeginningWith(prefix: String) =
            folder.list().orEmpty().map { URLDecoder.decode(it, "UTF-8") }.filter { it.startsWith(prefix) }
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
