package app.baander.client

import java.net.URI
import kotlinx.coroutines.flow.first
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

@Serializable
internal data class Server(val address: String = "https://music.baander.app")

@Serializable
internal data class Login(val email: String = "anna@baander.app", val password: String = "secret123")

internal fun json(text: String, status: Int = 200) =
    FakeNetwork.Response(status, listOf(HttpHeader("Content-Type", "application/json")), text.encodeToByteArray())

internal val HttpRequest.path: String get() = URI(url).path.removeSuffix("/")

internal const val TICKET =
    """{"data":{"ticket":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","expiresAt":"2099-01-01T00:00:00+00:00"}}"""

/**
 * A server with one account, one album in each of two parts and two songs. What [more] does not answer either stays
 * open, and so does the ticket of the live connection unless it is [live].
 */
internal fun ClientTest.serve(live: Boolean = false, more: (HttpRequest) -> String? = { null }) {
    network.respond = { request ->
        val answer = more(request) ?: when (request.path) {
            "/api/auth/login" ->
                """{"data":{"user":{"publicId":"user_anna","name":"Anna Sørensen 🎧","email":"anna@baander.app","roles":["ROLE_USER"],
                    "emailVerifiedAt":"2026-01-02T03:04:05Z"},"accessToken":"access","refreshToken":"refresh","expiresIn":900}}"""
            "/api/albums" ->
                if ("page=2" in request.url) """{"data":[{"title":"Silver"}],"meta":{"last_page":2,"total":2}}"""
                else """{"data":[{"title":"Gold","label":{"name":"Polar"}}],"meta":{"last_page":2,"total":2}}"""
            "/api/devices" -> """{"data":{}}"""
            "/api/songs" ->
                """{"data":[{"publicId":"song-1","title":"Tiger","length":200,"available":true},
                    {"publicId":"song-2","title":"Fernando","length":250,"available":true}]}"""
            "/api/ws/tickets" -> if (live) TICKET else null
            else -> null
        }
        answer?.let { json(it) }
    }
}

internal suspend fun ClientTest.signedIn(live: Boolean = false, more: (HttpRequest) -> String? = { null }): BaanderClient {
    serve(live, more)
    val client = client()
    client.perform("server.set", Server())
    client.perform("session.login", Login())
    return client
}

/** What the server says on a live connection of the subscription, or of changes, to these families. */
internal fun live(type: String, vararg families: String) =
    """{"version":1,"type":"live.$type","subscriptionId":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","authorizationGeneration":"1",
        "authorizationFingerprint":"bbbbbbbbbbbbbbbb","families":[${families.joinToString { "\"$it\"" }}],
        "health":{"state":"current","oldestPendingAgeMs":0}}"""

/** The live connection of a client that hears of changes from now on. */
internal suspend fun ClientTest.liveConnection(client: BaanderClient): SocketEvents {
    val socket = connection()
    until("the subscription") { network.sent.any { "live.subscribe" in it } }
    socket.received(live("ready", "catalog", "playlists", "preferences"))
    client.watch<JsonObject>("live").first { it["status"].toString() == "\"current\"" }
    return socket
}

/** The live connection, once the client has opened it. */
internal suspend fun ClientTest.connection(): SocketEvents {
    until("a connection") { network.socket != null }
    return checkNotNull(network.socket).events.also { it.opened() }
}
