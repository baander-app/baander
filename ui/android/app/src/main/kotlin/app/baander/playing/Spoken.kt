package app.baander.playing

import app.baander.playback.service.Getting
import kotlinx.serialization.Serializable
import kotlin.math.roundToInt

/** The core rounds a speed to a twentieth. */
private const val STEPS_IN_ONE = 20.0

/** The state `spoken`: what a player offers besides while a book or an episode is open, here or on another device. */
@Serializable
data class Spoken(
    val chapters: List<Chapter> = emptyList(),
    val rate: Double = 1.0,
    val slowest: Double = 1.0,
    val fastest: Double = 1.0,
    /** The seconds of the two skips. */
    val skipBack: Double = 0.0,
    val skipForward: Double = 0.0,
    val sleep: Sleep? = null,
    val sleepMinutes: List<Int> = emptyList(),
    /** There is a queue of songs, which waits meanwhile. */
    val canReturnToMusic: Boolean = false,
    val getting: Getting? = null,
) {
    /** Its times are in seconds of the whole item. */
    @Serializable
    data class Chapter(val name: String = "", val start: Double = 0.0, val length: Double = 0.0)

    /** The sleep timer, whose [minutes] were chosen. Both are null for the end of the chapter. */
    @Serializable
    data class Sleep(val minutes: Int? = null, val minutesLeft: Int? = null)

    /** The speeds that can be chosen, as steps from 1 on. */
    val rateSteps get() = stepOf(fastest)

    fun stepOf(rate: Double) = 1 + ((rate - slowest) * STEPS_IN_ONE).roundToInt()
    fun rateOf(step: Int) = ((slowest * STEPS_IN_ONE).roundToInt() + step - 1) / STEPS_IN_ONE
}
