package app.baander.platform

import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.BaanderClient
import kotlinx.coroutines.flow.first
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class SignInTest {
    @get:Rule
    val server = TestServer()

    @get:Rule
    val clients = TestClients()

    private suspend fun BaanderClient.session() = watch<Session>("session").first { !it.restoring }

    @Test
    fun aSignInOutlivesTheApp() = clientTest {
        clients.start().signIn(server)
        val later = clients.start()
        later.perform("server.set", Address(server.address))
        assertEquals("Anna Sørensen", later.session().account?.name)
        later.awaitLiveConnection()
        assertEquals(1, clients.keys.size)
    }

    @Test
    fun aSignInWhoseKeyIsGoneLeadsToTheNextSignIn() = clientTest {
        clients.start().signIn(server)
        clients.end()
        clients.keys.forEach(AndroidKeys()::remove)

        val later = clients.start()
        val session = later.session()
        assertFalse(session.signedIn)
        assertEquals("This device no longer has the key of your sign-in. Sign in again.", session.failure?.message)
        later.signIn(server)
        assertEquals("Anna Sørensen", later.session().account?.name)
    }
}
