#include "platform.h"

#include "java.h"

#include <cstring>
#include <vector>

namespace baander::jni {

baander_platform platformOf(jobject context)
{
    baander_platform platform{};
    platform.size = sizeof(platform);
    platform.context = context;
    platform.release = [](void *app) { environment()->DeleteGlobalRef(static_cast<jobject>(app)); };
    platform.event = [](void *app, const baander_event *event) {
        const Call call(app);
        call.tell(methods.event, jlong{event->id}, jboolean{event->failed != 0}, call.bytes(event->json), call.bytes(event->body),
                  call.bytes(event->body_type));
    };
    platform.log = [](void *app, baander_bytes line) {
        const Call call(app);
        call.tell(methods.log, call.bytes(line));
    };

    platform.monotonic_ms = [](void *app) { return Call(app).integer(methods.monotonicMillis); };
    platform.wall_ms = [](void *app) { return Call(app).integer(methods.wallMillis); };
    platform.random_bytes = [](void *app, void *to, std::size_t count) {
        const Call call(app);
        const auto bytes = static_cast<jbyteArray>(call.get(methods.randomBytes, static_cast<jint>(count)));
        // The core has no way to hear of it, and keys made of zeros are no keys.
        if (bytes == nullptr) call.env()->FatalError("The app has no random bytes.");
        std::memcpy(to, text(call.env(), bytes).data(), count);
    };
    platform.wake_at = [](void *app, std::int64_t time) { Call(app).tell(methods.wakeAt, jlong{time}); };

    platform.http_start = [](void *app, std::int64_t request, const baander_http_request *details) {
        const Call call(app);
        std::vector<baander_bytes> headers;
        for (std::size_t i = 0; i < details->header_count; ++i) {
            headers.insert(headers.end(), {details->headers[i].name, details->headers[i].value});
        }
        call.tell(methods.httpStart, jlong{request}, call.bytes(details->method), call.bytes(details->url), call.bytes(headers),
                  call.bytes(details->body), jboolean{details->follow_redirects != 0}, jlong{details->inactivity_timeout_ms},
                  jlong{details->buffer});
    };
    platform.http_cancel = [](void *app, std::int64_t request) { Call(app).tell(methods.httpCancel, jlong{request}); };
    platform.http_receive = [](void *app, std::int64_t request, std::int32_t intoBuffer) {
        Call(app).tell(methods.httpReceive, jlong{request}, jboolean{intoBuffer != 0});
    };

    platform.socket_open = [](void *app, std::int64_t socket, const baander_socket_request *details) {
        const Call call(app);
        call.tell(methods.socketOpen, jlong{socket}, call.bytes(details->url), call.bytes(details->origin),
                  static_cast<jlong>(details->maximum_message));
    };
    platform.socket_send = [](void *app, std::int64_t socket, baander_bytes text) {
        const Call call(app);
        return std::int32_t{call.ask(methods.socketSend, jlong{socket}, call.bytes(text))};
    };
    platform.socket_close = [](void *app, std::int64_t socket) { Call(app).tell(methods.socketClose, jlong{socket}); };

    platform.storage_read = [](void *app, baander_bytes name, baander_output *output) {
        const Call call(app);
        return call.answer(output, methods.storageRead, call.bytes(name));
    };
    platform.storage_write = [](void *app, baander_bytes name, baander_bytes bytes, baander_output *output) {
        const Call call(app);
        return call.carryOut(output, methods.storageWrite, call.bytes(name), call.bytes(bytes));
    };
    platform.storage_remove = [](void *app, baander_bytes name, baander_output *output) {
        const Call call(app);
        return call.carryOut(output, methods.storageRemove, call.bytes(name));
    };
    platform.storage_list = [](void *app, baander_bytes prefix, baander_output *output) {
        const Call call(app);
        const auto names = static_cast<jbyteArray>(call.get(methods.storageList, call.bytes(prefix)));
        if (names != nullptr) baander_output_write(output, bytesOf(text(call.env(), names)));
    };

    platform.key_store_state = [](void *app, std::int32_t store, baander_output *output) {
        const Call call(app);
        const auto state = static_cast<jbyteArray>(call.get(methods.keyStoreState, jint{store}));
        if (state != nullptr) baander_output_write(output, bytesOf(text(call.env(), state)));
    };
    platform.key_create = [](void *app, std::int32_t store, baander_bytes name, std::int64_t key, baander_output *output) {
        const Call call(app);
        return call.answer(output, methods.keyCreate, jint{store}, call.bytes(name), jlong{key});
    };
    platform.key_load = [](void *app, std::int32_t store, baander_bytes name, std::int64_t key, baander_output *output) {
        const Call call(app);
        return call.answer(output, methods.keyLoad, jint{store}, call.bytes(name), jlong{key});
    };
    platform.key_sign = [](void *app, std::int64_t key, baander_bytes input, baander_output *output) {
        const Call call(app);
        return call.answer(output, methods.keySign, jlong{key}, call.bytes(input));
    };
    platform.key_close = [](void *app, std::int64_t key) { Call(app).tell(methods.keyClose, jlong{key}); };
    platform.key_remove = [](void *app, std::int32_t store, baander_bytes name, baander_output *output) {
        const Call call(app);
        return call.carryOut(output, methods.keyRemove, jint{store}, call.bytes(name));
    };
    platform.measure_loudness = [](void *app, std::int64_t measurement, baander_bytes url) {
        const Call call(app);
        call.tell(methods.measureLoudness, jlong{measurement}, call.bytes(url));
    };
    return platform;
}

baander_pin_hasher pinHasher()
{
    baander_pin_hasher hasher{};
    hasher.size = sizeof(hasher);
    hasher.argon2id = [](void *app, const baander_pin *pin, baander_output *output) {
        const Call call(app);
        return call.answer(output, methods.argon2id, call.bytes(pin->digits), call.bytes(pin->salt), jint{pin->memory_kib},
                           jint{pin->iterations}, jint{pin->lanes}, static_cast<jint>(pin->hash_size));
    };
    return hasher;
}

} // namespace baander::jni
