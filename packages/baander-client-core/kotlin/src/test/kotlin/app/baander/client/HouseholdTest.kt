package app.baander.client

import kotlinx.coroutines.flow.first
import kotlinx.serialization.Serializable
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

internal class HouseholdTest {
    @Serializable
    private data class Choice(val member: String, val pin: String? = null)

    @Serializable
    private data class NewPin(val pin: String)

    @Serializable
    private data class Pairing(val state: String, val code: Code? = null, val member: String = "") {
        @Serializable
        data class Code(val userCode: String, val qr: List<List<Boolean>>)
    }

    @Serializable
    private data class Members(val pins: Boolean, val members: List<Member>) {
        @Serializable
        data class Member(val id: String, val name: String, val active: Boolean, val asks: String)
    }

    @Serializable
    private data class Send(val question: Question? = null) {
        @Serializable
        data class Question(val member: String, val title: String, val secondsLeft: Int)
    }

    /** A server on which this person approves the next code, and where everyone has an album of their own. */
    private fun ClientTest.serve(approvedBy: String) {
        network.respond = { request ->
            val member = request.headers.firstOrNull { it.name == "Authorization" }?.value?.removePrefix("DPoP access-")
            when (request.path) {
                "/api/oauth/device/authorize" ->
                    """{"device_code":"device","user_code":"BCDF-GHJK","verification_uri":"https://music.baander.app/device",
                        "verification_uri_complete":"https://music.baander.app/device?user_code=BCDF-GHJK","expires_in":900,"interval":1}"""
                "/api/oauth/token" ->
                    """{"access_token":"access-$approvedBy","refresh_token":"refresh-$approvedBy","expires_in":2592000,"token_type":"DPoP"}"""
                "/api/auth/me" -> """{"data":{"publicId":"user_$member","name":"$member"}}"""
                "/api/albums" -> """{"data":[{"title":"Album of $member"}],"meta":{"last_page":1,"total":1}}"""
                "/api/ws/tickets" -> TICKET
                "/api/devices", "/api/session/close" -> """{"data":{}}"""
                "/api/songs" -> """{"data":[{"publicId":"song-9","title":"Tiger","length":200,"available":true}]}"""
                "/api/stream/delivery" -> """{"kind":"original","url":"https://media.baander.app/$member/song-9"}"""
                else -> null
            }?.let { json(it) }
        }
    }

    private suspend fun ClientTest.pair(name: String, client: BaanderClient): String {
        serve(approvedBy = name)
        val pairing = valuesOf(client.watch<Pairing>("members.pair"))
        val code = checkNotNull(pairing.next { it.code != null }.code)
        assertEquals("BCDF-GHJK", code.userCode)
        assertTrue(code.qr.size > 21 && code.qr.all { it.size == code.qr.size })
        return pairing.next { it.state == "completed" }.member.also { pairing.cancel() }
    }

    @Test
    fun `a household takes turns`() = clientTest {
        val pins = FakePinHashing()
        val client = client(Household(pins))
        client.perform("server.set", Server())
        assertEquals("no_active_member", thrownBy<ClientFailure> { client.perform("library.albums") }.code)
        val anna = pair("anna", client)
        val ben = pair("ben", client)

        client.perform("members.choose", Choice(anna))
        client.perform("members.setPin", NewPin("2468"))
        assertEquals(listOf(Argon2Cost(memoryKib = 19456, iterations = 2, lanes = 1)), pins.costs)
        val albums = valuesOf(client.watch<Albums>("library.albums"))
        assertEquals(listOf("Album of anna"), albums.next { !it.loading }.titles)

        client.perform("members.choose", Choice(ben))
        assertEquals("member_changed", thrownBy<ClientFailure> { albums.next { false } }.code)
        assertEquals(listOf("Album of ben"), client.call<Albums>("library.albums").titles)

        val members: Members = client.call("members")
        assertTrue(members.pins)
        assertEquals(listOf("anna", "ben"), members.members.map { it.name })
        assertEquals(listOf(false, true), members.members.map { it.active })
        assertEquals(listOf("pin", "nothing"), members.members.map { it.asks })
        assertEquals("pin_needed", thrownBy<ClientFailure> { client.perform("members.choose", Choice(anna)) }.code)
        client.perform("members.unlock", Choice(anna, "2468"))
        assertEquals(listOf("Album of anna"), client.call<Albums>("library.albums").titles)
        repeat(4) { assertEquals("pin_wrong", thrownBy<ClientFailure> { client.perform("members.unlock", Choice(anna, "1111")) }.code) }
        val locked = thrownBy<ClientFailure> { client.perform("members.unlock", Choice(anna, "1111")) }
        assertEquals("pin_locked", locked.code)
        assertEquals(60, locked.retryAfterSeconds)
    }

