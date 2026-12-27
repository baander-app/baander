package app.baander.tv

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.clearText
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import app.baander.PageStack
import app.baander.R
import app.baander.core.WhileSeen
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.CodeText
import app.baander.design.Lucide
import app.baander.design.MenuItem
import app.baander.design.PersonTile
import app.baander.design.Question
import app.baander.design.Radius
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Tv
import kotlinx.coroutines.delay

/** Who uses the TV, and how somebody comes to be among them. These pages have the whole screen. */
@Composable
fun HouseholdPages(household: HouseholdModel, top: TopPage) {
    BackHandler(household.canGoBack, household::back)
    PageStack(household.pages, household::back) { page ->
        FocusedPage(page == household.pages.lastOrNull(), top, Modifier.fillMaxSize()) { focus ->
            when (page) {
                HouseholdPage.Who -> PickerPage(household, focus)
                HouseholdPage.Together -> TogetherPage(household)
                is HouseholdPage.Code -> CodePage(household, page)
                is HouseholdPage.Pin -> MemberPinPage(household, page)
            }
        }
    }
}

/** What stands in the middle of the screen, inside the margins that every TV shows. */
@Composable
fun Centered(content: @Composable ColumnScope.() -> Unit) = Box(Modifier.fillMaxSize(), Alignment.Center) {
    Column(
        Modifier.verticalScroll(rememberScrollState()).padding(Tv.SafeAreaHorizontal, Tv.SafeAreaVertical),
        Arrangement.spacedBy(28.dp),
        Alignment.CenterHorizontally,
        content = content,
    )
}

/** Why something has not happened. A screen reader says it when it appears. */
@Composable
fun Refusal(text: String?, modifier: Modifier = Modifier) {
    if (!text.isNullOrEmpty()) {
        Text(text, TextRole.Body, modifier.semantics { liveRegion = LiveRegionMode.Polite }, BaanderTheme.colors.destructive)
    }
}

@Composable
private fun Members(household: HouseholdModel, content: @Composable (Member) -> Unit) {
    // A focused tile has its ring outside.
    Row(Modifier.horizontalScroll(rememberScrollState()).padding(6.dp), Arrangement.spacedBy(20.dp)) {
        for (member in household.household?.members.orEmpty()) content(member)
    }
}

@Composable
private fun PickerPage(household: HouseholdModel, focus: PageFocus) {
    val members = household.household?.members.orEmpty()
    var leaving by remember { mutableStateOf<Member?>(null) }
    // The core can tell of the sign-in before it has the member in its list.
    val hasArrived = members.any { it.id == household.arrived }
    LaunchedEffect(hasArrived) { if (hasArrived) household.welcome()?.let(focus::want) }
    Centered {
        Text(stringResource(R.string.tv_who_title), TextRole.Hero, heading = true)
        if (members.isEmpty()) {
            Text(stringResource(R.string.tv_who_nobody), TextRole.Body, color = BaanderTheme.colors.mutedForeground)
        } else {
            Members(household) { member ->
                val approves = member.asks == "approval"
                val signOut = MenuItem(stringResource(R.string.sign_out)) { leaving = member }
                PersonTile(
                    member.name,
                    { household.choose(member) },
                    Modifier.spot(member.id, if (member.active) Rank.First else Rank.InOrder),
                    note = when {
                        approves -> stringResource(R.string.tv_who_approve)
                        member.hasPin -> stringResource(R.string.tv_who_pin)
                        else -> null
                    },
                    icon = if (member.hasPin && !approves) Lucide.Lock else null,
                    menu = { listOf(signOut) },
                )
            }
        }
        Refusal(household.problem)
        if (household.isBusy) OneMoment()
        Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            if (household.together.members.isNotEmpty()) {
                Button(stringResource(R.string.tv_together_end), household::endTogether, Modifier.spot("together", Rank.Last))
            } else if (members.size > 1) {
                Button(stringResource(R.string.tv_together), household::chooseSeveral, Modifier.spot("together", Rank.Last))
            }
            val add = Modifier.spot("add", Rank.Last)
            Button(stringResource(R.string.tv_who_add), household::addMember, add, if (members.isEmpty()) ButtonKind.Primary else ButtonKind.Secondary)
            if (members.isEmpty()) Button(stringResource(R.string.another_server), household::chooseServer, Modifier.spot("server", Rank.Last))
        }
    }
    leaving?.let { member -> SignOutQuestion(member, household) { leaving = null } }
}

