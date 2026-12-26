package app.baander.playback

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

    /** From any thread. */
    fun needsBuffer()
}

internal class ReportsToClient(private val events: PlayerEvents) : ItemReports {
    override fun started() = events.started()
    override fun settled() = events.settled()
    override fun ended(end: End) = events.ended(end)
    override fun position(seconds: Double) = events.position(seconds)
    override fun duration(seconds: Double) = events.duration(seconds)
    override fun sampleRate(rate: Int) = events.sampleRate(rate)
    override fun waiting(waiting: Boolean) = events.waiting(waiting)
    override fun needsBuffer() = events.needsBuffer()
}
