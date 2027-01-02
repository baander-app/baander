package app.baander.design

import android.view.inspector.WindowInspector
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.interaction.FocusInteraction
import androidx.compose.foundation.interaction.HoverInteraction
import androidx.compose.foundation.interaction.Interaction
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.PressInteraction
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.unit.dp
import kotlin.time.Duration.Companion.minutes
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.flowOf
import org.robolectric.util.ReflectionHelpers
import org.robolectric.util.ReflectionHelpers.ClassParameter

/** The controls of one group, for one screenshot in each look and at each text size. */
enum class Sample(val form: Form, val content: @Composable () -> Unit) {
    Type(Form.Phone, { TypeSample() }),
    TypeOnATablet(Form.Tablet, { TypeSample() }),
    Buttons(Form.Phone, { WithoutAndWithFocus { ButtonSample() } }),
    Fields(Form.Phone, { WithoutAndWithFocus { FieldSample() } }),
    Headers(Form.Phone, { WithoutAndWithFocus { HeaderSample() } }),
    HeadersOnATablet(Form.Tablet, { WithoutAndWithFocus { HeaderSample() } }),
    Navigation(Form.Phone, { WithoutAndWithFocus { NavigationSample() } }),
    Choices(Form.Phone, { WithoutAndWithFocus { ChoiceSample() } }),
    Rows(Form.Phone, { WithoutAndWithFocus { RowSample() } }),
    Cards(Form.Phone, { WithoutAndWithFocus { CardSample() } }),
    Library(Form.Phone, { WithoutAndWithFocus { LibrarySample() } }),
    Player(Form.Phone, { WithoutAndWithFocus { PlayerSample() } }),
    Reading(Form.Phone, { WithoutAndWithFocus { ReadingSample() } }),
    Passages(Form.Phone, { WithoutAndWithFocus { PassageSample() } }),
    Marks(Form.Phone, { WithoutAndWithFocus { MarksSample() } }),
    Bar(Form.Phone, { WithoutAndWithFocus { FloatingBarSample() } }),
    Books(Form.Phone, { WithoutAndWithFocus { BookSample() } }),
    Listening(Form.Phone, { WithoutAndWithFocus { ListeningSample() } }),
    Menu(Form.Phone, { WithoutAndWithFocus { MenuSample() } }),
    Messages(Form.Phone, { WithoutAndWithFocus { MessageSample() } }),
    PressedAndHovered(Form.Phone, { PressedAndHoveredSample() }),
    OnATv(Form.Tv, { WithoutAndWithFocus { TvSample() } }),
}

/** Gives the topmost window the focus, as Android does. Robolectric forgets it when the screen or the text size changes. */
fun ComposeTestRule.focusTopWindow() = runOnIdle {
    val windows = WindowInspector.getGlobalWindowViews()
    for (window in windows) {
        val hasFocus = ClassParameter.from(Boolean::class.javaPrimitiveType, window == windows.last())
        ReflectionHelpers.callInstanceMethod<Unit>(window.viewTreeObserver, "dispatchOnWindowFocusChange", hasFocus)
    }
}

/** Shows controls in one state without a finger, a key or a pointer. */
private class Held(interaction: Interaction) : MutableInteractionSource {
    override val interactions: Flow<Interaction> = flowOf(interaction)
    override suspend fun emit(interaction: Interaction) = Unit
    override fun tryEmit(interaction: Interaction) = true
}

@Composable
fun WhileHeld(interaction: Interaction, content: @Composable () -> Unit) {
    CompositionLocalProvider(LocalInteractions provides { Held(interaction) }, content = content)
}

/** A control that is not available never has the focus. */
@Composable
private fun NotFocused(content: @Composable () -> Unit) {
    CompositionLocalProvider(LocalInteractions provides ::MutableInteractionSource, content = content)
}

@Composable
private fun WithoutAndWithFocus(content: @Composable () -> Unit) {
    Row(Modifier.padding(8.dp), Arrangement.spacedBy(24.dp)) {
        Box(Modifier.width(380.dp)) { content() }
        WhileHeld(FocusInteraction.Focus()) { Box(Modifier.width(380.dp)) { content() } }
    }
}

