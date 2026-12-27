package app.baander.client

import java.lang.ref.WeakReference
import java.util.concurrent.RejectedExecutionException
import java.util.concurrent.ScheduledFuture
import java.util.concurrent.ScheduledThreadPoolExecutor
import java.util.concurrent.TimeUnit
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.asCoroutineDispatcher
import kotlinx.coroutines.cancelChildren
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.channels.ReceiveChannel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout

/** A client's thread without Android. */
internal class TestThread : CoreThread {
    private lateinit var thread: Thread
    private val executor = ScheduledThreadPoolExecutor(1) { task -> Thread(task, "client").also { thread = it } }
    private var wakeUp: ScheduledFuture<*>? = null
    val dispatcher = executor.asCoroutineDispatcher()

    init {
        executor.executeExistingDelayedTasksAfterShutdownPolicy = false
    }

    /** What a task threw, which on a looper would end the app. */
    @Volatile
    var failure: Throwable? = null

    override val isCurrent get() = Thread.currentThread() === thread

    override fun post(task: () -> Unit): Boolean = try {
        executor.execute { guarded(task) }
        true
    } catch (_: RejectedExecutionException) {
        false
    }

    /** How long nothing is due that the client asked for last. */
    var idleMillis = 0L
        private set

    var wakeUpsAskedFor = 0
        private set

    override fun wakeUpAfter(millis: Long, task: () -> Unit) {
        cancelWakeUp()
        wakeUpsAskedFor++
        idleMillis = millis
        wakeUp = executor.schedule({ guarded(task) }, millis, TimeUnit.MILLISECONDS)
    }

    override fun cancelWakeUp() {
        wakeUp?.cancel(false)
        wakeUp = null
    }

    fun end() {
        executor.shutdown()
        check(executor.awaitTermination(5, TimeUnit.SECONDS)) { "The client's thread does not end." }
    }

    private fun guarded(task: () -> Unit) {
        try {
            task()
        } catch (thrown: Throwable) {
            failure = failure ?: thrown
        }
    }
}

/** One test on the thread of its client, where the services are used too. */
internal class ClientTest(val thread: TestThread, scope: CoroutineScope) : CoroutineScope by scope {
    val services = FakeServices()
    val network get() = services.networking
    private val clients = mutableListOf<BaanderClient>()

    /** It ends with the test. */
    fun client(household: Household? = null) = BaanderClient(Core(services, household, thread)).also { clients += it }

    fun end() {
        coroutineContext.cancelChildren()
        clients.forEach { it.close() }
    }

    /** The values of a watch in their order. The channel closes with the failure that ends it. */
    fun <Value> valuesOf(watch: Flow<Value>): ReceiveChannel<Value> {
        val values = Channel<Value>(Channel.UNLIMITED)
        launch {
            values.close(runCatching { watch.collect { values.send(it) } }.exceptionOrNull())
        }
        return values
    }

    /** Lets the client work until this is so. */
    suspend fun until(what: String, holds: () -> Boolean) {
        val end = System.nanoTime() + 15_000_000_000
        while (!holds()) {
            check(System.nanoTime() < end) {
                "Waited in vain for $what. The log: ${services.lines}. The last requests: ${network.requests.takeLast(5).map { it.url }}. " +
                    "Sent: ${network.sent.takeLast(3)}. The player: ${(services.player as? FakePlayer)?.commands}"
            }
            delay(1)
        }
    }
}

internal fun clientTest(body: suspend ClientTest.() -> Unit) {
    val thread = TestThread()
    runBlocking(thread.dispatcher) {
        val test = ClientTest(thread, this)
        try {
            withTimeout(60.seconds) { test.body() }
        } finally {
            test.end()
        }
        thread.failure?.let { throw it }
    }
    thread.end()
}

/** The next value that this is true of. */
internal suspend fun <Value> ReceiveChannel<Value>.next(holds: (Value) -> Boolean = { true }): Value {
    while (true) receive().let { if (holds(it)) return it }
}

/** Fails unless this throws. */
internal inline fun <reified Expected : Throwable> thrownBy(body: () -> Unit): Expected {
    try {
        body()
    } catch (thrown: Throwable) {
        if (thrown is Expected) return thrown
        throw thrown
    }
    throw AssertionError("Nothing was thrown.")
}

/** Whether nothing refers to the object any more. */
internal fun isGone(reference: WeakReference<*>): Boolean {
    System.gc()
    return reference.get() == null
}
