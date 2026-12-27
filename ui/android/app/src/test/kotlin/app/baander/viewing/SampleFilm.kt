package app.baander.viewing

import app.baander.FakeCore

/** What the client core tells of the film or the episode that this phone has open. */
class SampleFilm(private val core: FakeCore) {
    private val state = linkedMapOf(
        "open" to "true", "videoId" to "\"v3\"", "titleKind" to "\"episode\"", "titleId" to "\"s1-e3\"",
        "title" to "\"Harbour Watch · S01 E03 · A Light on Skerry Nine\"", "state" to "\"playing\"", "error" to "\"\"", "bufferedUntil" to "1100",
        "audioTracks" to """[{"key":"a1","label":"Dansk · DAN · AC3 · 5.1"},{"key":"a2","label":"English · ENG · AAC · 2 ch"}]""", "audioTrack" to "\"a1\"",
        "subtitleTracks" to """[{"key":"t1","label":"English"},{"key":"t2","label":"Dansk"}]""", "subtitleTrack" to "\"t1\"",
        "qualities" to """[{"key":"auto","label":"Auto"},{"key":"1080p","label":"1080p"},{"key":"720p","label":"720p"}]""", "quality" to "\"auto\"",
        "delivery" to "\"Direct play\"",
    )

    init {
        core.show("video", """{"open":false}""")
    }

    /** Opens it, or changes this of it. */
    fun tell(vararg changes: Pair<String, Any?>) {
        for ((name, value) in changes) state[name] = if (value is String && !value.startsWith("{")) "\"$value\"" else "$value"
        core.show("video", state.entries.joinToString(prefix = "{", postfix = "}") { (name, value) -> "\"$name\":$value" })
        core.show("playback", """{"kind":"video","duration":3060}""")
        core.show("playback.position", """{"position":826}""")
    }

    fun close() = core.show("video", """{"open":false}""")

    fun movie() = tell("titleKind" to "movie", "titleId" to "lamp", "videoId" to "video-lamp", "title" to "The Lamp Keeper")
}
