package app.baander.platform

import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import app.baander.client.KeyStoreState
import app.baander.client.PublicKey
import app.baander.client.ServiceException
import app.baander.client.SigningKey
import app.baander.client.SigningKeyStore
import java.security.GeneralSecurityException
import java.security.KeyPairGenerator
import java.security.KeyStore
import java.security.PrivateKey
import java.security.ProviderException
import java.security.Signature
import java.security.interfaces.ECPublicKey
import java.security.spec.ECGenParameterSpec
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext

/**
 * Android's key storage, which signs with a private key and never gives it out. There is no other place for keys: on
 * a device where it does not work nobody can sign in.
 */
class AndroidKeys : SigningKeyStore {
    private val keys: KeyStore by lazy { KeyStore.getInstance(PROVIDER).apply { load(null) } }

    /** Whether a first key works. A device that has one already has shown that. */
    override val state: KeyStoreState by lazy {
        val failure = try {
            if (names().isEmpty()) tryOneKey()
            null
        } catch (failure: ServiceException) {
            failure
        }
        KeyStoreState(
            name = "android-keystore",
            summary = if (failure == null) "Android's key storage" else "This device cannot keep the key of a sign-in. ${failure.message}",
            usable = failure == null,
        )
    }

    fun names(): List<String> = attempt { keys.aliases().toList() - TRIAL }

    override fun create(name: String): SigningKey {
        if (!state.usable) throw ServiceException(state.summary)
        return generate(name)
    }

    /** The page of the next sign-in shows why a key does not load, so one that is gone has a sentence too. */
    override fun load(name: String): SigningKey = attempt {
        val privateKey = keys.getKey(name, null) ?: throw ServiceException("This device no longer has the key of your sign-in. Sign in again.")
        AndroidKey(privateKey as PrivateKey, keys.getCertificate(name).publicKey as ECPublicKey)
    }

    override fun remove(name: String) = attempt { keys.deleteEntry(name) }

    private fun generate(name: String): AndroidKey = attempt {
        val generator = KeyPairGenerator.getInstance(KeyProperties.KEY_ALGORITHM_EC, PROVIDER)
        generator.initialize(
            KeyGenParameterSpec.Builder(name, KeyProperties.PURPOSE_SIGN)
                .setAlgorithmParameterSpec(ECGenParameterSpec("secp256r1"))
                .setDigests(KeyProperties.DIGEST_SHA256)
                .build(),
        )
        val pair = generator.generateKeyPair()
        AndroidKey(pair.private, pair.public as ECPublicKey)
    }

    private fun tryOneKey() {
        val text = "Bånder".encodeToByteArray()
        try {
            val key = generate(TRIAL)
            if (!key.verifies(key.der(text), text)) throw ServiceException("Its signature is not valid.")
        } finally {
            remove(TRIAL)
        }
    }

    private companion object {
        const val PROVIDER = "AndroidKeyStore"
        const val TRIAL = "trial"
    }
}

/** Why nobody can sign in on this device, or null when it can keep a key. */
suspend fun SigningKeyStore.problem(): String? = withContext(Dispatchers.IO) { state }.run { summary.takeUnless { usable } }

private class AndroidKey(private val privateKey: PrivateKey, private val counterpart: ECPublicKey) : SigningKey {
    override val publicKey = PublicKey.P256(counterpart.w.affineX.toP256Bytes(), counterpart.w.affineY.toP256Bytes())

    override fun signature(input: ByteArray): ByteArray = rawP256Signature(der(input))

    fun der(input: ByteArray): ByteArray = attempt {
        Signature.getInstance(ALGORITHM).run {
            initSign(privateKey)
            update(input)
            sign()
        }
    }

    fun verifies(der: ByteArray, input: ByteArray): Boolean = attempt {
        Signature.getInstance(ALGORITHM).run {
            initVerify(counterpart)
            update(input)
            verify(der)
        }
    }

    private companion object {
        const val ALGORITHM = "SHA256withECDSA"
    }
}

private fun <Result> attempt(work: () -> Result): Result = try {
    work()
} catch (failure: GeneralSecurityException) {
    throw ServiceException("Android's key storage failed: ${failure.message}", failure)
} catch (failure: ProviderException) {
    // How Android's storage reports most of its own faults.
    throw ServiceException("Android's key storage failed: ${failure.message}", failure)
}
