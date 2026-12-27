package app.baander

import androidx.lifecycle.ViewModel
import app.baander.core.ClientCore
import app.baander.library.HomeModel
import app.baander.settings.SettingsModel
import app.baander.start.VerifyEmailModel
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel

/** What the pages of one account show and do, for as long as the [scope] is there. */
class Personal(core: ClientCore, val scope: CoroutineScope) {
    val verifyEmail = VerifyEmailModel(core, scope)
    val home = HomeModel(core, scope)
    val settings = SettingsModel(core, scope)
}

/** Holds the models of the account that is signed in. The next one gets new ones, and so nothing of what the first has seen. */
class PersonalModels(private val core: ClientCore) : ViewModel() {
    private var owner: String? = null
    private lateinit var current: Personal

    fun of(account: String): Personal {
        if (account != owner) {
            end()
            owner = account
            current = Personal(core, CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate))
        }
        return current
    }

    private fun end() {
        if (owner != null) current.scope.cancel()
    }

    override fun onCleared() = end()
}
