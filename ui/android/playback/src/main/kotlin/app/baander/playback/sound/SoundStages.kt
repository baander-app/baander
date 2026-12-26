package app.baander.playback.sound

import androidx.media3.common.audio.AudioProcessor
import app.baander.client.ItemId
import app.baander.client.SoundStage

/** The processing that the person has chosen, between the decoder and the output. */
interface SoundStages {
    /**
     * ExoPlayer uses it on its own thread, for one song after the other. The media item in the timeline of its
     * `StreamMetadata` has the [ItemId] as `mediaId`.
     */
    val processor: AudioProcessor

    /**
     * The client's thread gives an item its stages, when it opens or appends the item and whenever they change. An item
     * that waits behind another one keeps them until its first sample comes. Without its own it gets those of the item
     * before it.
     */
    fun apply(item: ItemId, stages: List<SoundStage>)
}
