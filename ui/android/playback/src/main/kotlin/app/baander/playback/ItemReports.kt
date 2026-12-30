package app.baander.playback

import app.baander.client.MediaTrack
import app.baander.client.PlayerEvents
import app.baander.client.PlayerEvents.End

/** What [Media3Player] tells about one item. Only a client can make its [PlayerEvents], so tests listen here. */
internal interface ItemReports {
    fun started()
    fun settled()
    fun ended(end: End)
    fun position(seconds: Double)
    fun duration(seconds: Double)
    fun sampleRate(rate: Int)
    fun waiting(waiting: Boolean)
    fun loading()

    /** From any thread. */
    fun needsBuffer()
}

/** What it tells about a film besides. */
internal interface FilmReports : ItemReports {
    fun buffered(seconds: Double)
    fun frameRate(rate: Double)
    fun highDynamicRange(shown: Boolean)
    fun passthrough(used: Boolean)
    fun contents(tracks: List<MediaTrack>)
}

internal class ReportsToClient(private val events: PlayerEvents) : FilmReports {
    override fun started() = events.started()
    override fun settled() = events.settled()
    override fun ended(end: End) = events.ended(end)
    override fun position(seconds: Double) = events.position(seconds)
    override fun duration(seconds: Double) = events.duration(seconds)
    override fun sampleRate(rate: Int) = events.sampleRate(rate)
    override fun waiting(waiting: Boolean) = events.waiting(waiting)
    override fun loading() = events.loading()
    override fun needsBuffer() = events.needsBuffer()
    override fun buffered(seconds: Double) = events.buffered(seconds)
    override fun frameRate(rate: Double) = events.frameRate(rate)
    override fun highDynamicRange(shown: Boolean) = events.highDynamicRange(shown)
    override fun passthrough(used: Boolean) = events.passthrough(used)
    override fun contents(tracks: List<MediaTrack>) = events.contents(tracks)
}
