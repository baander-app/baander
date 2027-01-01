package app.baander.playing

import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import app.baander.FakeCore
import app.baander.SampleLibrary

/** What the core says while something plays, for the albums and films of the sample library. */
object SamplePlaying {
    const val PHONE = """{"id":"phone","name":"Pixel 8","kind":"mobile","local":true,"plays":["song","video","spoken"]"""
    const val TV = """{"id":"tv","name":"Living room TV","kind":"tv","local":false,"plays":["song","video"]"""
    const val STUDY = """{"id":"study","name":"Study","kind":"browser","local":false,"active":false,"compatible":true,"plays":["song","video","spoken"]}"""

    /** The strip, by what a press on it does. */
    val strip = SemanticsMatcher("opens what is playing") { it.config.getOrNull(SemanticsActions.OnClick)?.label == "Open what is playing" }

    /** The songs of the album "Glass Harbour", with this one playing. */
    fun FakeCore.showSong(index: Int = 0, isPlaying: Boolean = true, position: Double = 62.0, isRemote: Boolean = false, more: String = "") {
        val song = SampleLibrary.albums[3].songs[index]
        show("playback", """{"kind":"song","id":"harbour-${index + 1}","title":"$song","subtitle":"Lily Broberg","album":"Glass Harbour",
            "artworkUrl":"/covers/harbour","remote":$isRemote,"playing":$isPlaying,"duration":243,"canSkip":true,"canSeek":true,"volume":0.5$more}""")
        show("playback.position", """{"position":$position}""")
        showQueue(index)
    }

    fun FakeCore.showQueue(index: Int = 0, songs: List<Int> = listOf(0, 1, 2), more: String = "") {
        val tracks = songs.joinToString {
            """{"publicId":"harbour-${it + 1}","title":"${SampleLibrary.albums[3].songs[it]}","artistName":"Lily Broberg","length":${243 - it * 23},"artworkUrl":"/covers/harbour"}"""
        }
        show("queue", """{"tracks":[$tracks],"index":$index,"name":"Glass Harbour"$more}""")
    }

    fun FakeCore.showFilm(isRemote: Boolean, isPlaying: Boolean = true) {
        show("playback", """{"kind":"video","id":"video:The Lamp Keeper","title":"The Lamp Keeper","subtitle":"Video","artworkUrl":"/posters/lamp",
            "remote":$isRemote,"playing":$isPlaying,"duration":6720,"canSeek":true,"volume":0.5}""")
        show("playback.position", """{"position":2830}""")
    }

    /** A book in its fourth chapter of [CHAPTERS], or in its only one without them. The songs of [showSong] wait behind it. */
    fun FakeCore.showBook(
        isPlaying: Boolean = true, position: Double = 18_760.0, isRemote: Boolean = false, hasChapters: Boolean = true, rate: Double = 1.25,
        sleep: String = "null", hasMusic: Boolean = true, more: String = "",
    ) {
        val index = if (hasChapters) CHAPTERS.indexOfLast { it.second <= position } else 0
        val start = if (hasChapters) CHAPTERS[index].second else 0
        val length = if (hasChapters) lengthOf(index) else BOOK_LENGTH
        val chapter = if (hasChapters) CHAPTERS[index].first else ""
        show("playback", """{"kind":"spoken","id":"lamp-1","title":"The Lamp on Hollow Point","subtitle":"Ellen Winther","artworkUrl":"/covers/tide",
            "chapter":"$chapter","chapterIndex":$index,"chapterStart":$start,"chapterLength":$length,"rate":$rate,
            "remote":$isRemote,"playing":$isPlaying,"duration":$BOOK_LENGTH,"canSkip":$hasChapters,"canSeek":true,"volume":0.5$more}""")
        show("playback.position", """{"position":$position}""")
        val chapters = CHAPTERS.indices.filter { hasChapters }.joinToString { """{"name":"${CHAPTERS[it].first}","start":${CHAPTERS[it].second},"length":${lengthOf(it)}}""" }
        show("spoken", """{"open":true,"chapters":[$chapters],"rate":$rate,"slowest":0.5,"fastest":3,"skipBack":15,"skipForward":30,"sleep":$sleep,
            "sleepMinutes":[15,30,45,60],"canReturnToMusic":$hasMusic}""")
    }