@Composable
private fun Stack(content: @Composable () -> Unit) {
    Column(verticalArrangement = Arrangement.spacedBy(16.dp)) { content() }
}

/** A sun over the sea in place of artwork. */
@Composable
fun Cover(sky: Color = Color(0xFF1F2A4D)) {
    Canvas(Modifier.fillMaxSize()) {
        drawRect(sky)
        drawCircle(Color(0xFFF57C3A), size.minDimension * 0.28f, center)
        drawRect(Color(0xFF4A3B74), Offset(0f, size.height * 0.6f), Size(size.width, size.height * 0.4f))
    }
}

@Composable
private fun TypeSample() {
    Column(Modifier.width(560.dp).padding(8.dp), Arrangement.spacedBy(8.dp)) {
        for (role in TextRole.entries) Text("${role.name}: Bånder 0123", role)
        for (weight in listOf(400, 500, 600, 700)) Text("Weight $weight", TextRole.Body, weight = weight)
        Text("Low Tide Radio by Nordgående Tog, a title that has no room on one line", TextRole.Body, Modifier.width(320.dp), cut = true)
        Text("Жёлтый Đường Łódź Ærø", TextRole.Body)
        Text("ภูเขาที่นี่ and 夜の海 share a line", TextRole.Title)
        Text("မြန်မာ ၁၂၃", TextRole.Body)
        for (icons in Lucide.entries.chunked(14)) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) { for (icon in icons) Icon(icon) }
        }
    }
}

@Composable
private fun ButtonSample() = Stack {
    FlowRow(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
        Button("Play", {}, kind = ButtonKind.Primary, icon = Lucide.Play)
        Button("Shuffle", {})
        Button("Sign out", {}, kind = ButtonKind.Destructive)
        NotFocused { Button("Not available", {}, enabled = false) }
        Button("Another server", {}, kind = ButtonKind.Link)
    }
    Button("Type an address instead of choosing a server that was found", {}, Modifier.fillMaxWidth(), role = TextRole.Body)
    FlowRow(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
        IconButton(Lucide.Shuffle, "Shuffle", {}, on = false)
        IconButton(Lucide.Shuffle, "Shuffle", {}, on = true)
        IconButton(Lucide.Star, "Favorite", {}, on = true, solid = true)
        IconButton(Lucide.Monitor, "Play on another device", {})
        NotFocused { IconButton(Lucide.SkipForward, "Next", {}, enabled = false) }
        PlayButton(playing = true, {})
        PlayButton(playing = false, {}, large = false)
    }
}

@Composable
private fun FieldSample() = Stack {
    Field(rememberTextFieldState(), "Search", showLabel = false, placeholder = "Search your library", icon = Lucide.Search)
    Field(rememberTextFieldState("harb"), "Search", showLabel = false, icon = Lucide.Search)
    Field(rememberTextFieldState("grethe@baander.app"), "Email")
    PasswordField(rememberTextFieldState("correct horse"), "Password")
    Field(rememberTextFieldState("Show Ghita the new reading room before we go to the harbour"), "Note", showLabel = false, lines = 3)
    CodeField(rememberTextFieldState("4821"), "Code", error = "That code was not accepted. Wait for the next code and try again.")
}

@Composable
private fun HeaderSample() = Stack {
    PageHead("Music") { PersonButton("Grethe", "Settings", {}) }
    BackBar("Settings", {})
    BackBar("The Lamp Keeper and the Harbour Watch", {}) { IconButton(Lucide.Monitor, "Play on another device", {}) }
}

@Composable
private fun NavigationSample() = Stack {
    Tabs(listOf("Home", "Albums", "Artists", "Songs", "Playlists", "Genres"), 1, {})
    BottomWords(listOf("Music", "Movies", "TV", "Radio", "Search"), 0, {})
    Column(Modifier.width(208.dp)) {
        SidebarEntry("Search", {}, icon = Lucide.Search)
        SidebarEntry("Music", {}, level = SidebarLevel.OpenKind)
        SidebarEntry("Home", {}, level = SidebarLevel.Section, isCurrent = true)
        SidebarEntry("Albums", {}, level = SidebarLevel.Section)
        SidebarEntry("Movies", {})
    }
}

