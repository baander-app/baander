package app.baander.listening

import android.app.Application
import android.content.ContentProvider
import android.content.ContentValues
import android.net.Uri
import android.os.Bundle
import android.os.ParcelFileDescriptor
import androidx.test.core.app.ApplicationProvider
import java.io.File
import java.io.FileNotFoundException
import org.robolectric.Robolectric

/** Another app on the device, whose documents somebody can pick in Android's chooser. */
class Documents : ContentProvider() {
    private val folder = File(ApplicationProvider.getApplicationContext<Application>().cacheDir, "documents").apply { mkdirs() }

    /** What goes wrong in the other app. */
    var failure: RuntimeException? = null

    fun file(name: String) = File(folder, name)

    fun add(name: String, bytes: ByteArray = ByteArray(0)): Uri {
        file(name).writeBytes(bytes)
        return addressOf(name)
    }

    fun addressOf(name: String): Uri = Uri.parse("content://$AUTHORITY/document/$name")

    override fun onCreate() = true

    override fun openFile(uri: Uri, mode: String): ParcelFileDescriptor {
        failure?.let { throw it }
        val file = file(checkNotNull(uri.lastPathSegment))
        if (!file.exists()) throw FileNotFoundException(file.name)
        return ParcelFileDescriptor.open(file, ParcelFileDescriptor.parseMode(mode))
    }

    override fun call(method: String, arg: String?, extras: Bundle?): Bundle? {
        check(method == "android:deleteDocument")
        file(checkNotNull(extras?.getParcelable("uri", Uri::class.java)?.lastPathSegment)).delete()
        return null
    }

    override fun query(uri: Uri, projection: Array<out String>?, selection: String?, arguments: Array<out String>?, order: String?) = null
    override fun getType(uri: Uri) = null
    override fun insert(uri: Uri, values: ContentValues?) = null
    override fun delete(uri: Uri, selection: String?, arguments: Array<out String>?) = 0
    override fun update(uri: Uri, values: ContentValues?, selection: String?, arguments: Array<out String>?) = 0

    companion object {
        private const val AUTHORITY = "documents.baander.app"

        fun installed(): Documents = Robolectric.setupContentProvider(Documents::class.java, AUTHORITY)
    }
}
