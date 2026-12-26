package app.baander.client

import java.util.Base64
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonObject
import kotlin.time.Duration.Companion.milliseconds

/**
 * What the native code calls, by these names and types: java.cpp lists them. What a method throws, the native code
 * passes on to the core as a failure when the core can hear of one, and to the log otherwise.
 */
internal class Callbacks(private val core: Core) {
    private val services = core.services
    private val player get() = checkNotNull(core.player)

    fun reason(thrown: Throwable): ByteArray = reasonOf(thrown).encodeToByteArray()

    fun event(id: Long, failed: Boolean, json: ByteArray, body: ByteArray, bodyType: ByteArray) = core.deliver(
        id,
        if (failed) Result.failure(ClientFailure.of(json)) else Result.success(Core.Answer(json, body, bodyType.decodeToString())),
    )

    fun log(line: ByteArray) = services.log(line.decodeToString())

    fun monotonicMillis(): Long = services.clock.monotonicMillis()
    fun wallMillis(): Long = services.clock.wallMillis()
    fun randomBytes(count: Int): ByteArray = services.randomBytes(count).also { check(it.size == count) }
    fun wakeAt(millis: Long) = core.wakeAt(millis)

    fun httpStart(
        id: Long, method: ByteArray, url: ByteArray, headers: Array<ByteArray>, body: ByteArray, followsRedirects: Boolean,
        inactivityTimeoutMillis: Long, buffer: Long,
    ) = core.startRequest(
        HttpRequest(
            id,
            method.decodeToString(),
            url.decodeToString(),
            headers.asList().chunked(2) { (name, value) -> HttpHeader(name.decodeToString(), value.decodeToString()) },
            body,
            followsRedirects,
            inactivityTimeoutMillis.takeIf { it > 0 }?.milliseconds,
        ),
        buffer,
    )

    fun httpCancel(id: Long) = core.cancelRequest(id)
    fun httpReceive(id: Long, intoBuffer: Boolean) = core.receiveBody(id, intoBuffer)

    fun socketOpen(id: Long, url: ByteArray, origin: ByteArray, maximumMessage: Long) =
        core.openSocket(SocketRequest(id, url.decodeToString(), origin.decodeToString(), maximumMessage))

    fun socketSend(id: Long, text: ByteArray): Boolean = services.networking.send(text.decodeToString(), id)
    fun socketClose(id: Long) = services.networking.close(id)

    fun storageRead(name: ByteArray): ByteArray? = services.storage.read(name.decodeToString())
    fun storageWrite(name: ByteArray, bytes: ByteArray) = services.storage.write(name.decodeToString(), bytes)
    fun storageRemove(name: ByteArray) = services.storage.remove(name.decodeToString())
    fun storageList(prefix: ByteArray): ByteArray =
        services.storage.namesBeginningWith(prefix.decodeToString()).joinToString("") { "$it\n" }.encodeToByteArray()

    fun keyStoreState(store: Int): ByteArray = encoded(services.keyStores[store].state)
    fun keyCreate(store: Int, name: ByteArray, key: Long): ByteArray =
        core.open(services.keyStores[store].create(name.decodeToString()), key)

    fun keyLoad(store: Int, name: ByteArray, key: Long): ByteArray? =
        services.keyStores[store].load(name.decodeToString())?.let { core.open(it, key) }

    fun keySign(key: Long, input: ByteArray): ByteArray = core.key(key).signature(input)
    fun keyClose(key: Long) = core.closeKey(key)
    fun keyRemove(store: Int, name: ByteArray) = services.keyStores[store].remove(name.decodeToString())

    fun argon2id(pin: ByteArray, salt: ByteArray, memoryKib: Int, iterations: Int, lanes: Int, count: Int): ByteArray =
        checkNotNull(core.household?.pins).argon2id(pin, salt, Argon2Cost(memoryKib, iterations, lanes), count)

    fun measureLoudness(id: Long, url: ByteArray) = core.measureLoudness(id, url.decodeToString())

