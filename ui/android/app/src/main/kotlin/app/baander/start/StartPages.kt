package app.baander.start

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.content.Intent
import android.net.Uri
import android.provider.Settings
import androidx.activity.compose.BackHandler
import androidx.activity.compose.LocalActivity
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts.RequestPermission
import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.ui.Modifier
import androidx.compose.ui.autofill.ContentType
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentType
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import app.baander.PageStack
import app.baander.R
import app.baander.core.WhileSeen
import app.baander.design.BaanderTheme
import app.baander.design.CodeField
import app.baander.design.Field
import app.baander.design.Lucide
import app.baander.design.Notice
import app.baander.design.PasswordField
import app.baander.design.SettingRow
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.platform.LocalNetwork

/** The way from the first start to a signed-in account, and from any page to another server. */
@Composable
fun StartPages(model: StartModel) {
    AskForNetwork(model.finder)
    BackHandler(model.isChoosingServer && model.pages.size == 1, model::back)
    PageStack(model.pages, model::back) { page ->
        when (page) {
            StartPage.FindServer -> FindServerPage(onContinue = model.finder::askForNetwork, onTypeAddress = model.finder::typeAddress)
            StartPage.Servers -> ServersPage(model.finder)
            StartPage.NetworkBlocked -> NetworkBlockedPage(onAnotherServer = model::back)
            StartPage.SignIn -> SignInPage(model)
            StartPage.Code -> CodePage(model)
        }
    }
}

/** Asks only while [LocalNetwork] says that it is closed, which it never is on an Android without this permission. */
@SuppressLint("InlinedApi")
@Composable
fun AskForNetwork(finder: ServerFinder) {
    LifecycleStartEffect(finder) {
        finder.returned()
        onStopOrDispose {}
    }
    val activity = LocalActivity.current
    val question = rememberLauncherForActivityResult(RequestPermission()) { finder.networkAnswered() }
    if (!finder.isAskingForNetwork) return
    LaunchedEffect(question) {
        finder.networkAsked()
        // Somebody who has refused it once gets the page that names the permission, not a second question.
        val wasRefused = activity?.shouldShowRequestPermissionRationale(Manifest.permission.ACCESS_LOCAL_NETWORK) == true
        if (wasRefused && finder.pages.last() == StartPage.Servers) finder.networkAnswered()
        else question.launch(Manifest.permission.ACCESS_LOCAL_NETWORK)
    }
}

@Composable
fun FindServerPage(onContinue: () -> Unit, onTypeAddress: () -> Unit) = PageFrame(
    actions = {
        PageAction(stringResource(R.string.start_continue), onContinue)
        PageAction(stringResource(R.string.start_type_address), onTypeAddress, isPrimary = false)
    },
) {
    Logo(Modifier.padding(top = 24.dp, bottom = 20.dp))
    PageTitle(stringResource(R.string.start_find_title), stringResource(R.string.start_find_text))
}

/** The servers of the home network, for as long as they are on the screen. */
@Composable
fun nearbyServers(finder: ServerFinder): List<NearbyServer> {
    WhileSeen(finder to finder.isNetworkClosed, finder::findServers)
    return finder.nearby.collectAsStateWithLifecycle().value
}

/** What there is to say above the [nearby] servers. */
@StringRes
fun serversTextOf(finder: ServerFinder, nearby: List<NearbyServer>): Int = when {
    finder.isNetworkClosed -> R.string.start_servers_blocked
    nearby.isEmpty() -> R.string.start_servers_looking
    else -> R.string.start_servers_found
}

/** Android's page about this app, where a person allows what they have refused. */
fun Activity.openAppSettings() =
    startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null)))

@Composable
private fun ServersPage(finder: ServerFinder) {
    val nearby = nearbyServers(finder)
    PageFrame(
        actions = {
            val label = if (finder.isConnecting) R.string.start_connecting else R.string.start_connect
            PageAction(stringResource(label), finder::connect, enabled = !finder.isConnecting)
        },
    ) {
        PageTitle(stringResource(R.string.start_servers_title), stringResource(serversTextOf(finder, nearby)))
        Column(Modifier.outdented().padding(bottom = 30.dp), Arrangement.spacedBy(2.dp)) {
            for (server in nearby) {
                SettingRow(server.name, { finder.choose(server) }, Modifier.heightIn(min = 64.dp), subtitle = server.url, icon = Lucide.Server)
            }
        }
        Field(
            finder.address,
            stringResource(if (finder.isNetworkClosed) R.string.start_address_only else R.string.start_address),
            placeholder = "https://",
            error = finder.problem,
            keyboardOptions = typed(KeyboardType.Uri, ImeAction.Go),
            onSubmit = finder::connect,
        )
    }
}

@Composable
fun NetworkBlockedPage(onAnotherServer: () -> Unit) {
    val activity = LocalActivity.current
    ObstaclePage(stringResource(R.string.start_blocked_title), stringResource(R.string.start_blocked_text)) {
        PageAction(stringResource(R.string.start_open_settings), { activity?.openAppSettings() })
        PageAction(stringResource(R.string.another_server), onAnotherServer, isPrimary = false)
    }
}

@Composable
fun NoKeysPage(reason: String) =
    ObstaclePage(stringResource(R.string.start_no_keys_title), reason + " " + stringResource(R.string.start_no_keys_text)) {}

/** An address is no language, so the keyboard changes nothing in it. */
private fun typed(type: KeyboardType, action: ImeAction) =
    KeyboardOptions(KeyboardCapitalization.None, autoCorrectEnabled = false, type, action)

private val LoginName = ContentType.EmailAddress + ContentType.Username

@Composable
private fun SignInPage(model: StartModel) = PageFrame(
    actions = {
        val label = if (model.isSigningIn) R.string.start_signing_in else R.string.start_sign_in
        PageAction(stringResource(label), model::signIn, enabled = model.canSignIn)
        PageAction(stringResource(R.string.another_server), model::chooseServer, isPrimary = false)
    },
) {
    // Anybody in the network can give a server a name. The address is what gets the password.
    PageTitle(stringResource(R.string.start_sign_in), listOf(model.serverName, model.session?.server.orEmpty()).filter { it.isNotEmpty() }.joinToString("\n"))
    model.notice?.let { Notice(it.text, icon = if (it.isLocal) Lucide.WifiOff else Lucide.TriangleAlert) }
    Field(
        model.email,
        stringResource(R.string.start_email),
        Modifier.padding(top = 14.dp).semantics { contentType = LoginName },
        keyboardOptions = typed(KeyboardType.Email, ImeAction.Next),
    )
    PasswordField(
        model.password,
        stringResource(R.string.start_password),
        Modifier.padding(top = 14.dp),
        error = model.signInProblem,
        onSubmit = model::signIn,
    )
    Text(stringResource(R.string.start_passkey_only), TextRole.BodySm, Modifier.padding(top = 16.dp), BaanderTheme.colors.mutedForeground)
}

@Composable
private fun CodePage(model: StartModel) = PageFrame(
    actions = {
        val label = if (model.isSigningIn) R.string.start_signing_in else R.string.start_continue
        PageAction(stringResource(label), model::sendCode, enabled = model.canSendCode)
    },
) {
    PageTitle(stringResource(R.string.start_code_title), stringResource(R.string.start_code_text))
    CodeField(model.code, stringResource(R.string.start_code), error = model.codeProblem, onSubmit = model::sendCode)
}