@Composable
private fun ChoiceSample() = Stack {
    Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        Switch(false, {}, "Off")
        Switch(true, {}, "On")
    }
    Column {
        SwitchRow("Limit on mobile data", true, {}, subtitle = "720p for video, 160 kbps for music", onOpen = {})
        SwitchRow("Loudness normalization", true, {}, subtitle = "Songs play equally loud")
        SettingRow("Equalizer", {}, subtitle = "On, profile Living room")
        SettingRow("Study", {}, subtitle = "http://192.168.1.20:8080", icon = Lucide.Server)
        SettingRow("Sign out", {}, opens = false)
    }
    Column {
        RadioRow("English subtitles", true, {})
        RadioRow("Danish subtitles", false, {})
        RadioRow("Violet", true, {}, swatch = Accent.Violet.color)
        CheckRow("Living room TV", true, {}, subtitle = "Android TV")
        CheckRow("Study", false, {}, subtitle = "Desktop app")
    }
}

@Composable
private fun RowSample() = Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
    ListRow("Late Bloom", {}, subtitle = "Buster Larsen", time = "3:25") { Cover() }
    ListRow("Glass Harbour", {}, subtitle = "Lily Broberg", time = "4:03", isPlaying = true) { Cover() }
    ListRow("Keeper of the Small Light and Other Lights", {}, subtitle = "Lily Broberg", time = "4:22", isSelected = true) { Cover() }
    ListRow("Mooring Lines", {}, number = "6", time = "4:27")
    ListRow("Salt on the Windowpane", {}, number = "7", time = "3:40", isPlaying = true)
    ListRow("The Lamp Keeper", {}, subtitle = "2019", shape = ArtworkShape.Poster) { Cover() }
    ListRow("5. The Long Mole", {}, subtitle = "50 min", shape = ArtworkShape.Wide) { Cover() }
    val time = "28 Dec 2026, 18:03"
    NotificationRow("Party invitation", "Ghita Nørby invited you to their watch party.", time, isUnread = true, {}, hint = "Parties open in the web app and the desktop app.")
    NotificationRow("Passkey registered", "A new passkey \"Ove Sprogøe’s phone\" was registered on your account.", time, isUnread = false, {})
}

@Composable
private fun CardSample() = Stack {
    Shelf("Recently played", onOpen = {}) {
        item { Card("Low Tide Radio", {}, Modifier.width(ArtworkShape.Square.shelfWidth), "Nordgående Tog") { Cover() } }
        item { Card("Glass Harbour", {}, Modifier.width(ArtworkShape.Square.shelfWidth), "Lily Broberg") { Cover(Color(0xFF1F8A9B)) } }
    }
    Row(horizontalArrangement = Arrangement.spacedBy(16.dp)) {
        Card("The Lamp Keeper", {}, Modifier.width(ArtworkShape.Poster.shelfWidth), "2019", ArtworkShape.Poster) { Cover() }
        Card("Slack Water", {}, Modifier.width(ArtworkShape.Wide.shelfWidth), "1 h 5 min left", ArtworkShape.Wide, 0.4f) { Cover() }
    }
}

