package app.baander.playback.service

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.media.AudioAttributes
import android.media.AudioFocusRequest
import android.media.AudioManager

/**
 * The right to be heard, which Android gives to one app at a time. Android itself plays music more quietly during a short
 * sound of another app, such as a direction. What is spoken pauses for it, because nobody understands two voices at once.
 */
internal class AudioFocus(context: Context, private val changed: (Change) -> Unit) {
    enum class Change { GONE, GONE_FOR_A_WHILE, BACK }
    enum class Answer { GRANTED, LATER, REFUSED }

    private val audio = context.getSystemService(AudioManager::class.java)

    /** Android knows the app by it, so a request for speech takes the place of the one for music. */
    private val listener = AudioManager.OnAudioFocusChangeListener { change ->
        when (change) {
            AudioManager.AUDIOFOCUS_GAIN -> changed(Change.BACK)
            AudioManager.AUDIOFOCUS_LOSS -> changed(Change.GONE)
            AudioManager.AUDIOFOCUS_LOSS_TRANSIENT -> changed(Change.GONE_FOR_A_WHILE)
            AudioManager.AUDIOFOCUS_LOSS_TRANSIENT_CAN_DUCK -> if (current == speech) changed(Change.GONE_FOR_A_WHILE)
        }
    }
    private val music: AudioFocusRequest = requestFor(AudioAttributes.CONTENT_TYPE_MUSIC)
    private val speech: AudioFocusRequest = requestFor(AudioAttributes.CONTENT_TYPE_SPEECH)

    /** The one that Android has granted or keeps for later. */
    private var current: AudioFocusRequest? = null

    private fun requestFor(content: Int): AudioFocusRequest = AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN)
        .setAudioAttributes(AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_MEDIA).setContentType(content).build())
        .setAcceptsDelayedFocusGain(true)
        .setWillPauseWhenDucked(content == AudioAttributes.CONTENT_TYPE_SPEECH)
        .setOnAudioFocusChangeListener(listener)
        .build()

    fun request(isSpoken: Boolean): Answer {
        val request = if (isSpoken) speech else music
        val answer = when (audio.requestAudioFocus(request)) {
            AudioManager.AUDIOFOCUS_REQUEST_GRANTED -> Answer.GRANTED
            AudioManager.AUDIOFOCUS_REQUEST_DELAYED -> Answer.LATER
            else -> Answer.REFUSED
        }
        current = request.takeIf { answer != Answer.REFUSED }
        return answer
    }

    fun abandon() {
        current?.let(audio::abandonAudioFocusRequest)
        current = null
    }
}

/** Hears that the sound is about to leave the headphones for the loudspeaker, because they were unplugged or switched off. */
internal class Headphones(private val context: Context, private val gone: () -> Unit) {
    private val receiver = object : BroadcastReceiver() {
        override fun onReceive(context: Context, intent: Intent) = gone()
    }

    var isWatched = false
        set(watched) {
            if (field == watched) return
            field = watched
            if (watched) context.registerReceiver(receiver, IntentFilter(AudioManager.ACTION_AUDIO_BECOMING_NOISY))
            else context.unregisterReceiver(receiver)
        }
}
