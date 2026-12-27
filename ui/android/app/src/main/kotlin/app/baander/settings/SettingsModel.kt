package app.baander.settings

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Problem
import app.baander.core.Rows
import app.baander.core.Watched
import app.baander.core.call
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.core.watch
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.catch
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.doubleOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

/** The most that this device streams on mobile data, and what else it can be. */
@Serializable
data class QualityLimit(val on: Boolean, val video: Int, val music: Int, val videoChoices: List<Choice>, val musicChoices: List<Choice>) {
    @Serializable
    data class Choice(val value: Int, val label: String)

    val videoLabel get() = labelOf(video, videoChoices)
    val musicLabel get() = labelOf(music, musicChoices)

    private fun labelOf(value: Int, choices: List<Choice>) = choices.firstOrNull { it.value == value }?.label.orEmpty()
}

/** The account's sound settings. */
@Serializable
data class SoundSettings(
    val payload: JsonObject = JsonObject(emptyMap()),
    val loaded: Boolean = false,
    val conflict: Int? = null,
    val failure: Problem? = null,
) {
    val isNormalized get() = switch("normalizationEnabled")
    val isEqualizerOn get() = switch("enabled")

    /** The preset of the equalizer. Null for a curve that somebody has made. */
    val preset: Preset?
        get() {
            val preset = Preset.entries.firstOrNull { it.key == text("preset") }
            // A band that is moved leaves its preset for the flat one.
            val isMade = text("eqMode") == "parametric" || (preset == Preset.Flat && gains().any { it != 0.0 })
            return preset.takeUnless { isMade }
        }

    private fun switch(name: String) = payload[name]?.jsonPrimitive?.booleanOrNull == true
    private fun text(name: String) = payload[name]?.jsonPrimitive?.contentOrNull
    private fun gains() = payload["bands"]?.jsonArray.orEmpty().map { it.jsonObject["gain"]?.jsonPrimitive?.doubleOrNull ?: 0.0 }
}

/** The curves that the equalizer brings along. */
enum class Preset { Flat, Rock, Pop, Jazz, Classical, Bass, Treble, Vocal, Loudness;

    val key get() = name.uppercase()
}

@Serializable
private data class Unavailable(val settings: List<String>)

@Serializable
private data class ChangedSettings(val settings: JsonObject)

/** A TV or another app that is signed in to the account. */
@Serializable
data class SignedInDevice(val chainId: String, val deviceName: String, val clientName: String = "", val lastUsedAt: String? = null)

/** What the settings pages show and change. */
class SettingsModel(private val core: ClientCore, private val scope: CoroutineScope) {
    /** Null while the app has no player, which knows no limit then. */
    val limit: StateFlow<QualityLimit?> = core.watch<QualityLimit>("playback.qualityLimit").whileShown()

    /** The names of the sound settings that have no effect here. Null while the app has no player. */
    val withoutEffect: StateFlow<List<String>?> = core.watch<Unavailable>("playback.unavailableSettings").map { it.settings }.whileShown()

    private val soundDocument = core.watch<SoundSettings>("settings.audio")
    val sound: StateFlow<SoundSettings?> = soundDocument.whileShown()

    private val deviceList: Watched<Rows<SignedInDevice>> = core.watch("devices.signedIn")
    val devices: StateFlow<Rows<SignedInDevice>?> = deviceList.whileShown()

    /** Why the last change was not made. */
    var problem by mutableStateOf<String?>(null)
        private set

    /** The names of playing are unknown to a client without a player, which ends their watch. */
    private fun <Value> Flow<Value>.whileShown(): StateFlow<Value?> = map<Value, Value?> { it }
        .catch { if (it is ClientFailure) emit(null) else throw it }
        .stateIn(scope, SharingStarted.WhileSubscribed(5000), null)

    fun changeLimit(on: Boolean? = null, video: Int? = null, music: Int? = null) =
        change("playback.setQualityLimit", "on" to on, "video" to video, "music" to music)

    fun normalize(on: Boolean) = change("settings.audio.change", "normalizationEnabled" to on)
    fun switchEqualizer(on: Boolean) = change("settings.audio.change", "enabled" to on)

    fun choose(preset: Preset) = work {
        val settings = sound.value?.payload ?: return@work
        val change = parametersOf("eqMode" to "graphic", "preset" to preset.key)
        val changed = core.call<ChangedSettings>("equalizer.change", "settings" to settings, "change" to change)
        core.perform("equalizer.save", "settings" to changed.settings)
    }

    fun keepSound() = change("settings.audio.keep")
    fun adoptSound() = change("settings.audio.adopt")
    fun readSoundAgain() = soundDocument.retry()

    fun readDevicesAgain() = deviceList.retry()

    fun signOut(device: SignedInDevice) = work {
        core.perform("devices.signOut", "chainId" to device.chainId)
        deviceList.refresh()
    }

    fun signOut() = change("session.logout")

    /** A page that is opened begins without what went wrong on another one. */
    fun forgetProblem() {
        problem = null
    }

    private fun change(name: String, vararg parameters: Pair<String, Any?>) = work { core.perform(name, *parameters) }

    private fun work(task: suspend () -> Unit) {
        scope.launch {
            problem = try {
                task()
                null
            } catch (failure: ClientFailure) {
                failure.message
            }
        }
    }
}