    /** This member's playback session as the server tells the device about it. */
    private fun session(revision: Int, more: String) =
        """{"type":"session.snapshot","data":{"schemaVersion":1,"publicId":"session","revision":$revision,"media":null,"queue":[],
            "currentTrackIndex":0,"position":0,"desiredState":"stopped","observedState":"stopped","activeIncarnationId":null,
            "transfer":null,"destinations":[],$more}}"""

    private fun registered(revision: Int, incarnation: String) =
        session(revision, """"commands":[],"endpoint":{"destinationId":"device","incarnationId":"$incarnation","epoch":1,"capability":"secret"}""")

    private fun command(type: String, revision: Int, incarnation: String) = session(
        revision,
        """"transfer":{"attemptId":"attempt","targetIncarnationId":"$incarnation"},"commands":[{"id":"$type","attemptId":"attempt",
            "requestId":"send","revision":$revision,"incarnationId":"$incarnation","epoch":1,"type":"$type",
            "expiresAt":"2099-01-01T00:00:00+00:00","payload":{"media":{"kind":"song","publicId":"song-9"},"queue":["song-9"],
            "currentTrackIndex":0,"position":0,"desiredState":"playing"}}]""",
    )

    /** Signs a member in, whose session then knows the device. */
    private suspend fun ClientTest.attend(name: String, client: BaanderClient): Pair<String, SocketEvents> {
        val earlier = network.sent.size
        val sockets = network.openSockets.size
        val member = pair(name, client)
        until("a connection") { network.openSockets.size > sockets }
        val events = connection()
        until("the registration") { network.sent.drop(earlier).any { "\"session.endpoint\"" in it } }
        events.received(registered(1, name))
        return member to events
    }

    @Test
    fun `a send to another member is accepted and plays`() = clientTest {
        val player = FakePlayer()
        services.player = player
        services.device = services.device.copy(
            music = PlayableMedia(containers = listOf("flac"), audioCodecs = listOf("flac"), transports = listOf("file")),
        )
        val client = client(Household())
        client.perform("server.set", Server())
        val (anna, annas) = attend("anna", client)
        val (ben, bens) = attend("ben", client)
        client.perform("members.choose", Choice(anna))

        bens.received(command("prepare", 2, "ben"))
        val question = checkNotNull(client.watch<Send>("members.send").first { it.question != null }.question)
        assertEquals(Send.Question(ben, "Switch to ben?", 30), question)

        client.perform("members.acceptSend")
        val stops = { network.sent.firstOrNull { "\"action\":\"stop\"" in it } }
        until("the end of Anna's session here") { stops() != null }
        val request = checkNotNull(Regex(""""requestId":"([^"]+)"""").find(checkNotNull(stops()))).groupValues[1]
        annas.received(session(2, """"commands":[],"requestResult":{"requestId":"$request","outcome":"retained"}"""))
        // The device is Anna's again for later sends before Ben's session begins.
        until("Anna's registration") { network.sent.count { "\"session.endpoint\"" in it } == 3 }
        annas.received(registered(3, "anna-next"))
        until("Ben's answer") { network.sent.any { "\"outcome\":\"prepared\"" in it } }
        bens.received(command("start", 3, "ben"))
        until("the song") { player.item != null }
        assertEquals(PlayerItem.Source.Address("https://media.baander.app/ben/song-9"), player.item?.source)
        assertFalse(player.isPaused)

        val item = checkNotNull(player.item)
        player.events?.started()
        until("the start") { network.sent.any { "\"outcome\":\"started\"" in it } }
        assertEquals(listOf(false, true), client.call<Members>("members").members.map { it.active })

        client.perform("live.pause")
        assertEquals("close ${item.id}", player.commands.last())
        assertTrue(network.openSockets.isEmpty())
    }

    @Test
    fun `an app without Argon2 has no PINs`() = clientTest {
        val members: Members = client(Household()).call("members")
        assertFalse(members.pins)
        assertTrue(members.members.isEmpty())
    }
}