    /**
     * The episode "Ropes", whose file the server gets, [percent] of it until now, or does not get for the reason [failure]. The
     * songs of [showSong] wait behind it.
     */
    fun FakeCore.showGetting(percent: Int? = 40, failure: String = "", isPlaying: Boolean = failure.isEmpty()) {
        val message = failure.ifEmpty { "Getting the episode…" }
        val text = if (percent == null || failure.isNotEmpty()) message else "$message $percent\u00a0%"
        show("spoken", """{"open":false,"chapters":[],"rate":1,"slowest":0.5,"fastest":3,"skipBack":15,"skipForward":30,"sleep":null,
            "sleepMinutes":[15,30,45,60],"canReturnToMusic":true,
            "getting":{"item":"ropes","title":"Ropes","show":"Harbour Talk","coverUrl":"/covers/tide","percent":$percent,
                "failed":${failure.isNotEmpty()},"message":"$message","text":"$text"}}""")
        show("playback", """{"kind":"spoken","episode":true,"id":"ropes","title":"Ropes","subtitle":"Harbour Talk","artworkUrl":"/covers/tide",
            "playing":$isPlaying,"preparing":${failure.isEmpty()},"message":"$failure","duration":0,"canSkip":false,"canSeek":false,"volume":0.5}""")
        show("playback.position", """{"position":0}""")
    }

    const val NO_ANSWER = "The publisher's server did not answer."
    const val NO_ROOM = "There is no room for this episode. An administrator can raise the limit for podcasts."

    private const val BOOK_LENGTH = 49_854
    val CHAPTERS = listOf(
        "Low Tide" to 0, "The Second Keeper" to 4_300, "What the Storm Left on the Rocks below the Lighthouse" to 9_120,
        "The Keeper Takes Over the Lamp" to 17_805, "Chapter 5" to 18_992, "A Letter from the Mainland" to 25_400, "Fog" to 33_010, "The Long Night" to 41_777,
    )
    private fun lengthOf(chapter: Int) = (CHAPTERS.getOrNull(chapter + 1)?.second ?: BOOK_LENGTH) - CHAPTERS[chapter].second

    fun FakeCore.showStation() {
        show("playback", """{"kind":"station","id":"radio:kysten","title":"Radio Kysten","subtitle":"Denmark · Jazz","artworkUrl":"https://radio.baander.app/logo.png",
            "live":true,"playing":true}""")
        show("queue", """{"tracks":[],"index":0}""")
    }

    /** The state of the devices, of which the TV has the playback or this phone. [more] are other members of it. */
    fun FakeCore.showDevices(isTvActive: Boolean = false, devices: String = "", more: String = "") {
        val listed = devices.ifEmpty { """$PHONE,"active":${!isTvActive}},$TV,"active":$isTvActive},$STUDY""" }
        show("playback.devices", """{"connected":true,"devices":[$listed],"activeName":"${if (isTvActive) "Living room TV" else ""}"$more}""")
    }

    /** The core's words when a device that is gone keeps the playback. */
    const val UNCONFIRMED = "Previous playback is unconfirmed. Stop it on its original device, or choose Play here anyway in the playback destination menu."

    fun FakeCore.serveLyrics(lyrics: String = TIMED) = serve("lyrics.song") { SampleLibrary.value(lyrics) }

    private val TIMED = listOf(
        0 to "The harbour froze on Tuesday", 9 to "So clear you could see down", 21 to "I left my boots on the slipway", 30 to "And walked the light to the wall",
        42 to "Oh, glass harbour, hold still for me", 51 to "Keep the sky where I can reach", 60 to "If I break you with a pebble", 70 to "Mend yourself before the tide can teach",
        84 to "The gulls rehearse their arguments", 95 to "I fold your letter small", 104 to "And set it sailing past the harbour men",
    ).joinToString(prefix = """{"hasText":true,"lines":[""", postfix = "]}") { (time, text) -> """{"timestamp":$time,"timeText":"0:00","content":"$text"}""" }
}
