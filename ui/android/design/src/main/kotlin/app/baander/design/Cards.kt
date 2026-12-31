package app.baander.design

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.FlingBehavior
import androidx.compose.foundation.gestures.snapping.SnapLayoutInfoProvider
import androidx.compose.foundation.gestures.snapping.SnapPosition
import androidx.compose.foundation.gestures.snapping.snapFlingBehavior
import androidx.compose.foundation.interaction.collectIsFocusedAsState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.LazyGridScope
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.animation.rememberSplineBasedDecay

/** A quiet text under the title of a [Card], on so many [lines] at most. One about something that [isDone] begins with a check mark. */
class CardLine(val text: String, val isDone: Boolean = false, val lines: Int = 1)

/**
 * An album, a film or another item with its artwork. [progress] shows how much of it was seen, from 0 to 1. A title that needs
 * more than its [titleLines] ends in an ellipsis.
 */
@Composable
fun Card(
    title: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    shape: ArtworkShape = ArtworkShape.Square,
    progress: Float? = null,
    menu: (@Composable () -> List<MenuItem>)? = null,
    lines: List<CardLine> = listOfNotNull(subtitle?.let { CardLine(it) }),
    titleLines: Int = 1,
    artwork: @Composable BoxScope.() -> Unit,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val itemMenu = rememberItemMenu(menu)
    Column(
        modifier
            .item(interactions, onClick, itemMenu)
            // The artwork is what a pointer is after, so the card does not change under it.
            .states(interactions, Look.of(colors, rest = colors.card).copy(hover = colors.card), Radius.Lg)
            .clip(RoundedCornerShape(Radius.Lg)),
    ) {
        Box(Modifier.fillMaxWidth().aspectRatio(shape.ratio).background(shape.ground), content = artwork)
        if (progress != null) {
            Box(Modifier.fillMaxWidth().height(3.dp).background(colors.secondary)) {
                Box(Modifier.fillMaxWidth(progress.coerceIn(0f, 1f)).height(3.dp).background(colors.primary))
            }
        }
        CardTexts(shape) {
            Text(title, TextRole.BodySm, color = colors.cardForeground, weight = 500, lines = titleLines)
            val quiet = if (interactions.isFilled()) colors.stateMutedForeground else colors.mutedForeground
            for (line in lines) {
                Row(horizontalArrangement = Arrangement.spacedBy(4.dp), verticalAlignment = Alignment.CenterVertically) {
                    if (line.isDone) Icon(Lucide.Check, size = 14.dp, color = quiet)
                    Text(line.text, TextRole.Caption, color = quiet, lines = line.lines)
                }
            }
            itemMenu?.Show()
        }
    }
}

/** Issues and books have from none to three lines under their title. The room for two is always there, so that the cards of a row end in line. */
@Composable
private fun CardTexts(shape: ArtworkShape, modifier: Modifier = Modifier, texts: @Composable ColumnScope.() -> Unit) {
    val sides = if (shape == ArtworkShape.Poster) 10.dp else 12.dp
    val least = if (shape == ArtworkShape.FrontPage || shape == ArtworkShape.Book) TextRole.BodySm.lineRoom + TextRole.Caption.lineRoom * 2 else 0.dp
    Column(modifier.padding(start = sides, top = 8.dp, end = sides, bottom = sides).heightIn(min = least), content = texts)
}

/** Stands in place of a [Card] that is still loading, in its size. */
@Composable
fun CardSkeleton(modifier: Modifier = Modifier, shape: ArtworkShape = ArtworkShape.Square) {
    Column(modifier.background(BaanderTheme.colors.card, RoundedCornerShape(Radius.Lg)).clip(RoundedCornerShape(Radius.Lg))) {
        Box(Modifier.fillMaxWidth().aspectRatio(shape.ratio).background(BaanderTheme.colors.muted))
        CardTexts(shape, Modifier.clearAndSetSemantics {}) {
            Text("", TextRole.BodySm)
            Text("", TextRole.Caption)
        }
    }
}

/**
 * The artwork at the top of an item's own page. A press opens the item's [menu], and [label] is its name for a screen
 * reader.
 */
@Composable
fun PageArtwork(
    label: String,
    modifier: Modifier = Modifier,
    shape: ArtworkShape = ArtworkShape.Square,
    menu: (@Composable () -> List<MenuItem>)? = null,
    artwork: @Composable BoxScope.() -> Unit,
) {
    val interactions = rememberInteractions()
    val itemMenu = rememberItemMenu(menu)
    val press = if (itemMenu == null) Modifier else Modifier.item(interactions, itemMenu::open, itemMenu).semantics { contentDescription = label }
    Box(modifier.width(if (shape == ArtworkShape.Poster) 112.dp else 128.dp).then(press).states(interactions, Look.of(BaanderTheme.colors), Radius.Lg)) {
        val form = RoundedCornerShape(if (shape == ArtworkShape.Round) 64.dp else Radius.Lg)
        Box(Modifier.fillMaxWidth().aspectRatio(shape.ratio).clip(form).background(shape.ground), content = artwork)
        itemMenu?.Show()
    }
}

/** Stands for an item without a picture: the first letter of its [name], or [text], on a color that is its own in every look. */
@Composable
fun BoxScope.InitialMark(name: String, text: String = initialOf(name)) {
    val colors = remember(name) {
        val hues = Accent.entries - Accent.White
        palette(Mood.Balanced, hues[name.hashCode().mod(hues.size)])
    }
    BoxWithConstraints(Modifier.matchParentSize().background(colors.primary).clearAndSetSemantics {}, contentAlignment = Alignment.Center) {
        Text(text, if (maxWidth < 80.dp) TextRole.Subtitle else TextRole.TitleLg, color = colors.primaryForeground)
    }
}

