package app.baander.platform

import android.content.Context
import androidx.test.core.app.ApplicationProvider
import app.baander.client.BaanderClient
import app.baander.client.ClientFailure
import app.baander.client.ClientServices
import app.baander.client.Clock
import app.baander.client.DeviceClock
import java.io.File
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.Serializable
import okhttp3.Dns
import org.junit.rules.ExternalResource

/** Clients on the services of this device, with entries of their own. Their keys go with the test. */
class TestClients : ExternalResource() {
    private val context = ApplicationProvider.getApplicationContext<Context>()
    private val folder = File(context.noBackupFilesDir, "test")
    private val keysBefore = AndroidKeys().names()
    private val started = mutableListOf<RunningClient>()

    /** The names of the keys that the clients have stored. */
    val keys get() = AndroidKeys().names() - keysBefore.toSet()

    /** As when the app starts, with a name service that [dns] answers for. An earlier one has ended before. */
    fun start(clock: Clock = DeviceClock, dns: Dns = Dns.SYSTEM): BaanderClient {
        end()
        val services = object : ClientServices by PlatformServices(context, httpClient().newBuilder().dns(dns).build(), folder.name) {
            override val clock = clock
        }
        return RunningClient(context, services).also { started += it }.client
    }

    fun end() {
        started.forEach(RunningClient::close)
        started.clear()
    }

    override fun before() {
        folder.deleteRecursively()
    }

    override fun after() {
        end()
        keys.forEach(AndroidKeys()::remove)
        folder.deleteRecursively()
    }
}

fun clientTest(limit: Duration = 60.seconds, body: suspend CoroutineScope.() -> Unit) = runBlocking { withTimeout(limit, body) }

@Serializable
data class Address(val address: String)

@Serializable
data class Login(val email: String = "anna@baander.app", val password: String = "secret123")

@Serializable
data class Session(val signedIn: Boolean, val restoring: Boolean, val account: Account? = null, val failure: Failure? = null) {
    @Serializable
    data class Account(val name: String)

    @Serializable
    data class Failure(val message: String)
}

@Serializable
data class Live(val status: String)

suspend fun BaanderClient.signIn(server: TestServer) {
    perform("server.set", Address(server.address))
    perform("session.login", Login())
}

/** Waits until the live connection of the signed-in account hears of changes. */
suspend fun BaanderClient.awaitLiveConnection() {
    watch<Live>("live").first { it.status == "current" }
}

/** What the core says about an address. Null when a Bånder server is there. */
suspend fun BaanderClient.problemWith(address: String): ClientFailure? = try {
    perform("server.check", Address(address))
    null
} catch (failure: ClientFailure) {
    failure
}