/** What the pages of the library add to rows and cards. */
@Composable
private fun LibrarySample() = Stack {
    BackBar(null, {}) { Button("Edit", {}, kind = ButtonKind.Link) }
    Row(horizontalArrangement = Arrangement.spacedBy(16.dp), verticalAlignment = Alignment.Bottom) {
        PageArtwork("Low Tide Radio", menu = { emptyList() }) { Cover() }
        PageArtwork("The Lamp Keeper", shape = ArtworkShape.Poster, menu = { emptyList() }) { Cover() }
        CardSkeleton(Modifier.width(100.dp), ArtworkShape.Poster)
    }
    Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
        ListRow("Lily Broberg", {}, shape = ArtworkShape.Round) { Cover() }
        for (name in listOf("Radio Kysten", "Station Amager", "Nordlys FM")) ListRow(name, {}, subtitle = "Denmark · Jazz", time = "AAC 192 kbps") { InitialMark(name) }
        val reordering = rememberReordering(rememberLazyListState(), first = 0, count = 1, onShift = { _, _ -> }, onDrop = {})
        ListRow("Antenna Hill", {}, subtitle = "Nordgående Tog", end = {
            IconButton(Lucide.X, "Remove Antenna Hill", {})
            DragHandle(reordering, 0, "Move Antenna Hill")
        })
    }
    Dock { BottomWords(listOf("Music", "Movies", "TV", "Radio", "Search"), 1, {}) }
}

@Composable
private fun PlayerSample() = Stack {
    Well(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(start = 16.dp, top = 12.dp, end = 16.dp)) {
            Text("Glass Harbour", TextRole.Subtitle)
            Text("Lily Broberg", TextRole.BodySm, color = BaanderTheme.colors.wellSecondaryText)
            SeekBar(61.seconds, 243.seconds, {})
        }
    }
    Row(horizontalArrangement = Arrangement.spacedBy(4.dp)) {
        SkipButton(15, isBack = true, "Back 15 seconds", {})
        SkipButton(30, isBack = false, "Forward 30 seconds", {})
        SkipButton(30, isBack = false, "Forward 30 seconds", {}, enabled = false)
        IconButton(Lucide.Gauge, "Speed: 1.25×", {}, on = true, value = "1.25×")
        IconButton(Lucide.Gauge, "Speed: 1×", {}, value = "1×")
    }
    // A second surface that asks for the well while the first one is still there.
    BaanderTheme(mood = Mood.Dark) {
        Well(Modifier.fillMaxWidth()) { SeekBar(64.minutes, 112.minutes, {}, Modifier.padding(horizontal = 14.dp), loaded = 90.minutes) }
    }
}

/** A bar over an edge of a low window, and a name in it that has no room. */
@Composable
private fun LowBar(isAtTop: Boolean) = InLowBar(isAtTop) {
    Row(Modifier.fillMaxWidth().heightIn(min = LowBarHeight).background(BaanderTheme.colors.card), verticalAlignment = Alignment.CenterVertically) {
        if (isAtTop) {
            IconButton(Lucide.ChevronLeft, "Back", {})
            WordButton("Pages", "Pages and bookmarks", {}, on = true)
            WordButton("View", "View", {})
        } else {
            BarButton("Back to What the Ferryman Said about the Lamp,", {}, Modifier.weight(1f), end = " 38 %")
            BarButton("Next book", {}, name = "Winter Ferries")
            StepSlider(rememberStepChoice(12, 64, {}), "Page", "Page 12 of 64", Modifier.weight(1f))
        }
    }
}

/** Issues of magazines, and the controls over their pages. */
@Composable
private fun PassageSample() = Stack {
    Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
        val passage = listOf(
            PassagePiece("…after a winter of repairs. The old ", isMatch = false),
            PassagePiece("harbour", isMatch = true),
            PassagePiece(" library <b>opens</b> its reading room again…", isMatch = false),
        )
        PassageRow("Page 3", passage, {})
        PassageRow("Page 12", passage, {}, isSelected = true)
        PassageRow("Page 100", passage, {}, isWide = true)
        PassageRow("Page 9", emptyList(), {}, beside = { SmallPage(210f / 297, Modifier.width(32.dp)) {} })
    }
}

