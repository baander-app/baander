package app.baander.client

/** Argon2id from the reference implementation of its authors, for an app on a system that has none. It works in the calling thread. */
object Argon2 : PinHashing {
    init {
        System.loadLibrary("baander-client-jni")
    }

    /** The PIN's array holds zeros afterwards. */
    override fun argon2id(pin: ByteArray, salt: ByteArray, cost: Argon2Cost, count: Int): ByteArray =
        argon2id(pin, salt, NOTHING, NOTHING, cost, count)

    /** With the two further inputs of RFC 9106, which a PIN has not. */
    internal fun argon2id(
        pin: ByteArray, salt: ByteArray, secret: ByteArray, associated: ByteArray, cost: Argon2Cost, count: Int,
    ): ByteArray {
        val hash = ByteArray(count)
        val error = hash(pin, salt, secret, associated, cost.memoryKib, cost.iterations, cost.lanes, hash)
        pin.fill(0)
        if (error != 0) throw ServiceException("The PIN could not be hashed. Argon2 gives the error $error.")
        return hash
    }

    @JvmStatic private external fun hash(
        pin: ByteArray, salt: ByteArray, secret: ByteArray, associated: ByteArray, memoryKib: Int, iterations: Int, lanes: Int, to: ByteArray,
    ): Int

    private val NOTHING = ByteArray(0)
}
