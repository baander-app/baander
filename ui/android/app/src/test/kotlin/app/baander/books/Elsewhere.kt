package app.baander.books

import java.util.concurrent.CompletableFuture
import java.util.concurrent.Executors

private val threads = Executors.newCachedThreadPool { work -> Thread(work).apply { isDaemon = true } }

/**
 * Runs [work] on a thread of its own. The common pool of the JVM has one thread less than the machine has cores, and a few
 * readers that wait would take them all.
 */
internal fun <Value> elsewhere(work: () -> Value): CompletableFuture<Value> = CompletableFuture.supplyAsync(work, threads)
