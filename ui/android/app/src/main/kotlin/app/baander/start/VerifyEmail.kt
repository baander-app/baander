package app.baander.start

import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.res.stringResource
import androidx.lifecycle.compose.LifecycleStartEffect
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.Account
import app.baander.core.ClientCore
import app.baander.core.Session
import app.baander.core.call
import app.baander.core.perform
import app.baander.design.Lucide
import app.baander.design.Notice
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch
import kotlinx.serialization.Serializable

@Serializable
private data class Said(val message: String)

/** Waits until the owner of the account has opened the link in an email. */
class VerifyEmailModel(private val core: ClientCore, private val scope: CoroutineScope) {
    sealed interface News {
        /** What the server or the client core says. */
        data class Said(val text: String, val isProblem: Boolean) : News
        data object NotYet : News
    }

    var news by mutableStateOf<News?>(null)
        private set
    var isBusy by mutableStateOf(false)
        private set

    fun sendAgain() = work { News.Said(core.call<Said>("session.resendVerificationEmail").message, isProblem = false) }

    /** The link opens in a browser, so the answer is likely there when the person comes back. */
    fun check(isAsked: Boolean) = work {
        core.perform("session.refresh")
        if (isAsked && core.call<Session>("session").account?.awaitsVerification == true) News.NotYet else null
    }

    fun signOut() = work {
        core.perform("session.logout")
        null
    }

    private fun work(task: suspend () -> News?) {
        if (isBusy) return
        isBusy = true
        scope.launch {
            news = try {
                task()
            } catch (failure: ClientFailure) {
                News.Said(failure.message, isProblem = true)
            } finally {
                isBusy = false
            }
        }
    }
}

/** Stands in the place of the library while the account has yet to show that its email address is right. */
@Composable
fun VerifyEmailPage(model: VerifyEmailModel, account: Account) {
    LifecycleStartEffect(model) {
        model.check(isAsked = false)
        onStopOrDispose {}
    }
    PageFrame(
        actions = {
            PageAction(stringResource(R.string.verify_check), { model.check(isAsked = true) }, enabled = !model.isBusy)
            PageAction(stringResource(R.string.verify_send_again), model::sendAgain, isPrimary = false, enabled = !model.isBusy)
            PageAction(stringResource(R.string.sign_out), model::signOut, isPrimary = false, enabled = !model.isBusy)
        },
    ) {
        PageTitle(
            stringResource(R.string.verify_title),
            stringResource(R.string.verify_text, account.pendingEmail.ifEmpty { account.email }),
        )
        when (val news = model.news) {
            is VerifyEmailModel.News.Said ->
                Notice(news.text, icon = if (news.isProblem) Lucide.TriangleAlert else Lucide.Check, isError = news.isProblem)
            VerifyEmailModel.News.NotYet -> Notice(stringResource(R.string.verify_not_yet))
            null -> Unit
        }
    }
}
