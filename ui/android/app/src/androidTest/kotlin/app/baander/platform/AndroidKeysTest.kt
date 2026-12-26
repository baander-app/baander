package app.baander.platform

import androidx.test.ext.junit.runners.AndroidJUnit4
import java.math.BigInteger
import java.security.KeyStore
import java.security.Signature
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class AndroidKeysTest {
    private val stored = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }

    @After
    fun forget() = AndroidKeys().remove(NAME)

    @Test
    fun theFirstKeyOfADeviceIsTriedAndLeavesNothingBehind() {
        val before = stored.aliases().toList()
        val state = AndroidKeys().state
        assertTrue(state.summary, state.usable)
        assertEquals("Android's key storage", state.summary)
        assertEquals(before, stored.aliases().toList())
    }

    @Test
    fun aKeySignsInTheFormOfTheCoreAlsoWhenItIsReadAgain() {
        AndroidKeys().create(NAME)
        val key = checkNotNull(AndroidKeys().load(NAME))
        // Short numbers and high ones come up among this many.
        repeat(200) { round ->
            val text = "Bånder $round".encodeToByteArray()
            val raw = key.signature(text)
            assertEquals(64, raw.size)
            val isValid = Signature.getInstance("SHA256withECDSA").run {
                initVerify(stored.getCertificate(NAME))
                update(text)
                verify(derOf(raw))
            }
            assertTrue(raw.toHexString(), isValid)
        }
    }

    @Test
    fun theKeyCannotBeReadOutOfTheStorage() {
        AndroidKeys().create(NAME)
        val key = stored.getKey(NAME, null)
        assertNotNull(key)
        assertNull(key.encoded)
        assertNull(key.format)
    }

    @Test
    fun aKeyThatDoesNotExistIsMissingAndCountsAsRemoved() {
        val keys = AndroidKeys()
        assertNull(keys.load(NAME))
        keys.create(NAME)
        keys.remove(NAME)
        keys.remove(NAME)
        assertNull(keys.load(NAME))
    }

    private fun derOf(raw: ByteArray): ByteArray {
        fun integer(bytes: ByteArray) = BigInteger(1, bytes).toByteArray().let { byteArrayOf(2, it.size.toByte()) + it }
        val numbers = integer(raw.copyOfRange(0, 32)) + integer(raw.copyOfRange(32, 64))
        return byteArrayOf(0x30, numbers.size.toByte()) + numbers
    }

    private companion object {
        const val NAME = "test"
    }
}
