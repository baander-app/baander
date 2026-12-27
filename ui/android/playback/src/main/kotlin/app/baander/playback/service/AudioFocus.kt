package app.baander.playback.service

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.media.AudioAttributes
import android.media.AudioFocusRequest
import android.media.AudioManager

/**
 * The right to be heard, which Android gives to one app at a time. A short sound of another app, such as a direction, is
 * not reported: Android itself then plays this app more quietly.
 */
internal class AudioFocus(context: Context, private val changed: (Change) -> Unit) {
    enum class Change { GONE, GONE_FOR_A_WHILE, BACK }
    enum class Answer { GRANTED, LATER, REFUSED }

    private val audio = context.getSystemService(AudioManager::class.java)
    private val request = AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN)
        .setAudioAttributes(
            AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_MEDIA).setContentType(AudioAttributes.CONTENT_TYPE_MUSIC).build(),
        )
        .setAcceptsDelayedFocusGain(true)
        .setOnAudioFocusChangeListener { change ->
            when (change) {
                AudioManager.AUDIOFOCUS_GAIN -> changed(Change.BACK)
                AudioManager.AUDIOFOCUS_LOSS -> changed(Change.GONE)
                AudioManager.AUDIOFOCUS_LOSS_TRANSIENT -> changed(Change.GONE_FOR_A_WHILE)
            }
        }
        .build()
    private var isRequested = false

    fun request(): Answer = when (audio.requestAudioFocus(request)) {
        AudioManager.AUDIOFOCUS_REQUEST_GRANTED -> Answer.GRANTED
        AudioManager.AUDIOFOCUS_REQUEST_DELAYED -> Answer.LATER
        else -> Answer.REFUSED
    }.also { isRequested = it != Answer.REFUSED }

    fun abandon() {
        if (!isRequested) return
        isRequested = false
        audio.abandonAudioFocusRequest(request)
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
