package app.baander.platform

import java.security.KeyPairGenerator
import java.security.Signature
import java.security.interfaces.ECPublicKey
import java.security.spec.ECGenParameterSpec
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class P256Test {
    private val generator = KeyPairGenerator.getInstance("EC").apply { initialize(ECGenParameterSpec("secp256r1")) }
    private val pair = generator.generateKeyPair()
    private val text = "Bånder".encodeToByteArray()

    private fun signature(): ByteArray = Signature.getInstance("SHA256withECDSA").run {
        initSign(pair.private)
        update(text)
        sign()
    }

    private fun verifies(raw: ByteArray) = Signature.getInstance("SHA256withECDSAinP1363Format").run {
        initVerify(pair.public)
        update(text)
        verify(raw)
    }

    /** The bytes of r and of s in the DER, where a 33rd one stands before a highest bit that is set. */
    private fun sizes(der: ByteArray): Pair<Int, Int> = der[3].toInt().let { it to der[5 + it].toInt() }

    @Test
    fun `a signature with short and with high numbers becomes 64 bytes that verify`() {
        val wanted = mutableMapOf<String, (Pair<Int, Int>) -> Boolean>(
            "a short r" to { it.first < 32 },
            "a short s" to { it.second < 32 },
            "a high r" to { it.first == 33 },
            "a high s" to { it.second == 33 },
        )
        // One signature in 128 has a short number.
        while (wanted.isNotEmpty()) {
            val der = signature()
            val raw = rawP256Signature(der)
            assertEquals(64, raw.size)
            assertTrue(der.toHexString(), verifies(raw))
            wanted.values.removeAll { it(sizes(der)) }
        }
    }

    @Test
    fun `a short coordinate of a public key gets its leading zeros`() {
        val short = generateSequence { generator.generateKeyPair().public as ECPublicKey }.first { it.w.affineX.bitLength() < 248 }
        val bytes = short.w.affineX.toP256Bytes()
        assertEquals(32, bytes.size)
        assertEquals("00" + short.w.affineX.toString(16).padStart(62, '0'), bytes.toHexString())
    }
}