/** The change from one member to the next waits for the server, which may be away. */
@Composable
private fun OneMoment() {
    var isLong by remember { mutableStateOf(false) }
    LaunchedEffect(Unit) {
        delay(600)
        isLong = true
    }
    if (isLong) Text(stringResource(R.string.tv_who_wait), TextRole.Body, color = BaanderTheme.colors.mutedForeground)
}

@Composable
fun SignOutQuestion(member: Member, household: HouseholdModel, onDone: () -> Unit) = Question(
    stringResource(R.string.tv_sign_out_title, member.name),
    stringResource(R.string.tv_sign_out_text, member.name),
    accept = stringResource(R.string.sign_out),
    onAccept = {
        onDone()
        household.signOut(member.id)
    },
    decline = stringResource(R.string.not_now),
    onDecline = onDone,
)

@Composable
private fun TogetherPage(household: HouseholdModel) {
    val chosen = household.chosen
    Centered {
        Text(stringResource(R.string.tv_together_title), TextRole.Hero, heading = true)
        Members(household) { member ->
            val approves = member.asks == "approval"
            PersonTile(
                member.name,
                { household.toggle(member) },
                Modifier.spot(member.id),
                note = when {
                    approves -> stringResource(R.string.tv_who_approve)
                    member.id in chosen -> stringResource(R.string.tv_together_chosen)
                    member.asks == "pin" -> stringResource(R.string.tv_who_pin)
                    else -> null
                },
                icon = if (approves) null else if (member.id in chosen) Lucide.Check else if (member.asks == "pin") Lucide.Lock else null,
                isChosen = member.id in chosen,
            )
        }
        val first = household.household?.member(chosen.firstOrNull())
        val hint = if (chosen.size < 2 || first == null) stringResource(R.string.tv_together_hint) else stringResource(R.string.tv_together_first, first.name)
        Text(hint, TextRole.Body, color = BaanderTheme.colors.mutedForeground)
        Refusal(household.problem)
        if (household.isBusy) OneMoment()
        Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            Button(stringResource(R.string.tv_cancel), household::back, Modifier.spot("cancel", Rank.Last))
            val start = Modifier.spot("start", Rank.Last)
            Button(stringResource(R.string.tv_together_start), household::startTogether, start, ButtonKind.Primary, enabled = chosen.size > 1)
        }
    }
}

/** The code that somebody approves on a phone where they are signed in. */
@Composable
private fun CodePage(household: HouseholdModel, page: HouseholdPage.Code) {
    WhileSeen(page) { household.signIn(page) }
    val pairing = household.pairing
    val name = household.household?.member(page.member)?.name.orEmpty()
    val code = pairing.code.takeIf { pairing.state == "waiting" || pairing.state == "completed" }
    val title = when (pairing.state) {
        "unreachable" -> R.string.tv_code_unreachable
        "otherAccount" -> R.string.tv_code_other
        "failed" -> R.string.tv_code_failed
        else -> R.string.tv_code_title
    }
    val text = when {
        pairing.state == "unreachable" -> stringResource(R.string.tv_code_unreachable_text)
        pairing.state == "otherAccount" -> stringResource(R.string.tv_code_other_text, pairing.otherAccount, name)
        pairing.state == "failed" -> pairing.error
        code == null -> stringResource(R.string.tv_code_requesting)
        name.isEmpty() -> stringResource(R.string.tv_code_text, code.address.substringAfter("://"))
        else -> stringResource(R.string.tv_code_text_member, code.address.substringAfter("://"), name)
    }
    Box(Modifier.fillMaxSize().padding(Tv.SafeAreaHorizontal, Tv.SafeAreaVertical), Alignment.Center) {
        Row(horizontalArrangement = Arrangement.spacedBy(60.dp), verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.widthIn(max = 380.dp).verticalScroll(rememberScrollState())) {
                Text(stringResource(title), TextRole.Hero, Modifier.padding(bottom = 10.dp), heading = true)
                Text(text, TextRole.Body, color = if (pairing.state == "failed") BaanderTheme.colors.destructive else BaanderTheme.colors.foreground)
                for (notice in listOf(pairing.notice, household.serverNotice).filter { it.isNotEmpty() }) {
                    Text(notice, TextRole.BodySm, Modifier.padding(top = 10.dp), BaanderTheme.colors.mutedForeground)
                }
                if (code != null) CodeText(code.userCode, Modifier.padding(top = 18.dp))
                Row(Modifier.padding(start = 4.dp, top = 18.dp, bottom = 4.dp), Arrangement.spacedBy(12.dp)) { CodeActions(household, pairing) }
            }
            if (code != null) Qr(code.qr)
        }
    }
}

