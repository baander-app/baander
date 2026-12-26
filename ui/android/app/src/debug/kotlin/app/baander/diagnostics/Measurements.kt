package app.baander.diagnostics

import android.content.Context
import android.os.Build
import android.os.Handler
import android.os.SystemClock
import android.security.keystore.KeyInfo
import android.security.keystore.KeyProperties
import androidx.annotation.OptIn
import androidx.media3.common.util.UnstableApi
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.source.SilenceMediaSource
import app.baander.client.Argon2
import app.baander.client.Argon2Cost
import app.baander.client.BaanderClient
import app.baander.client.ClientFailure
import app.baander.platform.AndroidKeys
import app.baander.platform.RunningClient
import java.security.KeyFactory
import java.security.KeyStore
import java.security.PrivateKey
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.android.asCoroutineDispatcher
import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable

/** How long something took each time, in milliseconds. */
class Times(times: List<Double>) {
    private val sorted = times.sorted()

    override fun toString() = "%d times, median %.1f ms, 95 %% within %.1f ms, longest %.1f ms"
        .format(sorted.size, sorted[sorted.size / 2], sorted[(sorted.size * 95 - 1) / 100], sorted.last())
}

/** The figures that decide whether this device signs, hashes and stops its player fast enough. Each is one line of text. */
class Measurements(private val context: Context, private val running: RunningClient) {
    suspend fun all(): List<String> = listOf(signatures(), pin(), pauses())

    private suspend fun signatures(): String = withContext(Dispatchers.Default) {
        val keys = AndroidKeys()
        lateinit var made: Times
        try {
            val creation = Times(listOf(millis { keys.create(KEY) }))
            val key = checkNotNull(keys.load(KEY))
            // The size of a proof with its claims.
            val input = ByteArray(700) { 'a'.code.toByte() }
            made = Times(List(100) { millis { key.signature(input) } })
            "Signatures in ${placeOf(KEY)}: $made. A new key: $creation."
        } finally {
            keys.remove(KEY)
        }
    }

    private suspend fun pin(): String = withContext(Dispatchers.Default) {
        val times = Times(List(5) { millis { Argon2.argon2id("2468".encodeToByteArray(), ByteArray(16), PIN_COST, count = 32) } })
        "PIN: $times."
    }

    /** Covers load while silence plays on the client's thread, which the signatures of the covers keep busy. */
    @OptIn(UnstableApi::class)
    private suspend fun pauses(): String {
        val covers = try {
            running.client.call<Albums, Page>("library.albums", Page(limit = 50)).rows.mapNotNull { it.artworkUrl }.filter(String::isNotEmpty)
        } catch (failure: ClientFailure) {
            return "Covers: ${failure.message}"
        }
        if (covers.isEmpty()) return "Covers: this account sees none."
        val coreThread = Handler(running.looper).asCoroutineDispatcher()
        val player = withContext(coreThread) {
            ExoPlayer.Builder(context).setLooper(running.looper).build().apply {
                setMediaSource(SilenceMediaSource(600_000_000))
                prepare()
                play()
            }
        }
        val pauses = mutableListOf<Double>()
        val operations = mutableListOf<Double>()
        var loading = 0.0
        try {
            coroutineScope {
                val person = launch(Dispatchers.Main) {
                    while (true) {
                        val asked = SystemClock.elapsedRealtimeNanos()
                        pauses += withContext(coreThread) {
                            player.pause()
                            millisSince(asked).also { player.play() }
                        }
                        // A button goes through the client core first, where it can wait once more. This one changes nothing.
                        operations += millis { running.client.perform("session.dismiss") }
                        delay(20)
                    }
                }
                val begin = SystemClock.elapsedRealtimeNanos()
                covers.map { async { running.client.bytes("library.image", Picture(it)) } }.awaitAll()
                loading = millisSince(begin)
                person.cancel()
            }
        } catch (failure: ClientFailure) {
            return "Covers: ${failure.message}"
        } finally {
            withContext(coreThread) { player.release() }
        }
        return "%d covers in %.0f ms. A pause meanwhile: %s. An operation of the client core: %s."
            .format(covers.size, loading, Times(pauses), Times(operations))
    }

    private fun placeOf(name: String): String {
        val key = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }.getKey(name, null) as PrivateKey
        val info = KeyFactory.getInstance(key.algorithm, "AndroidKeyStore").getKeySpec(key, KeyInfo::class.java)
        val isInHardware = if (Build.VERSION.SDK_INT >= 31) {
            info.securityLevel != KeyProperties.SECURITY_LEVEL_SOFTWARE
        } else {
            @Suppress("DEPRECATION") info.isInsideSecureHardware
        }
        return if (isInHardware) "secure hardware" else "software"
    }

    @Serializable
    private data class Page(val limit: Int)

    @Serializable
    private data class Albums(val rows: List<Album>) {
        @Serializable
        data class Album(val artworkUrl: String? = null)
    }

    @Serializable
    private data class Picture(val address: String)

    private companion object {
        const val KEY = "diagnostics"

        /** What the client core asks for. */
        val PIN_COST = Argon2Cost(memoryKib = 19456, iterations = 2, lanes = 1)
    }
}

private fun millisSince(begin: Long) = (SystemClock.elapsedRealtimeNanos() - begin) / 1e6

private inline fun millis(work: () -> Unit): Double = SystemClock.elapsedRealtimeNanos().let { work(); millisSince(it) }
