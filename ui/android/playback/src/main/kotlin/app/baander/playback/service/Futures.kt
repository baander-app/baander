package app.baander.playback.service

import com.google.common.util.concurrent.ListenableFuture
import com.google.common.util.concurrent.SettableFuture
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch

/** The result of this work as Media3 takes it. It is cancelled with the scope. */
internal fun <Value> CoroutineScope.future(work: suspend () -> Value): ListenableFuture<Value> {
    val future = SettableFuture.create<Value>()
    launch {
        try {
            future.set(work())
        } catch (failure: Exception) {
            future.setException(failure)
        }
    }.invokeOnCompletion { future.cancel(false) }
    return future
}
