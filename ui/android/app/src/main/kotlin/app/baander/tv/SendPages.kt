package app.baander.tv

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Personal
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.Question
import app.baander.design.Sheet
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Tv
import app.baander.design.clock
import kotlin.time.Duration.Companion.seconds

/** What somebody has sent to this TV, over whatever it shows. */
@Composable
fun Sends(household: HouseholdModel) {
    val question = household.send.question
    val failure = household.send.failure
    when {
        question != null -> Question(
            question.title,
            question.message + " " + stringResource(R.string.tv_send_left, question.secondsLeft),
            accept = stringResource(R.string.play),
            onAccept = { household.tell("members.acceptSend") },
            decline = stringResource(R.string.tv_send_decline),
            onDecline = { household.tell("members.declineSend") },
        )
        failure != null -> SendFailure(failure, household)
    }
}

@Composable
private fun SendFailure(failure: Send.Failure, household: HouseholdModel) {
    val title = stringResource(R.string.tv_send_failed, failure.name)
    val dismiss = { household.tell("members.dismissSendFailure") }
    val earlier = failure.interrupted
    if (earlier != null) {
        Question(
            title,
            failure.message + " " + stringResource(R.string.tv_send_was_at, earlier.name, clock(earlier.position.seconds)),
            accept = earlier.resumeText,
            onAccept = { household.tell("members.resumeInterrupted") },
            decline = stringResource(R.string.close),
            onDecline = dismiss,
        )
    } else {
        Sheet(title, dismiss) {
            Text(failure.message, TextRole.Body, Modifier.padding(bottom = 20.dp), BaanderTheme.colors.mutedForeground)
            Row { Button(stringResource(R.string.close), dismiss) }
        }
    }
}

/** Asks for the PIN of the [due] member before their pages show, once what they have sent is over. */
@Composable
fun DuePinPage(due: Send.Due, household: HouseholdModel, top: TopPage) = FocusedPage(isTop = true, top, Modifier.fillMaxSize()) {
    BackHandler(onBack = household::cancelDuePin)
    Centered { PinPad(stringResource(R.string.tv_pin_title, due.name), household.problem, household.isBusy, { household.enterDuePin(due, it) }) }
}

/** The music that somebody with a PIN has sent, and nothing that leads to their library. */
@Composable
fun MusicAlone(personal: Personal, household: HouseholdModel, top: TopPage) =
    FocusedPage(isTop = true, top, Modifier.fillMaxSize().padding(horizontal = Tv.SafeAreaHorizontal - PageSides)) {
        BackHandler { household.tell("members.leavePlayer") }
        if (personal.playing.isAnything) NowPlayingPage(personal.playing, ways = null)
        else Centered { Text(stringResource(R.string.film_loading), TextRole.Body, color = BaanderTheme.colors.mutedForeground) }
    }
