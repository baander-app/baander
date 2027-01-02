package app.baander.library

import android.app.ActivityManager
import android.content.Context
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
import androidx.compose.ui.node.CompositionLocalConsumerModifierNode
import androidx.compose.ui.node.DrawModifierNode
import androidx.compose.ui.node.LayoutAwareModifierNode
import androidx.compose.ui.node.ModifierNodeElement
import androidx.compose.ui.node.currentValueOf
import androidx.compose.ui.node.invalidateDraw
import androidx.compose.ui.unit.IntSize
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LocalLifecycleOwner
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
import kotlin.math.min
import kotlin.math.roundToInt
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Deferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.Job
import kotlinx.coroutines.async
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.dropWhile
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.transformLatest
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull

/** The bytes that pictures may take: an eighth of what Android gives an app usually. The large heap of this one is for its books. */
val Context.pictureMemory get() = getSystemService(ActivityManager::class.java).memoryClass * 1024 * 1024 / 8

/**
 * The covers, posters and photos of one account. They are in memory only, because the server forbids to store them, and
 * at most [limit] bytes of them. The main thread asks for them.
 */
class Covers(private val core: ClientCore, private val scope: CoroutineScope, limit: Int) {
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
                // The picture of a page that the server has yet to draw, which it says with the time that this takes.
                failure.retryAfterSeconds?.takeIf { failure.status == 503 }?.let {
                    delay(it.seconds.coerceAtMost(LIMIT))
                    continue
                }
                // As the core tells an outage: no answer, or that of a gateway, which gives no reason.
                val isAway = failure.status == null || failure.status in 502..504 && failure.reason == null
                if (!isAway) return null
                awaitServer()
            } catch (_: IOException) {
                return null
            }
        }
    }

    /**
     * Waits until the live connection is there again. It can seem to be there for a while after the server is gone, and it
     * notices nothing of a single request that fails, so the wait has a [LIMIT].
     */
    private suspend fun awaitServer() {
        withTimeoutOrNull(LIMIT) {
            core.watch<Item>("live").failing { Item() }.map { it.text("status") == "current" }.dropWhile { it }.first { it }
        }
    }

    private companion object {
        val LIMIT = 30.seconds
    }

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
 * called [name] that has no picture shows its first letter. One that is shown [whole] leaves free what its form does not fill.
 */
@Composable
fun BoxScope.Cover(address: String, name: String, alignment: Alignment = Alignment.Center, whole: Boolean = false) =
    if (address.isEmpty()) InitialMark(name) else Picture(address, Modifier.matchParentSize(), alignment, whole)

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
private fun Picture(address: String, modifier: Modifier = Modifier.fillMaxSize(), alignment: Alignment = Alignment.Center, whole: Boolean = false) {
    val covers = LocalCovers.current ?: return
    Box(modifier.then(PictureElement(covers, address, alignment, whole)))
}

private data class PictureElement(val covers: Covers, val address: String, val alignment: Alignment, val whole: Boolean) :
    ModifierNodeElement<PictureNode>() {
    override fun create() = PictureNode(covers, address, alignment, whole)
    override fun update(node: PictureNode) = node.show(covers, address, alignment, whole)
}

/** Draws the picture. What it waits for ends when it leaves the screen, and also when nobody sees the app. */
@OptIn(ExperimentalCoroutinesApi::class)
private class PictureNode(private var covers: Covers, private var address: String, private var alignment: Alignment, private var whole: Boolean) :
    Modifier.Node(), DrawModifierNode, LayoutAwareModifierNode, CompositionLocalConsumerModifierNode {
    private var size = IntSize.Zero
    private var picture: ImageBitmap? = null
    private var loading: Job? = null

    override fun onAttach() = load()

    override fun onRemeasured(size: IntSize) {
        if (size == this.size) return
        this.size = size
        load()
    }

    fun show(covers: Covers, address: String, alignment: Alignment, whole: Boolean) {
        val isOther = covers != this.covers || address != this.address
        this.covers = covers
        this.address = address
        this.alignment = alignment
        this.whole = whole
        if (isOther) load()
    }

    private fun load() {
        loading?.cancel()
        picture = null
        if (address.isNotEmpty() && size.width > 0 && size.height > 0) {
            picture = covers.kept(address, size)
            if (picture == null) {
                val isSeen = currentValueOf(LocalLifecycleOwner).lifecycle.currentStateFlow.map { it.isAtLeast(Lifecycle.State.STARTED) }
                loading = coroutineScope.launch {
                    picture = isSeen.distinctUntilChanged().transformLatest { if (it) emit(covers.load(address, size)) }.first()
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
            val scale = if (whole) min(place.width.toFloat() / own.width, place.height.toFloat() / own.height) else scaleOf(own, place)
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
