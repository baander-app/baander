package app.baander.playing

import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import app.baander.FakeCore
import app.baander.SampleLibrary

/** What the core says while something plays, for the albums and films of the sample library. */
object SamplePlaying {
    const val PHONE = """{"id":"phone","name":"Pixel 8","kind":"mobile","local":true"""
    const val TV = """{"id":"tv","name":"Living room TV","kind":"tv","local":false"""
    const val STUDY = """{"id":"study","name":"Study","kind":"browser","local":false,"active":false,"compatible":true}"""

    /** The strip, by what a press on it does. */
    val strip = SemanticsMatcher("opens what is playing") { it.config.getOrNull(SemanticsActions.OnClick)?.label == "Open what is playing" }

    /** The songs of the album "Glass Harbour", with this one playing. */
    fun FakeCore.showSong(index: Int = 0, isPlaying: Boolean = true, position: Double = 62.0, isRemote: Boolean = false, more: String = "") {
        val song = SampleLibrary.albums[3].songs[index]
        show("playback", """{"kind":"song","id":"harbour-${index + 1}","title":"$song","subtitle":"Mira Solberg","album":"Glass Harbour",
            "artworkUrl":"/covers/harbour","remote":$isRemote,"playing":$isPlaying,"duration":243,"canSkip":true,"canSeek":true,"volume":0.5$more}""")
        show("playback.position", """{"position":$position}""")
        showQueue(index)
    }

    fun FakeCore.showQueue(index: Int = 0, songs: List<Int> = listOf(0, 1, 2), more: String = "") {
        val tracks = songs.joinToString {
            """{"publicId":"harbour-${it + 1}","title":"${SampleLibrary.albums[3].songs[it]}","artistName":"Mira Solberg","length":${243 - it * 23},"artworkUrl":"/covers/harbour"}"""
        }
        show("queue", """{"tracks":[$tracks],"index":$index,"name":"Glass Harbour"$more}""")
    }

    fun FakeCore.showFilm(isRemote: Boolean, isPlaying: Boolean = true) {
        show("playback", """{"kind":"video","id":"video:The Lamp Keeper","title":"The Lamp Keeper","subtitle":"Video","artworkUrl":"/posters/lamp",
            "remote":$isRemote,"playing":$isPlaying,"duration":6720,"canSeek":true,"volume":0.5}""")
        show("playback.position", """{"position":2830}""")
    }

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
