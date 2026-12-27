package app.baander.client

import app.baander.client.PlayerItem.Source
import java.nio.ByteBuffer
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

internal class PlaybackTest {
    @Serializable
    private data class Playing(val kind: String, val title: String, val playing: Boolean, val remote: Boolean = false)

    @Serializable
    private data class Track(val publicId: String, val title: String, val length: Int = 200)

    @Serializable
    private data class Queue(val sourceId: String, val name: String, val tracks: List<Track>, val index: Int = 0)

    @Serializable
    private data class Film(
        val videoId: String = "video-1", val titleKind: String = "movie", val titleId: String = "movie-1", val title: String = "Heat",
    )

    @Serializable
    private data class Choice(val key: String)

    @Serializable
    private data class Video(val state: String, val error: String)

    @Serializable
    private data class Unavailable(val settings: List<String>)

    @Serializable
    private data class Delivery(val id: String, val requestId: String = "")

    private val json = Json { ignoreUnknownKeys = true }

    private val songs = Queue("album-1", "Gold", listOf(Track("song-1", "Tiger"), Track("song-2", "Fernando")))

    private suspend fun ClientTest.plays(client: BaanderClient, title: String) {
        until(title) { player.item != null }
        checkNotNull(player.events).started()
        valuesOf(client.watch<Playing>("playback")).next { it.title == title && it.playing }
    }

    private val ClientTest.player get() = services.player as FakePlayer

    /** What a player with these abilities is asked to play, with an address for each medium. */
    private suspend fun ClientTest.withPlayer(
        vararg abilities: PlayerAbility, live: Boolean = false, more: (HttpRequest) -> String? = { null },
    ): BaanderClient {
        services.player = FakePlayer(abilities.toSet())
        val media = PlayableMedia(
            containers = listOf("flac", "matroska"), audioCodecs = listOf("flac"), transports = listOf("file"), videoCodecs = listOf("h264"),
        )
        services.device = services.device.copy(music = media, video = media)
        return signedIn(live) {
            more(it) ?: when (it.path) {
                "/api/stream/delivery" -> {
                    val (id, requestId) = json.decodeFromString<Delivery>(it.body.decodeToString())
                    """{"kind":"original","requestId":"$requestId","url":"https://media.baander.app/$id?exp=4102444800"}"""
                }
                "/api/videos/video-1/playback-information" -> """{"data":{"audioTracks":[],"subtitleTracks":[]}}"""
                // What the account has chosen, and what else is known of a film
                else -> """{"data":{}}""".takeIf { _ -> it.path.startsWith("/api/user/") || it.path.startsWith("/api/movies/") }
            }
        }
    }

    private fun preferences(payload: String) = """{"data":{"version":1,"payload":$payload}}"""

    @Test
    fun `an app that plays nothing is a remote control`() = clientTest {
        val client = signedIn(live = true)
        val socket = connection()
        until("the registration") { network.sent.any { "session.endpoint" in it } }
        val states = valuesOf(client.watch<Playing>("playback"))
        assertEquals(Playing("", "", playing = false), states.next())
        socket.received(
            """{"type":"session.snapshot","data":{"schemaVersion":1,"publicId":"session","revision":1,
                "media":{"kind":"song","publicId":"song-1"},"queue":["song-1","song-2"],"currentTrackIndex":0,"position":12,
                "desiredState":"playing","observedState":"playing","activeIncarnationId":"kitchen","transfer":null,
                "destinations":[{"destinationId":"device-1","name":"Kitchen","kind":"tv","capabilities":["song","volume"],
                "incarnationId":"kitchen","epoch":1,"observedState":"playing","position":12,"available":true}],"commands":[],
                "endpoint":{"destinationId":"device-2","incarnationId":"living-room","epoch":1,"capability":"secret"}}}""",
        )
        assertEquals(Playing("song", "Tiger", playing = true, remote = true), states.next { it.title == "Tiger" })
        client.perform("playback.pause")
        until("the pause") { network.asked("/api/session/control") != null }
        assertEquals("unknown_name", thrownBy<ClientFailure> { client.perform("queue.start", songs) }.code)
    }