@Composable
private fun CodeActions(household: HouseholdModel, pairing: Pairing) {
    when (pairing.state) {
        "unreachable", "failed" ->
            Button(stringResource(R.string.try_again), household::signInAgain, Modifier.spot("again", Rank.First), ButtonKind.Primary)
        "otherAccount" -> {
            val add = stringResource(R.string.tv_code_other_add, pairing.otherAccount)
            Button(add, household::addThatAccount, Modifier.spot("add", Rank.First), ButtonKind.Primary)
        }
    }
    Button(stringResource(R.string.tv_cancel), household::back, Modifier.spot("cancel"))
}

/** Its colors are those that every camera reads, in every look. */
@Composable
private fun Qr(rows: List<List<Boolean>>) {
    if (rows.isEmpty()) return
    val name = stringResource(R.string.tv_code_qr)
    Box(Modifier.background(Color.White, RoundedCornerShape(Radius.Lg)).padding(8.dp).semantics { contentDescription = name }) {
        Canvas(Modifier.size(230.dp)) {
            val module = size.width / rows.size
            for ((y, row) in rows.withIndex()) {
                for ((x, isDark) in row.withIndex()) {
                    // A hair larger, so that no line of the ground shows between two.
                    if (isDark) drawRect(Color.Black, Offset(x * module, y * module), Size(module + 0.5f, module + 0.5f))
                }
            }
        }
    }
}

@Composable
private fun MemberPinPage(household: HouseholdModel, page: HouseholdPage.Pin) {
    val member = household.household?.member(page.member) ?: return
    val isLocked = member.lockedForSeconds > 0
    var wasLocked by remember { mutableStateOf(false) }
    LaunchedEffect(isLocked) {
        if (wasLocked && !isLocked) household.forgetProblem()
        wasLocked = isLocked
    }
    Centered {
        PinPad(stringResource(R.string.tv_pin_title, member.name), household.problem, household.isBusy, { household.enterPin(page, it) }) {
            Button(stringResource(R.string.tv_pin_forgotten), { household.forgetPin(member.id) }, Modifier.spot("forgotten", Rank.Last), ButtonKind.Link)
        }
    }
}

/** Takes a PIN from the arrows and OK, or from the digits of a remote. What is typed goes with each refusal. */
@Composable
fun ColumnScope.PinPad(title: String, problem: String?, isBusy: Boolean, onEnter: (String) -> Unit, otherAction: @Composable () -> Unit = {}) {
    // Nothing keeps it, not even Android for the time after the app was ended.
    val pin = remember { TextFieldState() }
    LaunchedEffect(title, problem) { pin.clearText() }
    val typed = pin.text.length
    Text(title, TextRole.TitleLg, heading = true, align = TextAlign.Center)
    val spoken = stringResource(R.string.tv_pin_typed, typed)
    Text(
        if (typed == 0) stringResource(R.string.tv_pin_hint) else "●".repeat(typed),
        TextRole.Body,
        Modifier.semantics { contentDescription = spoken },
        if (typed == 0) BaanderTheme.colors.mutedForeground else BaanderTheme.colors.foreground,
    )
    // The keys stay in their place when something is refused.
    Box(Modifier.heightIn(min = 24.dp)) { Refusal(problem) }
    Column(Modifier.width(200.dp), Arrangement.spacedBy(12.dp), Alignment.CenterHorizontally) {
        Keyboard(pin, DIGITS, columns = 3, most = 12)
        val enter = Modifier.spot("enter", Rank.Last)
        Button(stringResource(R.string.tv_pin_enter), { if (typed > 0 && !isBusy) onEnter(pin.text.toString()) }, enter, ButtonKind.Primary)
        otherAction()
    }
}
