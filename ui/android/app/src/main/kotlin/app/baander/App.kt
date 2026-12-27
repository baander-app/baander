package app.baander

import androidx.compose.foundation.background
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.navigation3.runtime.NavKey
import androidx.navigation3.runtime.rememberNavBackStack
import app.baander.core.Account
import app.baander.design.BaanderTheme
import app.baander.library.HomePage
import app.baander.settings.AppearanceModel
import app.baander.settings.AppearancePage
import app.baander.settings.DevicesPage
import app.baander.settings.EqualizerPage
import app.baander.settings.QualityLimitPage
import app.baander.settings.SettingsPage
import app.baander.settings.WithoutEffectPage
import app.baander.start.NoKeysPage
import app.baander.start.StartModel
import app.baander.start.StartPages
import app.baander.start.VerifyEmailPage
import kotlinx.serialization.Serializable

/** A page for somebody who is signed in. */
@Serializable
sealed interface Page : NavKey {
    @Serializable data object Home : Page
    @Serializable data object Settings : Page
    @Serializable data object QualityLimit : Page
    @Serializable data object Equalizer : Page
    @Serializable data object WithoutEffect : Page
    @Serializable data object Appearance : Page
    @Serializable data object Devices : Page
}

/** The app on a phone or tablet, which belongs to one person. */
@Composable
fun App(start: StartModel, appearance: AppearanceModel, personalModels: PersonalModels) {
    val look = appearance.look
    val mood = look.moodShown(isSystemInDarkTheme())
    BaanderTheme(mood, look.accent) {
        Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background)) {
            val pages = rememberNavBackStack(Page.Home)
            val session = start.session ?: return@Box
            val account = session.account.takeIf { session.signedIn }
            val keyProblem = start.keyProblem
            when {
                account == null && keyProblem != null -> NoKeysPage(keyProblem)
                account == null || start.isChoosingServer -> StartPages(start)
                else -> {
                    val personal = remember(account.id) { personalModels.of(account.id) }
                    if (account.awaitsVerification) return@Box VerifyEmailPage(personal.verifyEmail, account)
                    PageStack(pages, { pages.removeLastOrNull() }) { page ->
                        // A page that is on its way out can still be pressed.
                        val turn = { change: () -> Unit ->
                            if (pages.last() == page) {
                                personal.settings.forgetProblem()
                                appearance.forgetProblem()
                                change()
                            }
                        }
                        PersonalPage(
                            page as Page, personal, start, appearance, account,
                            onOpen = { next -> turn { pages.add(next) } },
                            onBack = { turn { pages.removeLastOrNull() } },
                        )
                    }
                }
            }
            // The next account begins at its library.
            if (account == null) LaunchedEffect(Unit) { while (pages.size > 1) pages.removeLastOrNull() }
        }
    }
}

@Composable
private fun PersonalPage(
    page: Page,
    personal: Personal,
    start: StartModel,
    appearance: AppearanceModel,
    account: Account,
    onOpen: (Page) -> Unit,
    onBack: () -> Unit,
) {
    val onAnotherServer = start::chooseServer
    val settings = personal.settings
    when (page) {
        Page.Home -> HomePage(personal.home, account, onSettings = { onOpen(Page.Settings) }, onAnotherServer)
        Page.Settings -> SettingsPage(settings, appearance.look, start.session?.server.orEmpty(), onOpen, onAnotherServer, onBack)
        Page.QualityLimit -> QualityLimitPage(settings, onBack)
        Page.Equalizer -> EqualizerPage(settings, onAnotherServer, onBack)
        Page.WithoutEffect -> WithoutEffectPage(settings, onBack)
        Page.Appearance -> AppearancePage(appearance, appearance.look.moodShown(isSystemInDarkTheme()), onBack)
        Page.Devices -> DevicesPage(settings, onAnotherServer, onBack)
    }
}
