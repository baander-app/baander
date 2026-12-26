package app.baander.platform

import android.content.Context
import androidx.media3.common.MediaItem
import androidx.media3.common.PlaybackException
import androidx.media3.common.Player
import androidx.media3.datasource.okhttp.OkHttpDataSource
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.source.ProgressiveMediaSource
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.nio.ByteBuffer
import java.nio.ByteOrder
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import mockwebserver3.MockResponse
import okhttp3.tls.HeldCertificate
import okio.Buffer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class CertificateTest {
    @get:Rule
    val installed = InstalledAuthority()

    @get:Rule
    val clients = TestClients()

    private fun certificate(authority: HeldCertificate, name: String = "localhost") =
        HeldCertificate.Builder().addSubjectAlternativeName(name).signedBy(authority).build()

    private fun serving(certificate: HeldCertificate, use: suspend (TestServer) -> Unit) = clientTest {
        val server = TestServer(certificate).apply { before() }
        try {
            use(server)
        } finally {
            server.after()
        }
    }

    @Test
    fun anAuthorityThatThePersonInstalledIsTrustedByTheApp() = serving(certificate(installed.authority)) { server ->
        assertNull(clients.start().problemWith(server.address)?.message)
    }

    @Test
    fun anAuthorityThatThePersonInstalledIsTrustedByThePlayer() = serving(certificate(installed.authority)) { server ->
        server.respond = { MockResponse.Builder().addHeader("Content-Type", "audio/wav").body(Buffer().write(aSecondOfSilence())).build() }
        val ready = CompletableDeferred<Unit>()
        withContext(Dispatchers.Main) {
            val player = ExoPlayer.Builder(ApplicationProvider.getApplicationContext<Context>()).build()
            player.addListener(object : Player.Listener {
                override fun onPlaybackStateChanged(state: Int) {
                    if (state == Player.STATE_READY) ready.complete(Unit)
                }

                override fun onPlayerError(error: PlaybackException) {
                    ready.completeExceptionally(error)
                }
            })
            val media = MediaItem.fromUri("${server.address}/song.wav")
            player.setMediaSource(ProgressiveMediaSource.Factory(OkHttpDataSource.Factory(httpClient())).createMediaSource(media))
            player.prepare()
            try {
                ready.await()
            } finally {
                player.release()
            }
        }
    }

    @Test
    fun aCertificateOfAnUnknownAuthorityIsNamedAsTheReason() {
        val unknown = HeldCertificate.Builder().commonName("Somebody").certificateAuthority(0).build()
        serving(certificate(unknown)) { server ->
            val problem = clients.start().problemWith(server.address)
            assertEquals("server_unreachable", problem?.code)
            assertEquals("The server cannot be reached: This device does not trust the server's certificate.", problem?.message)
        }
    }

    @Test
    fun aCertificateForAnotherNameIsNamedAsTheReason() = serving(certificate(installed.authority, "music.baander.app")) { server ->
        val problem = clients.start().problemWith(server.address)
        assertEquals("server_unreachable", problem?.code)
        assertEquals("The server cannot be reached: The server's certificate is for another address.", problem?.message)
    }

    /** A WAV file in mono with 8000 samples of 16 bits. */
    private fun aSecondOfSilence(): ByteArray = ByteBuffer.allocate(44 + 16_000).order(ByteOrder.LITTLE_ENDIAN).run {
        put("RIFF".encodeToByteArray()).putInt(36 + 16_000).put("WAVEfmt ".encodeToByteArray())
        putInt(16).putShort(1).putShort(1).putInt(8000).putInt(16_000).putShort(2).putShort(16)
        put("data".encodeToByteArray()).putInt(16_000)
        array()
    }
}