    fun playerItem(
        id: Long, url: ByteArray, buffer: Long, start: Double, level: Double, sound: DoubleArray, frameRate: Double, loops: Boolean,
        staysAtEnd: Boolean, isVideo: Boolean,
    ) = PlayerItem(
        id,
        if (buffer != 0L) PlayerItem.Source.Buffer(buffer) else PlayerItem.Source.Address(url.decodeToString()),
        start,
        level,
        SoundStage.listOf(sound),
        frameRate.takeIf { it > 0 },
        loops,
        staysAtEnd,
        isVideo,
    )

    fun prepare() = player.prepare()
    fun open(item: PlayerItem, paused: Boolean) = player.open(item, paused, eventsOf(item))
    fun append(item: PlayerItem): Boolean = player.append(item, eventsOf(item))
    fun dropFollowing() = player.dropFollowing()
    fun openBeside(item: PlayerItem): Boolean = player.openBeside(item, eventsOf(item))
    fun close(item: Long) = player.close(item)

    fun setPaused(item: Long, paused: Boolean) = player.setPaused(item, paused)
    fun seek(item: Long, seconds: Double) = player.seek(item, seconds)
    fun position(item: Long): Double = player.position(item)
    fun setLevel(item: Long, level: Double) = player.setLevel(item, level)
    fun setSound(item: Long, sound: DoubleArray) = player.setSound(item, SoundStage.listOf(sound))
    fun setAudioDelay(item: Long, seconds: Double) = player.setAudioDelay(item, seconds)
    fun selectTrack(
        item: Long, kind: Int, stream: Int, place: Int, count: Int, codec: ByteArray, language: ByteArray, channels: Int,
    ): Boolean = player.selectTrack(
        item,
        TrackChoice(
            TrackKind.entries[kind], stream.takeIf { it >= 0 }, place, count, codec.decodeToString(), language.decodeToString(), channels,
        ),
    )

    fun showSubtitleFile(
        item: Long, bytes: ByteArray, format: ByteArray, title: ByteArray, language: ByteArray, fonts: Array<ByteArray>,
    ): Boolean = player.showSubtitleFile(
        item,
        SubtitleFile(
            bytes,
            SubtitleFile.Format.valueOf(format.decodeToString().uppercase()),
            title.decodeToString(),
            language.decodeToString(),
            fonts.asList().chunked(3) { (key, font, mimeType) -> SubtitleFont(key.decodeToString(), font, mimeType.decodeToString()) },
        ),
    )

    fun hideSubtitleFile(item: Long) = player.hideSubtitleFile(item)
    fun setSubtitleDelay(item: Long, seconds: Double) = player.setSubtitleDelay(item, seconds)
    fun isExact(item: Long): Boolean = player.isExact(item)

    fun setVolume(volume: Double) = player.setVolume(volume)
    fun setMuted(muted: Boolean) = player.setMuted(muted)
    fun setSpeed(speed: Double) = player.setSpeed(speed)
    fun setExclusive(exclusive: Boolean) = player.setExclusive(exclusive)
    fun setOutput(name: ByteArray) = player.setOutput(name.decodeToString())
    fun followOutputs() = player.followOutputs { outputs ->
        core.onClient { Native.playerOutputs(it, utf8(outputs.flatMap { output -> listOf(output.name, output.label) })) }
    }

    fun endBuffer(buffer: Long, whole: Boolean) = player.end(buffer, whole)
    fun dropBuffer(buffer: Long) = player.drop(buffer)

    private fun eventsOf(item: PlayerItem) = PlayerEvents(core, item.id, (item.source as? PlayerItem.Source.Buffer)?.id)
}

internal fun descriptionOf(key: PublicKey): ByteArray = encoded(
    buildJsonObject {
        when (key) {
            is PublicKey.P256 -> {
                put("algorithm", "ES256")
                putJsonObject("jwk") { put("kty", "EC"); put("crv", "P-256"); put("x", base64Url(key.x)); put("y", base64Url(key.y)) }
            }
            is PublicKey.Ed25519 -> {
                put("algorithm", "EdDSA")
                putJsonObject("jwk") { put("kty", "OKP"); put("crv", "Ed25519"); put("x", base64Url(key.x)) }
            }
        }
    },
)

private fun base64Url(bytes: ByteArray): String = Base64.getUrlEncoder().withoutPadding().encodeToString(bytes)
