package app.baander.library

import android.graphics.ImageDecoder
import android.util.LruCache
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.BiasAlignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.FilterQuality
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.graphics.drawscope.ContentDrawScope
import androidx.compose.ui.graphics.drawscope.clipRect
import androidx.compose.ui.node.DrawModifierNode
import androidx.compose.ui.node.LayoutAwareModifierNode
import androidx.compose.ui.node.ModifierNodeElement
import androidx.compose.ui.node.invalidateDraw
import androidx.compose.ui.unit.IntSize
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.failing
import app.baander.core.parametersOf
import app.baander.core.watch
import app.baander.design.InitialMark
import java.io.IOException
import java.nio.ByteBuffer
import kotlin.math.max
import kotlin.math.roundToInt
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Deferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.async
import kotlinx.coroutines.flow.dropWhile
import kotlinx.coroutines.flow.firstOrNull
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/**
 * The covers, posters and photos of one account. They are in memory only, because the server forbids to store them, and
 * at most [limit] bytes of them. The main thread asks for them.
 */
class Covers(private val core: ClientCore, private val scope: CoroutineScope, limit: Int = (Runtime.getRuntime().maxMemory() / 8).toInt()) {
    private data class Key(val address: String, val size: IntSize)

    private class Request(val picture: Deferred<ImageBitmap?>) {
        var waiting = 0
    }

    private val pictures = object : LruCache<Key, ImageBitmap>(limit) {
        override fun sizeOf(key: Key, value: ImageBitmap) = value.asAndroidBitmap().allocationByteCount
    }
    private val requests = mutableMapOf<Key, Request>()

    /** The bytes that the pictures take. */
    val kept get() = pictures.size()

    /** How many pictures somebody waits for. */
    val awaited get() = requests.size

    fun kept(address: String, size: IntSize): ImageBitmap? = pictures[Key(address, size)]

    /**
     * Reads the picture as large as it is shown. Several who want the same one wait for one request, which ends with the
     * last of them: the core signs one request after the other, and a cover that has left the screen would delay the others.
     */
    suspend fun load(address: String, size: IntSize): ImageBitmap? {
        val key = Key(address, size)
        val request = requests.getOrPut(key) { Request(scope.async { read(key) }) }
        request.waiting++
        try {
            return request.picture.await()
        } finally {
            if (--request.waiting == 0) {
                request.picture.cancel()
                requests.remove(key, request)
            }
        }
    }

    private suspend fun read(key: Key): ImageBitmap? {
        while (true) {
            try {
                val bytes = core.take("library.image", parametersOf("address" to key.address, "pixels" to key.size.width))
                return withContext(Dispatchers.Default) { decode(bytes, key.size) }.also { pictures.put(key, it) }
            } catch (failure: ClientFailure) {
                val hasAnswered = failure.status != null
                if (hasAnswered || !awaitServer()) return null
            } catch (_: IOException) {
                return null
            }
        }
    }

    /**
     * Waits until the live connection is there again. It can seem to be there for a while after the server is gone. False
     * when the core does not tell.
     */
    private suspend fun awaitServer(): Boolean =
        core.watch<Item>("live").failing { Item() }.map { it.text("status") == "current" }.dropWhile { it }.firstOrNull { it } == true

    private fun decode(bytes: ByteArray, shown: IntSize): ImageBitmap =
        ImageDecoder.decodeBitmap(ImageDecoder.createSource(ByteBuffer.wrap(bytes))) { decoder, picture, _ ->
            val scale = scaleOf(IntSize(picture.size.width, picture.size.height), shown)
            if (scale < 1) decoder.setTargetSize((picture.size.width * scale).roundToInt(), (picture.size.height * scale).roundToInt())
        }.asImageBitmap()
}

/** Null where nobody is signed in. */
val LocalCovers = staticCompositionLocalOf<Covers?> { null }

/**
 * A picture of the server over the whole place that it is in. Until it is there the place shows its own surface. An item
 * called [name] that has no picture shows its first letter.
 */
@Composable
fun BoxScope.Cover(address: String, name: String, alignment: Alignment = Alignment.Center) =
    if (address.isEmpty()) InitialMark(name) else Picture(address, Modifier.matchParentSize(), alignment)

/** The part of a poster that a wide card shows: there the faces are. */
val UpperPart: Alignment = BiasAlignment(0f, -0.56f)

/** The covers of a playlist: one, or four in a square. */
@Composable
fun BoxScope.Mosaic(addresses: List<String>, name: String) {
    if (addresses.size < 4) return Cover(addresses.firstOrNull().orEmpty(), name)
    Column(Modifier.matchParentSize()) {
        for (pair in addresses.take(4).chunked(2)) {
            Row(Modifier.weight(1f)) { for (address in pair) Picture(address, Modifier.weight(1f).fillMaxHeight()) }
        }
    }
}

@Composable
private fun Picture(address: String, modifier: Modifier = Modifier.fillMaxSize(), alignment: Alignment = Alignment.Center) {
    val covers = LocalCovers.current ?: return
    Box(modifier.then(PictureElement(covers, address, alignment)))
}

private data class PictureElement(val covers: Covers, val address: String, val alignment: Alignment) : ModifierNodeElement<PictureNode>() {
    override fun create() = PictureNode(covers, address, alignment)
    override fun update(node: PictureNode) = node.show(covers, address, alignment)
}

/** Draws the picture. What it waits for ends when it leaves the screen. */
private class PictureNode(private var covers: Covers, private var address: String, private var alignment: Alignment) :
    Modifier.Node(), DrawModifierNode, LayoutAwareModifierNode {
    private var size = IntSize.Zero
    private var picture: ImageBitmap? = null
    private var loading: Job? = null

    override fun onAttach() = load()

    override fun onRemeasured(size: IntSize) {
        if (size == this.size) return
        this.size = size
        load()
    }

    fun show(covers: Covers, address: String, alignment: Alignment) {
        val isOther = covers != this.covers || address != this.address
        this.covers = covers
        this.address = address
        this.alignment = alignment
        if (isOther) load()
    }

    private fun load() {
        loading?.cancel()
        picture = null
        if (address.isNotEmpty() && size.width > 0 && size.height > 0) {
            picture = covers.kept(address, size)
            if (picture == null) {
                loading = coroutineScope.launch {
                    picture = covers.load(address, size)
                    invalidateDraw()
                }
            }
        }
        invalidateDraw()
    }

    override fun ContentDrawScope.draw() {
        val picture = picture
        if (picture != null) {
            val place = IntSize(size.width.roundToInt(), size.height.roundToInt())
            val own = IntSize(picture.width, picture.height)
            val scale = scaleOf(own, place)
            val drawn = IntSize((own.width * scale).roundToInt(), (own.height * scale).roundToInt())
            clipRect {
                drawImage(
                    picture,
                    dstOffset = alignment.align(drawn, place, layoutDirection),
                    dstSize = drawn,
                    filterQuality = FilterQuality.Medium,
                )
            }
        }
        drawContent()
    }
}

/** Makes [picture] so large that it covers [place]. */
private fun scaleOf(picture: IntSize, place: IntSize): Float =
    max(place.width.toFloat() / picture.width, place.height.toFloat() / picture.height)
