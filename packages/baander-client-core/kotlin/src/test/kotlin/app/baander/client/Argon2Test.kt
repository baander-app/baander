package app.baander.client

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Test

/** It needs no client and none of its threads. */
internal class Argon2Test {
    @Test
    fun `the vector of RFC 9106 for Argon2id`() {
        val hash = Argon2.argon2id(
            pin = ByteArray(32) { 1 }, salt = ByteArray(16) { 2 }, secret = ByteArray(8) { 3 }, associated = ByteArray(12) { 4 },
            Argon2Cost(memoryKib = 32, iterations = 3, lanes = 4), count = 32,
        )
        assertEquals("0d640df58d78766c08c037a34a8b53c9d01ef0452d75b65eb52520e96b01e659", hash.toHexString())
    }

    @Test
    fun `a PIN gives the hash that OpenSSL gives, and is gone afterwards`() {
        val pin = "2468".encodeToByteArray()
        val hash = Argon2.argon2id(pin, ByteArray(16) { it.toByte() }, Argon2Cost(memoryKib = 19456, iterations = 2, lanes = 1), count = 32)
        assertEquals("bd2747410405fa3bff72be079897490e2bf305847521e1444270f2eff4a2c5bf", hash.toHexString())
        assertArrayEquals(ByteArray(4), pin)
    }

    @Test
    fun `a salt that is too short is refused in words`() {
        val failure = thrownBy<ServiceException> { Argon2.argon2id(ByteArray(4), ByteArray(3), Argon2Cost(32, 1, 1), count = 32) }
        assertEquals("The PIN could not be hashed. Argon2 gives the error -6.", failure.message)
    }
}
