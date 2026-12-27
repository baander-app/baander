package app.baander.tv

import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.MutableIntState
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.Stable
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.SaveableStateHolder
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.saveable.rememberSaveableStateHolder

/**
 * The pages of the member who uses the TV. They come back as they were when the ones over them are left, and when that
 * member is chosen again after Android has ended the app. They go with the member's turn, so nobody else gets them.
 */
@Stable
class KeptPages internal constructor(private val holder: SaveableStateHolder, private val owner: MutableState<String>, private val turns: MutableIntState) {
    /** The turns before this process, which counts its own from 0. What a page has saved is found by the whole count. */
    private val before = turns.intValue

    fun count(turn: Int): Int = (before + turn).also { turns.intValue = it }

    /** Stands in the composition for as long as the turn of the [member] lasts. */
    @Composable
    fun Turn(member: String) = DisposableEffect(member) {
        if (owner.value != member) holder.removeState(owner.value)
        owner.value = member
        onDispose { holder.removeState(member) }
    }

    @Composable
    fun Of(member: String, pages: @Composable () -> Unit) = holder.SaveableStateProvider(member, pages)
}

@Composable
fun rememberKeptPages(): KeptPages {
    val holder = rememberSaveableStateHolder()
    val owner = rememberSaveable { mutableStateOf("") }
    val turns = rememberSaveable { mutableIntStateOf(0) }
    return remember { KeptPages(holder, owner, turns) }
}
