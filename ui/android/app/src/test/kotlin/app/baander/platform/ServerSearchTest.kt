package app.baander.platform

import java.net.DatagramPacket
import java.net.DatagramSocket
import java.net.InetAddress
import kotlin.concurrent.thread
import kotlin.time.Duration.Companion.seconds
import kotlin.time.measureTime
import kotlinx.coroutines.flow.take
import kotlinx.coroutines.flow.toList
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class ServerSearchTest {
    private val here = InetAddress.getByName("127.0.0.1")

    @Test
    fun theQuestionIsAskedEachSecondAndEveryAnswerArrivesWithItsSender() = DatagramSocket(0, here).use { server ->
        thread(isDaemon = true) {
            for (round in 1..2) {
                val question = DatagramPacket(ByteArray(64), 64)
                server.receive(question)
                val answers = listOf("$round: ${String(question.data, 0, question.length)}", "x".repeat(300))
                for (answer in answers) server.send(DatagramPacket(answer.encodeToByteArray(), answer.length, question.socketAddress))
            }
        }
        // The first address can never be reached.
        val search = ServerSearch(server.localPort) { listOf(InetAddress.getByName("192.0.2.1"), here) }
        val answers: List<ServerSearch.Answer>
        val time = measureTime { answers = runBlocking { withTimeout(20.seconds) { search.answers().take(4).toList() } } }
        assertEquals(
            listOf("1: BAANDER_DISCOVER", "x".repeat(300), "2: BAANDER_DISCOVER", "x".repeat(300)), answers.map { it.bytes.decodeToString() },
        )
        assertEquals(setOf("127.0.0.1"), answers.map { it.sender }.toSet())
        assertTrue("asked again after $time", time >= 1.seconds)
    }
}
