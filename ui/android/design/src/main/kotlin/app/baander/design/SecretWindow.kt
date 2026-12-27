package app.baander.design

import android.app.Activity
import android.content.Context
import android.content.ContextWrapper
import android.view.WindowManager.LayoutParams.FLAG_SECURE
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.ui.platform.LocalContext

/** While this is [active], no screenshot, no recording and no list of recent apps shows the window. */
@Composable
internal fun SecretWindow(active: Boolean) {
    if (!active) return
    val window = LocalContext.current.activity?.window ?: return
    DisposableEffect(window) {
        // Two pages are there at once while one takes the place of the other.
        fun count(change: Int): Int = ((window.decorView.getTag(R.id.design_secrets) as? Int ?: 0) + change)
            .also { window.decorView.setTag(R.id.design_secrets, it) }
        count(1)
        window.addFlags(FLAG_SECURE)
        onDispose { if (count(-1) == 0) window.clearFlags(FLAG_SECURE) }
    }
}

private val Context.activity: Activity?
    get() = generateSequence(this) { (it as? ContextWrapper)?.baseContext }.filterIsInstance<Activity>().firstOrNull()
