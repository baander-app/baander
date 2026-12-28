package app.baander.platform

import kotlin.time.Duration.Companion.seconds
import okhttp3.Dispatcher
import okhttp3.OkHttpClient

/**
 * The app has one of these. The requests of the client core, its live connection and the player share its connections
 * and what it trusts.
 */
fun httpClient(): OkHttpClient = OkHttpClient.Builder()
    // Nearly everything goes to one server. With OkHttp's five at a time a song would wait behind slow covers. The core
    // counts on 20 (baander_client.h) and gives two thirds of them to the covers.
    .dispatcher(Dispatcher().apply { maxRequestsPerHost = 20 })
    .connectTimeout(15.seconds)
    // A server can think for a while, before the first bytes of a converted song for example.
    .readTimeout(60.seconds)
    .writeTimeout(60.seconds)
    .build()
