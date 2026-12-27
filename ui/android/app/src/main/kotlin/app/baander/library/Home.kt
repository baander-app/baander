package app.baander.library

import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import app.baander.R
import app.baander.core.Account
import app.baander.core.ClientCore
import app.baander.core.Problem
import app.baander.core.Read
import app.baander.core.Rows
import app.baander.core.watch
import app.baander.design.BaanderTheme
import app.baander.design.ErrorState
import app.baander.design.PageHead
import app.baander.design.PersonButton
import app.baander.design.Skeleton
import app.baander.start.ObstaclePage
import app.baander.start.PageAction
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.stateIn
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

@Serializable
private data class MediaTypes(val filled: List<String>? = null)

/** A kind of media that the app offers, by its name in the client core. */
enum class Kind(val key: String, @param:StringRes val title: Int) {
    Music("music", R.string.kind_music),
    Movies("movies", R.string.kind_movies),
    Tv("tv", R.string.kind_tv),
}

/** The kinds of media that the account can see, or why they are not known. Neither while they are being read. */
data class Library(val kinds: List<Kind>? = null, val problem: Problem? = null)

class HomeModel(core: ClientCore, scope: CoroutineScope) {
    private val libraries = core.watch<Rows<JsonObject>>("library.libraries")
    val library: StateFlow<Library> = combine(core.watch<Read<MediaTypes>>("library.mediaTypes", "filled" to true), libraries) { types, read ->
        Library(types.value?.filled?.let { filled -> Kind.entries.filter { it.key in filled } }, read.failure)
    }.stateIn(scope, SharingStarted.WhileSubscribed(5000), Library())

    fun readAgain() = libraries.retry()
}

/** Where the app opens for somebody who is signed in: at the first kind of media that their account can see. */
@Composable
fun HomePage(model: HomeModel, account: Account, onSettings: () -> Unit, onAnotherServer: () -> Unit) {
    val library by model.library.collectAsStateWithLifecycle()
    val kinds = library.kinds
    val problem = library.problem
    if (kinds?.isEmpty() == true) return NoLibraryPage(model::readAgain, onSettings)
    Column(Modifier.fillMaxSize().safeDrawingPadding()) {
        val kind = kinds?.first() ?: Kind.Music.takeIf { problem != null }
        PageHead(kind?.let { stringResource(it.title) }.orEmpty()) {
            PersonButton(account.name, stringResource(R.string.settings), onSettings)
        }
        when {
            kinds != null -> Unit
            problem != null -> Box(Modifier.fillMaxSize(), Alignment.Center) {
                ErrorState(
                    problem.message,
                    stringResource(R.string.try_again),
                    model::readAgain,
                    otherAction = stringResource(R.string.another_server),
                    onOtherAction = onAnotherServer,
                )
            }
            else -> Skeleton(Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp))
        }
    }
}

@Composable
private fun NoLibraryPage(onCheck: () -> Unit, onSettings: () -> Unit) =
    ObstaclePage(stringResource(R.string.no_library_title), stringResource(R.string.no_library_text)) {
        PageAction(stringResource(R.string.no_library_check), onCheck)
        PageAction(stringResource(R.string.settings), onSettings, isPrimary = false)
    }