    @Test
    fun `a song plays on the app's player`() = clientTest {
        val client = withPlayer()
        client.perform("queue.start", songs)
        plays(client, "Tiger")
        val item = checkNotNull(player.item)
        assertEquals(Source.Address("https://media.baander.app/song-1?exp=4102444800"), item.source)
        assertEquals(0.0, item.start, 0.0)
        assertNull(item.frameRate)
        assertFalse(item.loops || item.staysAtEnd || player.isPaused)

        client.perform("playback.pause")
        client.perform("playback.seek", mapOf("position" to 12.25))
        client.perform("playback.setVolume", mapOf("volume" to 0.5))
        until("the commands") { "setVolume 0.5" in player.commands }
        assertEquals(
            listOf("setPaused ${item.id} false", "setPaused ${item.id} true", "seek ${item.id} 12.25"),
            player.commands.filter { it.startsWith("setPaused") || it.startsWith("seek") },
        )

        client.perform("playback.play")
        player.events?.duration(200.0)
        player.events?.position(199.5)
        player.events?.ended(PlayerEvents.End.FINISHED)
        until("the next song") { player.item?.source == Source.Address("https://media.baander.app/song-2?exp=4102444800") }
        assertTrue(checkNotNull(player.item).id > item.id)
    }

    @Test
    fun `a player that cannot play says why`() = clientTest {
        val client = withPlayer()
        player.failure = ServiceException("Der er ingen skærm 📵")
        client.perform("video.open", Film())
        val video = client.watch<Video>("video").first { it.state == "error" }
        assertEquals("Der er ingen skærm 📵", video.error)
        assertTrue(network.requests.none { it.path == "/api/stream/delivery" })
    }

    @Test
    fun `a player with every ability gets the next song and its sound`() = clientTest {
        var gain = -6
        val client = withPlayer(*PlayerAbility.entries.toTypedArray(), live = true) {
            when (it.path) {
                "/api/user/audio-preferences" -> preferences("""{"schemaVersion":2,"masterGain":$gain,"stereoEnabled":true,"stereoWidth":1.5}""")
                "/api/user/player-preferences" -> preferences("{}")
                else -> null
            }
        }
        val socket = liveConnection(client)
        client.perform("queue.start", songs)
        plays(client, "Tiger")
        until("the next song") { player.items.any { it.first == "append" } }
        val (_, following, events) = player.items.single { it.first == "append" }
        assertEquals(Source.Address("https://media.baander.app/song-2?exp=4102444800"), following.source)
        assertTrue(following.sound.toString(), following.sound.any { it is SoundStage.Gain && it.factor in 0.50..0.51 })
        assertTrue(following.sound.toString(), following.sound.any { it is SoundStage.ChannelMatrix && it.direct != it.cross })
        assertTrue("setOutput ''" in player.commands)

        gain = -12
        socket.received(live("changed", "preferences"))
        until("a new sound") { player.sounds.lastOrNull().orEmpty().any { it is SoundStage.Gain && it.factor in 0.25..0.26 } }

        events.started()
        valuesOf(client.watch<Playing>("playback")).next { it.title == "Fernando" }
        client.perform("queue.clear")
        until("the end of the song") { "close ${following.id}" in player.commands }
    }

    @Test
    fun `songs fade into each other on a player for two`() = clientTest {
        val client = withPlayer(PlayerAbility.SECOND_ITEM) {
            when (it.path) {
                "/api/user/audio-preferences" -> preferences("{}")
                "/api/user/player-preferences" -> preferences("""{"crossfadeEnabled":true,"crossfadeDuration":2}""")
                else -> null
            }
        }
        client.perform("queue.start", songs)
        plays(client, "Tiger")
        player.events?.duration(200.0)
        player.events?.position(199.0)
        until("the second song") { player.items.any { it.first == "openBeside" } }
        val (_, second, events) = player.items.single { it.first == "openBeside" }
        assertEquals(0.0, second.level, 0.0)
        events.started()
        until("the levels") { player.commands.count { it.startsWith("setLevel ${second.id}") } > 2 }
    }

