package app.baander.playback.service

import android.content.Context
import android.graphics.Bitmap
import android.net.Uri
import androidx.media3.common.util.BitmapLoader
import androidx.media3.datasource.DataSourceBitmapLoader
import androidx.media3.session.MediaSession
import com.google.common.util.concurrent.Futures
import com.google.common.util.concurrent.ListenableFuture
import com.google.common.util.concurrent.MoreExecutors
import kotlinx.coroutines.CoroutineScope

/** Has the core fetch the covers for Android, because the server gives them only for a signature. */
internal class Covers(context: Context, private val scope: CoroutineScope, private val picture: suspend (address: String, pixels: Int) -> ByteArray) :
    BitmapLoader {
    private val most = MediaSession.getBitmapDimensionLimit(context)

    /** The session makes the pictures exactly as large as Android wants them, and this one not much larger. */
    private val decoder = DataSourceBitmapLoader.Builder(context).setMaximumOutputDimension(most * 2 - 1).build()

    override fun supportsMimeType(mimeType: String) = decoder.supportsMimeType(mimeType)
    override fun decodeBitmap(data: ByteArray): ListenableFuture<Bitmap> = decoder.decodeBitmap(data)
    override fun loadBitmap(uri: Uri): ListenableFuture<Bitmap> =
        Futures.transformAsync(scope.future { picture(uri.toString(), most) }, decoder::decodeBitmap, MoreExecutors.directExecutor())
}
