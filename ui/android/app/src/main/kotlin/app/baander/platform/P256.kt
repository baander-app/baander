package app.baander.platform

import java.math.BigInteger

/** The bytes of a number of the curve P-256. */
private const val NUMBER = 32

/** The number in 32 bytes, the most significant one first. */
internal fun BigInteger.toP256Bytes(): ByteArray {
    // Without leading zeros, and with one more for the sign when the highest bit is set.
    val shortest = toByteArray().takeLast(NUMBER)
    return ByteArray(NUMBER - shortest.size) + shortest
}

/**
 * r and s of an ECDSA signature on P-256, one after the other in 64 bytes. Java gives them as the DER of
 * `SEQUENCE { INTEGER r, INTEGER s }`, where no length needs more than one byte on this curve.
 */
internal fun rawP256Signature(der: ByteArray): ByteArray {
    val r = Integer(der, at = 2)
    val s = Integer(der, at = r.end)
    return r.number.toP256Bytes() + s.number.toP256Bytes()
}

/** The DER of an integer: its tag, its length and its bytes. */
private class Integer(der: ByteArray, at: Int) {
    val end = at + 2 + der[at + 1]
    val number = BigInteger(der.copyOfRange(at + 2, end))
}
