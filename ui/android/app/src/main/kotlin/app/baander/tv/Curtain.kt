package app.baander.tv

import android.graphics.Color
import android.graphics.drawable.ColorDrawable
import android.os.Build
import android.view.View
import android.view.inspector.WindowInspector
import androidx.activity.ComponentActivity
import androidx.lifecycle.DefaultLifecycleObserver
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.launch

/**
 * Lies over everything that the app of a TV shows, from the moment that nobody sees it until the pages are those of
 * whoever has the TV now, which has to wait until the core [isUpToDate]. It is no composable: Compose draws nothing new in
 * a hidden app, so a page of the member before would be in the first picture.
 */
class Curtain(
    private val activity: ComponentActivity, private val household: HouseholdModel, private val isUpToDate: StateFlow<Boolean>,
) : DefaultLifecycleObserver {
    private var following: Job? = null
    var isClosed = false
        private set

    init {
        activity.lifecycle.addObserver(this)
        // Android would keep a picture of the page, and show it while the app comes back.
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) activity.setRecentsScreenshotEnabled(false)
    }

    override fun onStart(owner: LifecycleOwner) {
        following = activity.lifecycleScope.launch {
            isUpToDate.collectLatest {
                close()
                if (it) household.catchUp()
            }
        }
    }

    override fun onStop(owner: LifecycleOwner) {
        following?.cancel()
        close()
    }

    private fun close() {
        household.fallBehind()
        isClosed = true
        cover(ColorDrawable(Color.BLACK), View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS)
    }

    /** The pages have what [HouseholdModel.catchUp] has read. */
    fun open() {
        isClosed = false
        cover(null, View.IMPORTANT_FOR_ACCESSIBILITY_AUTO)
    }

    /** Also over the menus and questions, which have windows of their own. Android 9 does not tell of these. */
    private fun cover(cloth: ColorDrawable?, accessibility: Int) {
        val windows = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) WindowInspector.getGlobalWindowViews() else listOf(activity.window.decorView)
        for (window in windows) {
            window.foreground = cloth
            window.importantForAccessibility = accessibility
        }
    }
}