@Composable
private fun ReadingSample() = Stack {
    Row(horizontalArrangement = Arrangement.spacedBy(16.dp)) {
        val width = Modifier.width(ArtworkShape.FrontPage.shelfWidth)
        val lines = listOf(CardLine("No. 53"), CardLine("Page 12 of 64"))
        Card("17 June 2026", {}, width, shape = ArtworkShape.FrontPage, lines = lines, titleLines = Int.MAX_VALUE) { FrontPage() }
        Card("Garden Almanac and Other Works", {}, width, shape = ArtworkShape.FrontPage, lines = listOf(CardLine("Read", isDone = true))) { FrontPage() }
    }
    Row(horizontalArrangement = Arrangement.spacedBy(16.dp), verticalAlignment = Alignment.Bottom) {
        PageArtwork("Harbour Weekly", shape = ArtworkShape.FrontPage, menu = { emptyList() }) { FrontPage() }
        CardSkeleton(Modifier.width(ArtworkShape.FrontPage.shelfWidth), ArtworkShape.FrontPage)
    }
    Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        ToggleButton("Move pairs", false, {})
        ToggleButton("Fit width", true, {})
    }
    StepSlider(rememberStepChoice(12, 64, {}), "Page", "Page 12 of 64")
    for (isAtTop in listOf(true, false)) LowBar(isAtTop)
    for (paper in listOf(Color.White, Color.Black)) OnPaper {
        Row(Modifier.background(paper).padding(8.dp), Arrangement.spacedBy(16.dp)) {
            QuietButton(Lucide.ChevronLeft, "Previous page", {}, isAsked = true)
            NotFocused { QuietButton(Lucide.ChevronRight, "Next page", {}, isAsked = true, enabled = false) }
            RibbonButton("Bookmark page 13", isSet = false, isNear = true, {})
            val colors = BaanderTheme.colors
            val ribbon = Modifier.drawBehind { drawRibbon(Offset(14.dp.toPx(), 0f), colors.primary, colors.background, colors.primaryForeground) }
            RibbonButton("Edit the note of page 14", isSet = true, isNear = false, {}, ribbon)
        }
    }
}

/** What an open issue adds: its pages as small pictures, and bookmarks with their notes. */
@Composable
private fun MarksSample() = Stack {
    Row(horizontalArrangement = Arrangement.spacedBy(4.dp)) {
        val width = Modifier.width(128.dp)
        PageTile("9", "Page 9, bookmarked", 0.7f, {}, width, isMarked = true) { FrontPage() }
        PageTile("12", "Page 12", 0.7f, {}, width, isSelected = true) { FrontPage() }
    }
    val note = "Show Ghita the new reading room before we go to the harbour in the spring"
    val menu = @Composable { emptyList<MenuItem>() }
    PassageRow("Page 9", emptyList(), {}, menu = menu)
    PassageRow("Page 48", listOf(PassagePiece(note, isMatch = false)), {}, lines = 2, menu = menu)
    ListRow("Harbour Weekly, 24 December 2026", {}, subtitle = "Page 48", note = note, menu = menu, shape = ArtworkShape.FrontPage, wraps = true) { FrontPage() }
    val passage = "The harbour library opens its reading room again after a winter of repairs and volunteers carried every shelf back"
    val pink = ReaderMarks.Light.pink
    PassageRow("Page 48", listOf(PassagePiece(passage, isMatch = false)), {}, lines = 2, swatch = pink, note = note, menu = menu)
    ListRow("Garden Almanac", {}, subtitle = "Page 48", swatch = pink, passage = passage, note = note, menu = menu, shape = ArtworkShape.FrontPage) { FrontPage() }
}

/** The bar over words that somebody has selected, and over a highlight. */
@Composable
private fun FloatingBarSample() = Stack {
    val colors = with(ReaderMarks.Light) { mapOf("Yellow" to yellow, "Green" to green, "Blue" to blue, "Pink" to pink) }
    for (problem in listOf("", "A highlight has at most 4,000 characters. Select less.")) {
        FloatingBar(problem = problem) {
            IconButton(Lucide.Copy, "Copy", {})
            for ((name, color) in colors) {
                val isChosen = problem.isEmpty() && name == "Green"
                val button = @Composable { ColorButton(color, "$name highlight", isChosen, {}, enabled = problem.isEmpty()) }
                if (problem.isEmpty()) button() else NotFocused(button)
            }
            if (problem.isEmpty()) {
                IconButton(Lucide.Pencil, "Edit the note", {})
                IconButton(Lucide.Trash2, "Remove", {})
            } else {
                NotFocused { IconButton(Lucide.Pencil, "Note", {}, enabled = false) }
            }
        }
    }
    FloatingBar(hasWords = true) {
        WordButton("Copy", "Copy", {})
        ColorButton(colors.getValue("Green"), "Green highlight", true, {})
        WordButton("Note", "Edit the note", {})
    }
}