    @Test
    fun `a film gets the tracks and the subtitles that a person chooses`() = clientTest {
        val key = "x" + "1".repeat(32)
        val client = withPlayer(PlayerAbility.TRACK_SELECTION, PlayerAbility.SUBTITLES, PlayerAbility.STYLED_SUBTITLES) {
            when (it.path) {
                "/api/videos/video-1/playback-information" ->
                    """{"data":{"audioTracks":[{"key":"audio-1","index":1,"language":"eng"},{"key":"audio-2","index":2,"language":"dan",
                        "codec":"eac3","channels":6}],
                        "subtitleTracks":[{"key":"$key","sourceKind":"sidecar","language":"dan","title":"Dansk","fontKeys":["f5"]},
                        {"key":"s4","index":4,"language":"eng","sourceKind":"embedded","isText":false}]}}"""
                "/api/videos/video-1/subtitle-assets/$key/sign" ->
                    """{"url":"/api/videos/video-1/subtitle-assets/$key?sig=abc","revision":"rev-1","sourceRevision":"source-1",
                        "format":"ass","mimeType":"text/x-ssa"}"""
                "/api/videos/video-1/subtitle-assets/$key" -> "[Script Info] Rødgrød 🍓"
                "/api/videos/video-1/subtitle-assets/f5/sign" ->
                    """{"url":"/api/videos/video-1/subtitle-assets/f5?sig=abc","revision":"rev-1","sourceRevision":"source-1",
                        "format":"font","mimeType":"font/ttf"}"""
                "/api/videos/video-1/subtitle-assets/f5" -> "FONT"
                else -> null
            }
        }
        client.perform("video.open", Film())
        plays(client, "Heat")
        val film = checkNotNull(player.item)
        assertTrue(film.staysAtEnd && film.isVideo)
        assertTrue("prepare" in player.commands)
        player.events?.contents(
            listOf(
                MediaTrack(TrackKind.AUDIO, 1, "eng", codec = "aac", channels = 2, isDefault = true, plays = true),
                MediaTrack(TrackKind.AUDIO, 2, "dan", "Kommentar 🎙", "aac", 6, isCommentary = true),
                MediaTrack(TrackKind.SUBTITLE, 4, "eng", hasPictures = true),
            ),
            listOf(Chapter(0.0, 60.5, "Åbning")),
        )

        client.perform("video.selectAudio", Choice("audio-2"))
        until("the sound") { TrackChoice(TrackKind.AUDIO, 2, place = 1, count = 2, "eac3", "dan", 6) in player.tracks }
        client.perform("video.selectSubtitle", Choice("s4"))
        until("the subtitle in the file") { TrackChoice(TrackKind.SUBTITLE, 4, place = 0, count = 1, "", "eng", 0) in player.tracks }
        player.tracks.clear()
        client.perform("video.selectSubtitle", Choice(key))
        until("the subtitle file") { player.subtitles.isNotEmpty() }
        val file = player.subtitles.last()
        assertEquals("[Script Info] Rødgrød 🍓", file.bytes.decodeToString())
        assertEquals(listOf(SubtitleFile.Format.ASS, "Dansk", "dan"), listOf(file.format, file.title, file.language))
        assertEquals(listOf("f5", "FONT", "font/ttf"), file.fonts.single().let { listOf(it.key, it.bytes.decodeToString(), it.mimeType) })
        client.perform("video.selectSubtitle", Choice(""))
        until("no subtitle") { "hideSubtitleFile ${film.id}" in player.commands }
        assertEquals(TrackChoice(TrackKind.SUBTITLE, null, place = 0, count = 0, "", "", 0), player.tracks.last())
    }

    @Test
    fun `a sound that the player cannot tell from another comes from the server once its tracks are read`() = clientTest {
        val client = withPlayer(PlayerAbility.TRACK_SELECTION) {
            if (it.path != "/api/videos/video-1/playback-information") null
            else """{"data":{"audioTracks":[{"key":"audio-1","index":1},{"key":"audio-2","index":2}],"subtitleTracks":[]}}"""
        }
        client.perform("video.open", Film())
        plays(client, "Heat")
        player.unclear = setOf(2)
        player.events?.contents(emptyList())
        player.events?.contents(listOf(MediaTrack(TrackKind.AUDIO, stream = null), MediaTrack(TrackKind.AUDIO, stream = null)))
        client.perform("video.selectAudio", Choice("audio-2"))
        until("the server's stream") { player.items.size == 2 }
        val delivery = network.requests.last { it.path == "/api/stream/delivery" }.body.decodeToString()
        assertTrue(delivery, """"audioStreamIndex":2""" in delivery && """"selectsTracksInFile":false""" in delivery)
    }

    private val normalized = """{"enabled":false,"normalizationEnabled":true}"""

    private class Asked(val client: BaanderClient, val item: ItemId, val answer: LoudnessAnswer)

    /** Plays a song on a device that measures, up to the question how loud it is. */
    private suspend fun ClientTest.asked(meter: FakeLoudnessMeter): Asked {
        services.loudnessMeter = meter
        val client = withPlayer {
            when (it.path) {
                "/api/user/audio-preferences" -> preferences(normalized)
                "/api/user/player-preferences" -> preferences("{}")
                else -> null
            }
        }
        client.perform("queue.start", songs)
        plays(client, "Tiger")
        until("a measurement") { meter.asked.isNotEmpty() }
        val (url, answer) = meter.asked.first()
        assertEquals("https://media.baander.app/song-1?exp=4102444800", url)
        val item = checkNotNull(player.item)
        assertFalse(item.isVideo)
        assertEquals(1.0, item.level, 0.0)
        return Asked(client, item.id, answer)
    }

