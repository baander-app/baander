package app.baander

import android.view.KeyEvent
import android.view.View

/**
 * The space bar plays and pauses, as in the other clients, unless [focused] takes it as text or nothing is there to play.
 * In an open issue it reads on.
 * Enter presses what has the focus.
 */
fun Personal.takes(event: KeyEvent, focused: View?): Boolean {
    if (event.keyCode != KeyEvent.KEYCODE_SPACE || !event.hasNoModifiers() || focused?.onCheckIsTextEditor() == true) return false
    if (!playing.isAnything || isReading) return false
    if (event.action == KeyEvent.ACTION_DOWN && event.repeatCount == 0) {
        if (film.video?.open == true) film.playOrPause() else playing.toggle()
    }
    return true
}