/** What an open book adds: tabs in more than one row, chapters, a place without a number, the slider over all of it, and a note. */
@Composable
private fun BookSample() = Stack {
    Box(Modifier.width(240.dp)) { Tabs(listOf("Contents", "Bookmarks", "Search"), 0, {}) }
    Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
        NotFocused { ListRow("Part One", {}, wraps = true, enabled = false) }
        ListRow("What the Ferryman Said about the Lamp on the Outer Mole", {}, Modifier.padding(start = 16.dp), time = "38 %", isSelected = true, wraps = true)
        PassageRow("The Road North, 38 %", listOf(PassagePiece("…the lamp had burned all night", isMatch = false)), {}, role = TextRole.BodySm)
    }
    ShareSlider(rememberShareChoice(0.38f, {}, {}), "Place", "The Road North, 38 %", "")
    EvenColumns {
        OptionButton("Narrow", false, {})
        OptionButton("Normal", true, {})
        OptionButton("Wide", false, {})
    }
    EvenColumns {
        OptionButton("Warm", false, {}, swatch = ReaderPaper.Warm)
        OptionButton("Inverted, photos too", true, {}, swatch = Color.Black)
    }
    FloatingCard("Note 1", { Button("Go to the note", {}) }) {
        SetText(
            listOf(
                SetPiece("Printed in "), SetPiece("The Harbour Almanac", isItalic = true), SetPiece(" of the 4"), SetPiece("th", isRaised = true),
                SetPiece(" of March, "), SetPiece("not", isBold = true), SetPiece(" <b>April</b>."),
            ),
            TextRole.Body,
        )
    }
}

/** What the pages of audiobooks and podcasts add: covers of another form, episodes with a Play button, and notes with links. */
@Composable
private fun ListeningSample() = Stack {
    BackBar({}) {
        Text("Ropes", TextRole.Subtitle, Modifier.weight(1f))
        Button("Details", {})
    }
    Row(horizontalArrangement = Arrangement.spacedBy(16.dp)) {
        val width = Modifier.width(ArtworkShape.Book.shelfWidth)
        Card("The Lamp on Hollow Point", {}, width, shape = ArtworkShape.Book, lines = listOf(CardLine("Ellen Winther"), CardLine("8 h 38 min left"))) {
            Box(Modifier.align(Alignment.Center).fillMaxHeight().aspectRatio(0.65f)) { Cover() }
        }
        Card("Tide Tables for Beginners", {}, width, shape = ArtworkShape.Book, lines = listOf(CardLine("Finished", isDone = true))) { IconMark(Lucide.BookHeadphones) }
    }
    Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
        val play = @Composable { IconButton(Lucide.Play, "Play", {}, solid = true) }
        val length = @Composable { Text("18 min", TextRole.BodySm, color = BaanderTheme.colors.mutedForeground) }
        ListRow("The winter that the bay froze", {}, subtitle = "28 Dec 2026 · Episode 7", start = { play() }, end = { length() })
        ListRow(
            "The winter that the bay froze", {}, subtitle = "Atlas of Small Inventions", subtitleEnd = " · 28 Dec 2026", isPlaying = true,
            shape = ArtworkShape.Book, start = { play() }, end = { length() },
        ) { IconMark(Lucide.Podcast) }
    }
    val notes = listOf(LinkPiece("Pictures and a <b>map</b>: "), LinkPiece("https://harbour-talk.baander.app/ropes", "https://harbour-talk.baander.app/ropes"), LinkPiece(" and more."))
    LinkedText(notes, TextRole.Body, {})
}