    /** How often the core asked for this song. */
    private fun FakeLoudnessMeter.count(song: String) = asked.count { song in it.first }

    private fun ClientTest.levels(item: ItemId) =
        player.commands.filter { it.startsWith("setLevel $item ") }.map { it.substringAfterLast(' ').toDouble() }

    @Test
    fun `a song that is too loud plays quieter once another thread has measured it`() = clientTest {
        val meter = FakeLoudnessMeter()
        val asked = asked(meter)
        val loud = Loudness(integratedLufs = -8.0, samplePeakDbfs = -1.0, truePeakDbtp = -0.5, sampleRate = 44_100, channels = 2)
        withContext(Dispatchers.Default) {
            asked.answer.measured(loud)
            // It has its answer already.
            asked.answer.measured(loud.copy(integratedLufs = -40.0))
        }
        until("the lower level") { levels(asked.item).isNotEmpty() }
        until("the next song") { meter.count("song-2") > 0 }
        assertTrue(levels(asked.item).toString(), levels(asked.item).all { it > 0 && it < 0.7 })
    }

    @Test
    fun `a song that could not be measured plays as it is and is measured when it starts again`() = clientTest {
        val meter = FakeLoudnessMeter()
        val asked = asked(meter)
        asked.client.perform("queue.playAt", mapOf("index" to 0))
        until("the song again") { player.items.size == 2 }
        player.events?.started()
        delay(50)
        assertEquals(1, meter.count("song-1"))

        val playing = checkNotNull(player.item)
        asked.answer.measured(null)
        asked.client.perform("queue.playAt", mapOf("index" to 0))
        until("another question") { meter.count("song-1") == 2 }
        assertEquals(1.0, playing.level, 0.0)
        assertEquals(emptyList<Double>(), levels(playing.id).filter { it != 1.0 })
    }

    @Test
    fun `a meter that throws has measured nothing`() = clientTest {
        val urls = mutableListOf<String>()
        services.loudnessMeter = LoudnessMeasuring { url, _ ->
            urls += url
            throw ServiceException("There is no decoder.")
        }
        val client = withPlayer {
            if (it.path == "/api/user/audio-preferences") preferences(normalized) else null
        }
        client.perform("queue.start", songs)
        plays(client, "Tiger")
        client.perform("queue.playAt", mapOf("index" to 0))
        until("another question") { urls.count { "song-1" in it } > 1 }
        assertEquals(List(urls.size) { "There is no decoder." }, services.lines)
    }

    @Test
    fun `an app that measures nothing cannot normalize`() = clientTest {
        val client = withPlayer()
        assertTrue("normalization" in client.call<Unavailable>("playback.unavailableSettings").settings)
        client.close()

        services.loudnessMeter = FakeLoudnessMeter()
        val measuring = client()
        assertFalse("normalization" in measuring.call<Unavailable>("playback.unavailableSettings").settings)
    }

    /** An app that plays a song which the server has to encode. The answer to the encode stays open. */
    private suspend fun ClientTest.encode(): Pair<BufferId, HttpAnswer> {
        val client = withPlayer { if (it.path == "/api/stream/delivery") """{"kind":"encoded"}""" else null }
        client.perform("queue.start", songs)
        until("an item") { player.item != null }
        val buffer = (checkNotNull(player.item).source as Source.Buffer).id
        player.events?.needsBuffer()
        until("the encode") { network.asked("/api/stream/track") != null }
        return buffer to checkNotNull(network.asked("/api/stream/track"))
    }

    private fun direct(text: String): ByteBuffer = ByteBuffer.allocateDirect(text.length).put(text.encodeToByteArray()).apply { flip() }

    @Test
    fun `a body that arrives before the core's word fills the buffer in order`() = clientTest {
        val (buffer, encode) = encode()
        encode.head(200, emptyList())
        encode.body(direct("Og"))
        encode.body(direct("gS"))
        assertNull(player.buffers[buffer])
        until("the core's word") { player.buffers[buffer]?.size() == 4 }
        encode.body(direct(" and more"))
        assertNull(player.ends[buffer])
        encode.done()
        until("the whole song") { player.ends[buffer] == true }
        assertEquals("OggS and more", player.buffers[buffer].toString())
    }

    @Test
    fun `a buffer that cannot keep its bytes fails`() = clientTest {
        val (buffer, encode) = encode()
        player.isFull = true
        encode.head(200, emptyList())
        encode.body(direct("Ogg"))
        encode.done()
        until("the reason") { "The disk is full." in services.lines }
        until("the end of the buffer") { player.ends[buffer] == false }
    }
}
