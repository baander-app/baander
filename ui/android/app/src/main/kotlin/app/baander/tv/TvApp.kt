package app.baander.tv

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEvent
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onPreviewKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.res.stringResource
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.navigation3.runtime.NavKey
import app.baander.FilmPicture
import app.baander.Page
import app.baander.Personal
import app.baander.PersonalModels
import app.baander.R
import app.baander.core.WhileSeen
import app.baander.design.BaanderTheme
import app.baander.design.Form
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.LocalCovers
import app.baander.viewing.FilmModel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.withTimeoutOrNull

/** The app on a TV, which belongs to a household. [onCaughtUp] is called once its pages are those of whoever has the TV now. */
@Composable
fun TvApp(household: HouseholdModel, personalModels: PersonalModels, onCaughtUp: () -> Unit, filmPicture: FilmPicture) = BaanderTheme(form = Form.Tv) {
    val isCaughtUp = household.isCaughtUp
    SideEffect { if (isCaughtUp) onCaughtUp() }
    val top = remember { TopPage() }
    val kept = rememberKeptPages()
    Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background).onPreviewKeyEvent { pressed(it, household, top) }) {
        val home = household.household ?: return@Box
        val member = home.active
        // Nobody else may see what one member has loaded.
        if (member == null) LaunchedEffect(Unit) { personalModels.forget() }
        val keyProblem = household.keyProblem
        if (keyProblem != null) return@Box NoKeys(keyProblem)
        val turn = if (member == null) null else remember(member.id, household.turn) { TurnOnTv(personalModels.of(member.account, member.id to household.turn), household.isBySend) }
        if (turn != null) FollowTurn(turn)
        val due = household.send.pin
        when {
            turn != null && due != null -> DuePinPage(due, household, top)
            turn != null && turn.personal.film.video?.open == true -> FilmPage(turn.personal, household, top, filmPicture)
            turn != null && household.send.playerOnly -> CompositionLocalProvider(LocalCovers provides turn.personal.covers) { MusicAlone(turn.personal, household, top) }
            household.serverPages.isNotEmpty() -> ServerPages(household, top)
            household.pages.isNotEmpty() -> HouseholdPages(household, top)
        }
        if (member != null && turn != null) key(member.id, kept.count(household.turn)) { PagesOf(member, turn, household, top, kept) }
        Sends(household)
    }
}

/** What the TV shows for a member until their turn ends. */
@Stable
private class TurnOnTv(val personal: Personal, isBySend: Boolean) {
    /** Music that has brought the member to this TV opens the page of what plays. */
    var awaitsMusic by mutableStateOf(isBySend)

    /** The page of the film that is open while nobody sees the app. The core ends the film then. */
    var film by mutableStateOf<NavKey?>(null)

    /** That page, to be shown now. */
    var filmToShow by mutableStateOf<NavKey?>(null)
}

@Composable
private fun FollowTurn(turn: TurnOnTv) {
    val personal = turn.personal
    WhileSeen(personal) { personal.playing.follow() }
    WhileSeen(personal) {
        personal.film.follow(
            onOpen = { turn.film = null },
            onClose = {
                turn.filmToShow = turn.film
                turn.film = null
            },
        )
    }
    LifecycleStartEffect(turn) { onStopOrDispose { turn.film = personal.film.page() } }
}

/** Where the film that is open is found in the library. */
private fun FilmModel.page(): NavKey? {
    val title = video?.shownTitle ?: return null
    if (!title.isEpisode) return Page.Movie(title.id)
    return factsOf(title).value?.text("seriesPublicId")?.takeIf { it.isNotEmpty() }?.let { Page.Series(it) }
}

/** So long a send may take until it plays, in milliseconds. */
private const val SENT_PLAYS = 10_000L

/** The pages of the member, which are [kept] for them. */
@Composable
private fun PagesOf(member: Member, turn: TurnOnTv, household: HouseholdModel, top: TopPage, kept: KeptPages) {
    kept.Turn(member.id)
    var isFromPicker by remember { mutableStateOf(false) }
    // The core can tell of a member who was just chosen while the choice is still there.
    var wasSeen by remember { mutableStateOf(false) }
    val isPlayerOver = turn.personal.film.video?.open == true || household.send.playerOnly || household.send.pin != null
    if (isPlayerOver) {
        LaunchedEffect(Unit) {
            isFromPicker = false
            turn.awaitsMusic = false
        }
    } else if (household.serverPages.isNotEmpty() || household.pages.isNotEmpty()) {
        LaunchedEffect(Unit) { isFromPicker = wasSeen && household.serverPages.isEmpty() && household.pages.firstOrNull() == HouseholdPage.Who }
    } else {
        kept.Of(member.id) {
            TvShell(household, member, turn.personal, top, isFromPicker) { pages ->
                turn.filmToShow?.let { film ->
                    LaunchedEffect(film) {
                        if (pages.last() != film) pages.add(film)
                        turn.filmToShow = null
                    }
                }
                if (turn.awaitsMusic) {
                    LaunchedEffect(Unit) {
                        val kind = withTimeoutOrNull(SENT_PLAYS) { snapshotFlow { turn.personal.playing.playback.kind }.first { it.isNotEmpty() } }
                        if ((kind == "song" || kind == "station") && pages.toList() == listOf(Start())) pages.begin(Entry.NowPlaying)
                        turn.awaitsMusic = false
                    }
                }
            }
        }
        SideEffect { wasSeen = true }
    }
}

@Composable
private fun NoKeys(reason: String) = Centered {
    Text(stringResource(R.string.start_no_keys_title), TextRole.TitleLg, heading = true)
    Refusal(reason)
}

/** Play and pause work on every page. Any other key goes on to what has the focus. */
private fun pressed(event: KeyEvent, household: HouseholdModel, top: TopPage): Boolean {
    if (event.type == KeyEventType.KeyDown) top.focus?.touched(moved = top.isRailFocused)
    val operation = when (event.key) {
        Key.MediaPlayPause -> "playback.toggle"
        Key.MediaPlay -> "playback.play"
        Key.MediaPause -> "playback.pause"
        else -> return false
    }
    if (event.type == KeyEventType.KeyDown && event.nativeKeyEvent.repeatCount == 0) household.tell(operation)
    return true
}
