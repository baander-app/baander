package app.baander.playback.video

import android.content.Context
import android.view.SurfaceHolder
import android.view.SurfaceView
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.layout.layout
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.media3.common.text.Cue
import app.baander.design.BaanderTheme
import app.baander.design.Mood
import app.baander.design.Radius
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole

/**
 * The picture of the film with its subtitles, as large as the space takes it. The rest of the space is black. The page
 * has controls over the lowest part of the space, which is [covered], and texts stand above them.
 */
@Composable
fun FilmPicture(film: Film, modifier: Modifier = Modifier, covered: Dp = 0.dp) {
    val shape by film.shape.collectAsState()
    val isDrawn by film.isDrawn.collectAsState()
    val cues by film.cues.collectAsState()
    BoxWithConstraints(modifier.background(Color.Black).clipToBounds()) {
        val space = IntSize(constraints.maxWidth, constraints.maxHeight)
        val picture = pictureIn(space, shape)
        AndroidView({ FilmSurface(it, film) }, Modifier.placedAt(picture))
        // The surface keeps the last picture of the film before.
        if (!isDrawn) Box(Modifier.fillMaxSize().background(Color.Black))
        for (cue in cues) {
            val bitmap = cue.bitmap ?: continue
            Image(bitmap.asImageBitmap(), null, Modifier.placedAt(boundsOf(cue, picture, space)), contentScale = ContentScale.FillBounds)
        }
        BaanderTheme(mood = Mood.Dark) {
            val belowPicture = with(LocalDensity.current) { (space.height - picture.bottom).toDp() }
            Texts(cues.filter { it.text != null }, picture, covered - belowPicture)
        }
    }
}

/**
 * A surface of its own shows HDR and gets each picture straight from the decoder. Its callbacks come on the main thread,
 * and the player works on another one.
 */
private class FilmSurface(context: Context, private val film: Film) : SurfaceView(context), SurfaceHolder.Callback {
    init {
        holder.addCallback(this)
    }

    override fun surfaceCreated(holder: SurfaceHolder) = film.appears(holder.surface)
    override fun surfaceChanged(holder: SurfaceHolder, format: Int, width: Int, height: Int) {}
    override fun surfaceDestroyed(holder: SurfaceHolder) = film.disappears(holder.surface)
}

private fun Modifier.placedAt(bounds: IntRect) = layout { part, constraints ->
    val placed = part.measure(Constraints.fixed(bounds.width, bounds.height))
    layout(constraints.maxWidth, constraints.maxHeight) { placed.place(bounds.topLeft) }
}

@Composable
private fun Texts(cues: List<Cue>, picture: IntRect, covered: Dp) {
    val height = with(LocalDensity.current) { picture.height.toDp() }
    val role = when {
        height < 320.dp -> TextRole.Body
        height < 480.dp -> TextRole.Subtitle
        else -> TextRole.Title
    }
    val margin = height * EDGE
    val (stacked, others) = cues.partition(::isStacked)
    Box(Modifier.placedAt(picture)) {
        // Media3 numbers them from the lowest one up.
        Column(Modifier.align(Alignment.BottomStart).padding(bottom = maxOf(margin, covered + Space.Sm)), Arrangement.spacedBy(Space.Xs)) {
            stacked.sortedBy { it.line }.forEach { SubtitleText(it, role, Modifier.across(it, margin)) }
        }
        others.forEach { SubtitleText(it, role, Modifier.across(it, margin, picture.height)) }
    }
}

@Composable
private fun SubtitleText(cue: Cue, role: TextRole, modifier: Modifier) = Text(
    text = cue.text.toString(),
    role = role,
    modifier = modifier.background(BaanderTheme.colors.card, RoundedCornerShape(Radius.Sm)).padding(horizontal = Space.Sm, vertical = Space.Xs),
    color = BaanderTheme.colors.cardForeground,
    weight = 500,
    align = when (cue.textAlignment) {
        android.text.Layout.Alignment.ALIGN_NORMAL -> TextAlign.Start
        android.text.Layout.Alignment.ALIGN_OPPOSITE -> TextAlign.End
        else -> TextAlign.Center
    },
)

/** Takes the whole width, with the text where the cue has it; with a [height] that as well. */
private fun Modifier.across(cue: Cue, margin: Dp, height: Int? = null) = layout { part, constraints ->
    val edge = margin.roundToPx()
    val placed = part.measure(Constraints(maxWidth = (constraints.maxWidth - 2 * edge).coerceAtLeast(0)))
    layout(constraints.maxWidth, height ?: placed.height) {
        placed.place(
            startOf(cue.position, cue.positionAnchor, placed.width, constraints.maxWidth, edge),
            if (height == null) 0 else startOf(topOf(cue, placed.height, height), cue.lineAnchor, placed.height, height, edge),
        )
    }
}

/** The free space around the texts, as a part of the picture's height. A TV can hide what is nearer to its edge. */
private const val EDGE = 0.05f
