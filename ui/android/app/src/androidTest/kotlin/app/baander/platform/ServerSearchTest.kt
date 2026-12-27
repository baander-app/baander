package app.baander.platform

import android.content.Context
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.net.DatagramPacket
import java.net.DatagramSocket
import kotlin.concurrent.thread
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import org.junit.Assert.assertEquals
import org.junit.Assume.assumeFalse
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class ServerSearchTest {
    @Test
    fun aServerInTheNetworkOfThisDeviceHearsTheQuestion() {
        assumeFalse("Android keeps the app out of the network.", LocalNetwork(ApplicationProvider.getApplicationContext<Context>()).isClosed)
        DatagramSocket(41234).use { server ->
            thread {
                val question = DatagramPacket(ByteArray(64), 64)
                server.receive(question)
                val heard = String(question.data, 0, question.length)
                val answer = "heard $heard".encodeToByteArray()
                server.send(DatagramPacket(answer, answer.size, question.socketAddress))
            }
            val answer = runBlocking { withTimeout(20.seconds) { ServerSearch().answers().first() } }
            assertEquals("heard BAANDER_DISCOVER", answer.bytes.decodeToString())
        }
    }
}