/** A page that is not as high as its place. */
@Composable
private fun BoxScope.FrontPage() = Box(Modifier.align(Alignment.Center).fillMaxWidth().aspectRatio(0.72f)) { Cover() }

@Composable
private fun MenuSample() {
    MenuSurface(
        listOf(
            MenuItem("Play next", Lucide.Play) {},
            MenuItem("Add to queue", Lucide.Plus) {},
            MenuItem("Add to playlist…") {},
            MenuItem("Remove from this playlist", isDestructive = true) {},
            MenuItem("Go to artist") {},
        ),
        Modifier.padding(28.dp),
    ) {}
}

@Composable
private fun MessageSample() = Stack {
    Notice("Music plays as the original over mobile data. Your server does not convert music.", action = "OK")
    Notice("The server cannot be reached.", isError = true, action = "Try again")
    Skeleton()
    EmptyState("You have no favorites yet.", action = "Browse albums")
    ErrorState("The server cannot be reached.", "Try again", {}, Modifier.fillMaxWidth(), "Another server")
}

@Composable
private fun PressedAndHoveredSample() {
    Row(Modifier.padding(8.dp), Arrangement.spacedBy(24.dp)) {
        for (interaction in listOf(PressInteraction.Press(Offset.Zero), HoverInteraction.Enter())) {
            WhileHeld(interaction) {
                Column(Modifier.width(380.dp), Arrangement.spacedBy(12.dp)) {
                    FlowRow(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                        for (kind in ButtonKind.entries) Button(kind.name, {}, kind = kind)
                        IconButton(Lucide.Shuffle, "Shuffle", {}, on = false)
                        IconButton(Lucide.Shuffle, "Shuffle", {}, on = true)
                        PlayButton(playing = true, {})
                    }
                    Tabs(listOf("Home", "Albums"), 0, {})
                    SidebarEntry("Movies", {})
                    ListRow("Late Bloom", {}, subtitle = "Buster Larsen", time = "3:25")
                    ListRow("Glass Harbour", {}, subtitle = "Lily Broberg", time = "4:03", isPlaying = true)
                    RadioRow("English subtitles", true, {})
                    Card("Low Tide Radio", {}, Modifier.width(148.dp), "Nordgående Tog") { Cover() }
                }
            }
        }
    }
}

@Composable
private fun TvSample() = Stack {
    Row(horizontalArrangement = Arrangement.spacedBy(24.dp)) {
        TvRail(listOf("Music", "Movies", "TV"), 0, {})
        Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
            Button("Resume", {}, kind = ButtonKind.Primary, icon = Lucide.Play)
            Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                IconButton(Lucide.SkipBack, "Previous", {})
                IconButton(Lucide.Shuffle, "Shuffle", {}, on = true)
            }
        }
    }
    Field(rememberTextFieldState("harb"), "Search", showLabel = false, icon = Lucide.Search)
    Row(Modifier.padding(8.dp), Arrangement.spacedBy(16.dp), Alignment.Top) {
        TvTile("Glass Harbour", {}, subtitle = "Lily Broberg") { Cover(Color(0xFF1F8A9B)) }
        TvTile("Harbour Watch", {}, subtitle = "Episode 4: Slack Water", shape = ArtworkShape.Wide) { Cover() }
    }
    Row(Modifier.width(340.dp).padding(8.dp), Arrangement.spacedBy(8.dp)) {
        for (sign in "ab") Key("$sign", {})
        Key("Delete", {}, Modifier.weight(1f))
    }
    Row(Modifier.padding(8.dp), Arrangement.spacedBy(16.dp), Alignment.Top) {
        PersonTile("Grethe", {}, note = "PIN", icon = Lucide.Lock)
        PersonTile("Jonas", {}, note = "Watches", icon = Lucide.Check, isChosen = true)
    }
    StationTile("Radio Kysten", {}, Modifier.padding(8.dp), "Denmark · Jazz")
    ListRow("Your PIN", {}, Modifier.width(340.dp), end = { Text("Off", TextRole.Body) })
    CodeText("HRBR-4821")
}
