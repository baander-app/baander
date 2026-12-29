package app.baander.playback

import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.client.PlayerItem.Source
import java.nio.ByteBuffer
import java.nio.ByteOrder
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.junit.Assume.assumeNotNull
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/**
 * Plays the files of one hour that `packages/baander-media-metadata/tests/Players/measure.php` serves, each from every
 * place it names, and sends back what is heard. The script starts it and reads the places; without it nothing is played.
 */
@RunWith(AndroidJUnit4::class)
class SpokenAudioPlacesTest {
    @get:Rule
    internal val player = PlayerRule()

    @Test
    fun sendsWhatIsHeardAtEachPlace() {
        val arguments = InstrumentationRegistry.getArguments()
        val address = arguments.getString("address")
        assumeNotNull(address)
        val places = arguments.getString("places").orEmpty().split(",")
        var id = 0L
        for (file in arguments.getString("files").orEmpty().split(",")) {
            for (place in places) {
                val item = ++id
                val told = player.open(song(item, Source.Address("$address/$file"), start = place.toDouble()))
                until("the sound of $file at $place", seconds = 60) { told.positions.isNotEmpty() }
                Thread.sleep(4500)
                player.order { setPaused(item, true) }
                val rate = told.all.last { it.startsWith("rate ") }.removePrefix("rate ")
                send("$address/media3~$file~$place~$rate~${told.duration}", player.recording.samplesOf(item))
            }
        }
    }

    private fun send(address: String, samples: FloatArray) {
        val bytes = ByteBuffer.allocate(samples.size * Float.SIZE_BYTES).order(ByteOrder.LITTLE_ENDIAN)
        samples.forEach(bytes::putFloat)
        OkHttpClient().newCall(Request.Builder().url(address).post(bytes.array().toRequestBody()).build()).execute().close()
    }
}
