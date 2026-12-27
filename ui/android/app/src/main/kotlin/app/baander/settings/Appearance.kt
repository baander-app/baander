package app.baander.settings

import android.content.Context
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.core.content.edit
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Read
import app.baander.core.Session
import app.baander.core.perform
import app.baander.core.watch
import app.baander.design.Accent
import app.baander.design.Mood
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import kotlinx.serialization.Serializable

/** What this device knows of its look. [follows] is what somebody chose here, and [mood] what the account has. */
data class Look(val follows: Boolean? = null, val mood: Mood? = null, val accent: Accent = Accent.Violet) {
    /** The rule of the client core's `settings/appearance.h`, which has no name for apps yet. */
    val followsSystem: Boolean get() = follows ?: !mood.isLight

    fun moodShown(systemIsDark: Boolean): Mood = when {
        !followsSystem -> mood ?: Mood.Dark
        systemIsDark -> Mood.Dark
        else -> mood.takeIf { it.isLight } ?: Mood.Balanced
    }

    private val Mood?.isLight get() = this != null && this != Mood.Dark
}

/** Keeps the look on this device, so that the first page after a start has it too. */
class LookStore(context: Context) {
    private val entries = context.getSharedPreferences("look", Context.MODE_PRIVATE)

    fun read() = Look(
        follows = if (FOLLOWS in entries) entries.getBoolean(FOLLOWS, true) else null,
        mood = named<Mood>(entries.getString(MOOD, null)),
        accent = named<Accent>(entries.getString(ACCENT, null)) ?: Accent.Violet,
    )

    fun write(look: Look) = entries.edit {
        look.follows?.let { putBoolean(FOLLOWS, it) }
        look.mood?.let { putString(MOOD, it.key) }
        putString(ACCENT, look.accent.key)
    }

    private companion object {
        const val FOLLOWS = "follows"
        const val MOOD = "mood"
        const val ACCENT = "accent"
    }
}

/** The name that the server and the design tokens have for a mood or an accent. */
val Enum<*>.key: String get() = name.lowercase()

private inline fun <reified Choice : Enum<Choice>> named(key: String?): Choice? = enumValues<Choice>().firstOrNull { it.key == key }

@Serializable
private data class MoodChoice(val mood: String)

@Serializable
private data class AccentChoice(val color: String)

/** The look of the app: the account's, and whether this device follows the system's light setting. */
class AppearanceModel(private val core: ClientCore, private val store: LookStore) : ViewModel() {
    var look by mutableStateOf(store.read())
        private set
    var problem by mutableStateOf<String?>(null)
        private set

    init {
        follow<MoodChoice>("settings.themeMood") { choice -> named<Mood>(choice.mood)?.let { change(look.copy(mood = it)) } }
        follow<AccentChoice>("settings.accentColor") { choice -> named<Accent>(choice.color)?.let { change(look.copy(accent = it)) } }
    }

    /** Reads what the account has, for as long as somebody is signed in. */
    @OptIn(ExperimentalCoroutinesApi::class)
    private inline fun <reified Choice> follow(name: String, crossinline use: (Choice) -> Unit) {
        viewModelScope.launch {
            core.watch<Session>("session").map { it.account?.id }.distinctUntilChanged()
                .flatMapLatest { account -> if (account == null) emptyFlow() else core.watch<Read<Choice>>(name) }
                .collect { read -> read.value?.let { use(it) } }
        }
    }

    fun forgetProblem() {
        problem = null
    }

    private fun change(next: Look) {
        look = next
        store.write(next)
    }

    fun followSystem(follows: Boolean) = change(look.copy(follows = follows))

    /** The device then keeps it, whatever the system has. */
    fun choose(mood: Mood) {
        change(look.copy(follows = false, mood = mood))
        save("settings.saveThemeMood", "mood" to mood.key)
    }

    fun choose(accent: Accent) {
        change(look.copy(accent = accent))
        save("settings.saveAccentColor", "color" to accent.key)
    }

    private fun save(name: String, value: Pair<String, String>) {
        viewModelScope.launch {
            problem = try {
                core.perform(name, value)
                null
            } catch (failure: ClientFailure) {
                failure.message
            }
        }
    }
}
