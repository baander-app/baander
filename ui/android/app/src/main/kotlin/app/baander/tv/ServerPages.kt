package app.baander.tv

import android.content.Intent
import android.net.Uri
import android.provider.Settings
import androidx.activity.compose.BackHandler
import androidx.activity.compose.LocalActivity
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import app.baander.PageStack
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.ListRow
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Tv
import app.baander.start.AskForNetwork
import app.baander.start.Logo
import app.baander.start.ServerFinder
import app.baander.start.StartPage
import app.baander.start.nearbyServers

/** The way to a server, at the first start and from the settings. */
@Composable
fun ServerPages(household: HouseholdModel, top: TopPage) {
    val finder = household.finder
    AskForNetwork(finder)
    BackHandler(household.serverPages.size > 1 || household.household?.server?.isNotEmpty() == true, household::leaveServerPage)
    PageStack(household.serverPages, household::leaveServerPage) { page ->
        FocusedPage(page == household.serverPages.lastOrNull(), top, Modifier.fillMaxSize()) {
            when (page) {
                StartPage.FindServer -> Obstacle(stringResource(R.string.start_find_title), stringResource(R.string.start_find_text), hasLogo = true) {
                    Button(stringResource(R.string.start_continue), finder::askForNetwork, Modifier.spot("continue"), ButtonKind.Primary)
                    Button(stringResource(R.string.start_type_address), finder::typeAddress, Modifier.spot("type"))
                }
                StartPage.NetworkBlocked -> NetworkBlocked(onAnotherServer = household::leaveServerPage)
                else -> Servers(finder)
            }
        }
    }
}

/** Says what is in the way and what to do about it. */
@Composable
fun Obstacle(title: String, text: String, hasLogo: Boolean = false, actions: @Composable () -> Unit) = Centered {
    if (hasLogo) Logo()
    Text(title, TextRole.TitleLg, heading = true)
    Text(text, TextRole.Body, Modifier.widthIn(max = 480.dp), BaanderTheme.colors.mutedForeground, align = TextAlign.Center)
    Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) { actions() }
}

@Composable
private fun NetworkBlocked(onAnotherServer: () -> Unit) {
    val activity = LocalActivity.current
    Obstacle(stringResource(R.string.start_blocked_title), stringResource(R.string.start_blocked_text)) {
        Button(stringResource(R.string.start_open_settings), {
            val app = Uri.fromParts("package", activity?.packageName, null)
            activity?.startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, app))
        }, Modifier.spot("settings"), ButtonKind.Primary)
        Button(stringResource(R.string.another_server), onAnotherServer, Modifier.spot("other"))
    }
}

/** The servers of the network at the left, and at the right the keys for an address. */
@Composable
private fun Servers(finder: ServerFinder) {
    val nearby = nearbyServers(finder)
    val state = when {
        finder.isNetworkClosed -> R.string.start_servers_blocked
        nearby.isEmpty() -> R.string.start_servers_looking
        else -> R.string.start_servers_found
    }
    Row(
        Modifier.fillMaxSize().padding(Tv.SafeAreaHorizontal, Tv.SafeAreaVertical),
        Arrangement.spacedBy(48.dp),
        Alignment.CenterVertically,
    ) {
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(4.dp)) {
            Text(stringResource(R.string.start_servers_title), TextRole.Hero, Modifier.padding(bottom = 10.dp), heading = true)
            Text(stringResource(state), TextRole.Body, Modifier.padding(bottom = 20.dp), BaanderTheme.colors.mutedForeground)
            for (server in nearby) {
                ListRow(server.name, { finder.choose(server) }, Modifier.spot("server ${server.url}", Rank.First), subtitle = server.url)
            }
        }
        Column(Modifier.width(420.dp), Arrangement.spacedBy(12.dp)) {
            val label = if (finder.isNetworkClosed) R.string.start_address_only else R.string.start_address
            Text(stringResource(label), TextRole.Subtitle)
            Typed(finder.address.text.toString(), "https://")
            Refusal(finder.problem)
            Keyboard(finder.address, ADDRESS_SIGNS, columns = 9, first = Rank.InOrder)
            val action = if (finder.isConnecting) R.string.start_connecting else R.string.start_connect
            Button(stringResource(action), finder::connect, Modifier.spot("connect", Rank.Last), ButtonKind.Primary)
        }
    }
}
