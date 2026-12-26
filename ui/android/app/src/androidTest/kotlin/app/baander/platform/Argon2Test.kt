package app.baander.platform

import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.Argon2
import app.baander.client.Argon2Cost
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith

/** The native library is another one than on a computer. */
@RunWith(AndroidJUnit4::class)
class Argon2Test {
    @Test
    fun aPinGivesTheHashThatOpenSslGives() {
        val hash = Argon2.argon2id(
            "2468".encodeToByteArray(), ByteArray(16) { it.toByte() }, Argon2Cost(memoryKib = 19456, iterations = 2, lanes = 1), count = 32,
        )
        assertEquals("bd2747410405fa3bff72be079897490e2bf305847521e1444270f2eff4a2c5bf", hash.toHexString())
    }
}