/** Stands for a book or a podcast without a cover. */
@Composable
fun BoxScope.IconMark(icon: Lucide) = BoxWithConstraints(Modifier.matchParentSize().background(BaanderTheme.colors.muted), Alignment.Center) {
    Icon(icon, size = maxWidth * 0.36f, color = BaanderTheme.colors.mutedForeground, line = 1.5f)
}

/** How wide a card of this shape is in a [Shelf]. */
val ArtworkShape.shelfWidth: Dp
    @Composable get() = when (BaanderTheme.form) {
        Form.Phone -> when (this) {
            ArtworkShape.Square, ArtworkShape.Round, ArtworkShape.FrontPage, ArtworkShape.Book -> 148.dp
            ArtworkShape.Poster -> 116.dp
            ArtworkShape.Wide -> 248.dp
        }
        Form.Tablet -> when (this) {
            ArtworkShape.Square, ArtworkShape.Round, ArtworkShape.FrontPage, ArtworkShape.Book -> 168.dp
            ArtworkShape.Poster -> 132.dp
            ArtworkShape.Wide -> 272.dp
        }
        // Covers and stills in one row of a TV have the same height.
        Form.Tv -> if (this == ArtworkShape.Wide) Tv.TileWidth * ratio else Tv.TileWidth
    }

/** A row of items that scrolls sideways under its title. With [onOpen] the title leads to all of them. */
@Composable
fun Shelf(
    title: String,
    modifier: Modifier = Modifier,
    onOpen: (() -> Unit)? = null,
    state: LazyListState = rememberLazyListState(),
    content: LazyListScope.() -> Unit,
) {
    val isTv = BaanderTheme.form == Form.Tv
    Column(modifier) {
        SectionTitle(title, Modifier.padding(horizontal = BaanderTheme.pageMargin), onOpen)
        LazyRow(
            state = state,
            // A focused tile grows and has its ring outside.
            contentPadding = PaddingValues(horizontal = BaanderTheme.pageMargin, vertical = if (isTv) 12.dp else 0.dp),
            horizontalArrangement = Arrangement.spacedBy(16.dp),
            flingBehavior = rememberShelfFling(state),
            content = content,
        )
    }
}

/** Comes to rest with an item at the margin. */
@Composable
private fun rememberShelfFling(state: LazyListState): FlingBehavior {
    val decay = rememberSplineBasedDecay<Float>()
    return remember(state, decay) { snapFlingBehavior(SnapLayoutInfoProvider(state, SnapPosition.Start), decay, easeOut()) }
}

@Composable
fun SectionTitle(title: String, modifier: Modifier = Modifier, onOpen: (() -> Unit)? = null) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val press = if (onOpen == null) {
        Modifier
    } else {
        Modifier.returnsHere().clickable(interactions, indication = null, role = Role.Button, onClick = onOpen).states(interactions, Look.of(colors))
    }
    Row(
        modifier.defaultMinSize(minHeight = if (BaanderTheme.form == Form.Tv) 40.dp else TouchSize).then(press),
        horizontalArrangement = Arrangement.spacedBy(4.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(title, TextRole.Title, heading = true)
        if (onOpen != null) Icon(Lucide.ChevronRight, size = 18.dp, color = colors.mutedForeground)
    }
}

/** A page of cards, as many in a row as fit at their least width. */
@Composable
fun CardGrid(
    shape: ArtworkShape,
    modifier: Modifier = Modifier,
    state: LazyGridState = rememberLazyGridState(),
    content: LazyGridScope.() -> Unit,
) {
    val leastWidth = when (shape) {
        ArtworkShape.Square, ArtworkShape.Round, ArtworkShape.FrontPage, ArtworkShape.Book -> 156.dp
        ArtworkShape.Poster -> if (BaanderTheme.form == Form.Phone) 108.dp else 132.dp
        ArtworkShape.Wide -> 248.dp
    }
    LazyVerticalGrid(
        GridCells.Adaptive(leastWidth),
        modifier,
        state,
        contentPadding = PaddingValues(start = BaanderTheme.pageMargin, top = 8.dp, end = BaanderTheme.pageMargin, bottom = 32.dp),
        verticalArrangement = Arrangement.spacedBy(16.dp),
        horizontalArrangement = Arrangement.spacedBy(16.dp),
        content = content,
    )
}

/** An item on a TV. The focused one grows and has the ring right around its artwork and text. */
@Composable
fun TvTile(
    title: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    shape: ArtworkShape = ArtworkShape.Square,
    menu: (@Composable () -> List<MenuItem>)? = null,
    artwork: @Composable BoxScope.() -> Unit,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val itemMenu = rememberItemMenu(menu)
    val isFocused by interactions.collectIsFocusedAsState()
    val scale by animateFloatAsState(if (isFocused) Tv.FocusScale else 1f, easeOut(), label = "tile")
    Column(
        modifier
            .width(shape.shelfWidth)
            .item(interactions, onClick, itemMenu)
            .graphicsLayer {
                scaleX = scale
                scaleY = scale
            }
            .states(interactions, Look.of(colors), Radius.Lg, ringOffset = 0.dp),
    ) {
        Box(
            Modifier.fillMaxWidth().aspectRatio(shape.ratio).clip(RoundedCornerShape(Radius.Lg)).background(colors.muted),
            content = artwork,
        )
        Text(title, TextRole.BodySm, Modifier.padding(top = 7.dp), weight = 500, cut = true)
        if (subtitle != null) Text(subtitle, TextRole.Caption, color = colors.mutedForeground, cut = true)
        itemMenu?.Show()
    }
}
