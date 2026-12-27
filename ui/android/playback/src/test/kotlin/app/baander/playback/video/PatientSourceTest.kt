package app.baander.playback.video

import android.net.Uri
import androidx.media3.datasource.DataSource
import androidx.media3.datasource.DataSpec
import androidx.media3.datasource.HttpDataSource.InvalidResponseCodeException
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.lang.reflect.Proxy
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class PatientSourceTest {
    private val spec = DataSpec(Uri.parse("https://media.baander.app/part.m4s"))
    private val waits = mutableListOf<Long>()
    private var opened = 0

    /** Answers with these refusals first. */
    private fun source(vararg refusals: Pair<Int, String?>) = PatientSource(
        Proxy.newProxyInstance(javaClass.classLoader, arrayOf(DataSource::class.java)) { _, method, _ ->
            when (method.name) {
                "open" -> refusals.getOrNull(opened++)?.let { (code, wait) ->
                    val headers = if (wait == null) emptyMap() else mapOf("retry-after" to listOf(wait))
                    throw InvalidResponseCodeException(code, null, null, headers, spec, ByteArray(0))
                } ?: 1234L
                "getResponseHeaders" -> mapOf("content-type" to listOf("video/mp4"))
                else -> null
            }
        } as DataSource,
        waits::add,
    )

    @Test
    fun `a part that is not made yet is asked for again after the time that the server names`() {
        assertEquals(1234L, source(503 to "2", 503 to "1").open(spec))
        assertEquals(listOf(2L, 1L), waits)
    }

    @Test
    fun `the wait ends when no part ever comes`() {
        val source = source(*Array(1000) { 503 to "2" })
        assertEquals(503, assertThrows(InvalidResponseCodeException::class.java) { source.open(spec) }.responseCode)
        assertEquals(90, waits.sum())
    }

    @Test
    fun `any other refusal is the core's affair`() {
        for (refusal in listOf(403 to "2", 503 to null)) {
            opened = 0
            assertThrows(InvalidResponseCodeException::class.java) { source(refusal).open(spec) }
            assertEquals(1, opened)
        }
        assertEquals(emptyList<Long>(), waits)
    }

    @Test
    fun `ExoPlayer sees what kind of media it is`() =
        assertEquals(mapOf("content-type" to listOf("video/mp4")), source().responseHeaders)
}
