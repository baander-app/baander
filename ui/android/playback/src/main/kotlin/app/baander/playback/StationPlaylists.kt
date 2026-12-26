package app.baander.playback

import android.net.Uri
import androidx.media3.common.C
import androidx.media3.datasource.DataSource
import androidx.media3.datasource.DataSpec
import androidx.media3.datasource.ResolvingDataSource

/** Follows the address of a playlist file, which is all that some radio stations publish, to the first stream in it. */
internal class StationPlaylists(private val http: DataSource.Factory) : ResolvingDataSource.Resolver {
    override fun resolveDataSpec(dataSpec: DataSpec): DataSpec {
        val name = dataSpec.uri.path.orEmpty().lowercase()
        if (!name.endsWith(".pls") && !name.endsWith(".m3u")) return dataSpec
        val stream = STREAM.find(beginningOf(dataSpec.uri)) ?: return dataSpec
        return dataSpec.withUri(Uri.parse(stream.groupValues[1]))
    }

    /** No more than that, because a station may send its sound under such a name. */
    private fun beginningOf(uri: Uri): String {
        val source = http.createDataSource()
        val bytes = ByteArray(16 * 1024)
        var size = 0
        try {
            source.open(DataSpec(uri))
            while (size < bytes.size) {
                val count = source.read(bytes, size, bytes.size - size)
                if (count == C.RESULT_END_OF_INPUT) break
                size += count
            }
        } finally {
            source.close()
        }
        return bytes.decodeToString(0, size)
    }

    private companion object {
        /** A line of a `.pls` or an `.m3u` file. */
        val STREAM = Regex("""^(?:File\d+=)?\s*(https?://\S+)""", setOf(RegexOption.IGNORE_CASE, RegexOption.MULTILINE))
    }
}
