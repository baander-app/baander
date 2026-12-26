package app.baander.platform

import android.content.Context
import androidx.test.core.app.ApplicationProvider
import androidx.test.platform.app.InstrumentationRegistry
import java.io.File
import java.io.FileInputStream
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.security.MessageDigest
import okhttp3.tls.HeldCertificate
import okhttp3.tls.certificatePem
import org.junit.Assume.assumeTrue
import org.junit.rules.ExternalResource

/**
 * An authority that the owner of the device has installed. Android's settings ask a person for it, so this puts it where
 * they do. That takes `su`, which the emulator's image for a phone has and the one for a TV has not.
 */
class InstalledAuthority : ExternalResource() {
    val authority: HeldCertificate = HeldCertificate.Builder().commonName("Bånder at home").certificateAuthority(0).build()

    // Android looks for a certificate under the hash that OpenSSL once made of its subject.
    private val name = MessageDigest.getInstance("MD5").digest(authority.certificate.subjectX500Principal.encoded)
        .let { ByteBuffer.wrap(it).order(ByteOrder.LITTLE_ENDIAN).int.toHexString() } + ".0"
    private val installed = "$PLACE/$name"

    override fun before() {
        val file = File(checkNotNull(ApplicationProvider.getApplicationContext<Context>().getExternalFilesDir(null)), name)
        file.writeText(authority.certificatePem())
        assumeTrue("This device lets no test install an authority.", "uid=0" in shell("su 0 id"))
        shell("su 0 mkdir -p $PLACE")
        shell("su 0 cp $file $installed")
        shell("su 0 chown -R system:system $PLACE")
        shell("su 0 chmod 755 $PLACE")
        shell("su 0 chmod 644 $installed")
        file.delete()
        check(name in shell("su 0 ls $PLACE")) { "The authority is not installed." }
    }

    override fun after() {
        shell("su 0 rm -f $installed")
    }

    private companion object {
        const val PLACE = "/data/misc/user/0/cacerts-added"
    }
}

/** What `adb shell` prints for this command, which gets no pipes and no quotes. */
fun shell(command: String): String =
    InstrumentationRegistry.getInstrumentation().uiAutomation.executeShellCommand(command).use {
        FileInputStream(it.fileDescriptor).readBytes().decodeToString()
    }
