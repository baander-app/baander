package app.baander.platform

import java.io.IOException
import java.net.DatagramPacket
import java.net.DatagramSocket
import java.net.InetAddress
import java.net.NetworkInterface
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.channels.awaitClose
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.channelFlow
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch

/** Asks the devices of the home network whether they are Bånder servers. */
class ServerSearch(private val port: Int = 41234, private val targets: () -> Collection<InetAddress> = ::broadcastAddresses) {
    class Answer(val bytes: ByteArray, val sender: String)

    /** Whatever arrives, for as long as somebody listens. The client core tells the servers among it. */
    fun answers(): Flow<Answer> = channelFlow {
        val socket = DatagramSocket().apply { broadcast = true }
        launch(Dispatchers.IO) {
            while (isActive) {
                targets().forEach { ask(it, socket) }
                delay(1.seconds)
            }
        }
        launch(Dispatchers.IO) {
            val packet = DatagramPacket(ByteArray(LONGEST_ANSWER), LONGEST_ANSWER)
            try {
                while (true) {
                    packet.length = LONGEST_ANSWER
                    socket.receive(packet)
                    send(Answer(packet.data.copyOf(packet.length), packet.address.hostAddress.orEmpty().substringBefore('%')))
                }
            } catch (failure: IOException) {
                // Closing the socket is how the wait for a datagram ends.
                if (!socket.isClosed) throw failure
            }
        }
        awaitClose { socket.close() }
    }

    /** A network that cannot be reached fails alone. */
    private fun ask(target: InetAddress, socket: DatagramSocket) {
        try {
            socket.send(DatagramPacket(QUESTION, QUESTION.size, target, port))
        } catch (_: IOException) {
        }
    }

    private companion object {
        val QUESTION = "BAANDER_DISCOVER".encodeToByteArray()
        const val LONGEST_ANSWER = 4096
    }
}

/** The address of everybody leaves by one network only, so that of each network is added. */
private fun broadcastAddresses(): Set<InetAddress> {
    val networks = NetworkInterface.getNetworkInterfaces()?.asSequence().orEmpty().filter { it.isUp && !it.isLoopback }
    return networks.flatMap { it.interfaceAddresses }.mapNotNullTo(mutableSetOf(InetAddress.getByName("255.255.255.255"))) { it.broadcast }
}
