import BaanderClientCore
import Foundation

/// The core calls its app on the thread that runs the client, which here is the main one. The functions
/// are formed outside the main actor, because the compiler otherwise adds a check of its own to each.
nonisolated func callbacks() -> baander_platform {
    var platform = baander_platform()
    platform.size = MemoryLayout<baander_platform>.size
    platform.release = { context in
        guard let context else { return }
        Unmanaged<Core>.fromOpaque(context).release()
    }
    platform.event = { context, event in
        guard let event = event?.pointee else { return }
        let json = Data(event.json)
        let result: Result<Core.Value, ClientFailure> = event.failed != 0
            ? .failure(ClientFailure(json: json))
            : .success(Core.Value(json: json, body: Data(event.body), bodyType: String(event.body_type)))
        let id = event.id
        on(context) { $0.received(id, result) }
    }
    platform.log = { context, line in
        let line = String(line)
        on(context) { $0.services.log(line) }
    }

    platform.monotonic_ms = { context in on(context) { $0.monotonicMilliseconds } }
    platform.wall_ms = { _ in Int64((Date().timeIntervalSince1970 * 1000).rounded(.down)) }
    platform.random_bytes = { _, bytes, count in
        guard let bytes else { return }
        var generator = SystemRandomNumberGenerator()
        for offset in 0..<count { bytes.storeBytes(of: UInt8.random(in: .min ... .max, using: &generator), toByteOffset: offset, as: UInt8.self) }
    }
    platform.wake_at = { context, time in on(context) { $0.wake(at: time) } }

    platform.http_start = { context, id, details in
        guard let details = details?.pointee else { return }
        let headers = UnsafeBufferPointer(start: details.headers, count: details.header_count)
        let request = HTTPRequest(
            id: id,
            method: String(details.method),
            url: String(details.url),
            headers: headers.map { HTTPHeader(String($0.name), String($0.value)) },
            body: Data(details.body),
            followsRedirects: details.follow_redirects != 0,
            inactivityTimeout: details.inactivity_timeout_ms > 0 ? .milliseconds(details.inactivity_timeout_ms) : nil
        )
        let buffer = details.buffer
        on(context) { $0.start(request, filling: buffer) }
    }
    platform.http_cancel = { context, id in on(context) { $0.cancelRequest(id) } }
    platform.http_receive = { context, id, intoBuffer in on(context) { $0.receive(id, intoBuffer: intoBuffer != 0) } }

    platform.socket_open = { context, id, details in
        guard let details = details?.pointee else { return }
        let request = SocketRequest(id: id, url: String(details.url), origin: String(details.origin), maximumMessageSize: details.maximum_message)
        on(context) { $0.services.networking.open(request, events: SocketEvents(core: $0, id: id)) }
    }
    platform.socket_send = { context, id, text in
        let text = String(text)
        return on(context) { $0.services.networking.send(text, on: id) ? 1 : 0 }
    }
    platform.socket_close = { context, id in on(context) { $0.services.networking.close(id) } }

    platform.storage_read = { context, name, output in
        let name = String(name)
        return answer(output) { () throws(ServiceError) in try on(context) { core throws(ServiceError) in try core.services.storage.read(name) } }
    }
    platform.storage_write = { context, name, bytes, output in
        let name = String(name), data = Data(bytes)
        return answer(output) { () throws(ServiceError) in
            try on(context) { core throws(ServiceError) in try core.services.storage.write(data, to: name) }
            return Data()
        }
    }
    platform.storage_remove = { context, name, output in
        let name = String(name)
        return answer(output) { () throws(ServiceError) in
            try on(context) { core throws(ServiceError) in try core.services.storage.remove(name) }
            return Data()
        }
    }
    platform.storage_list = { context, prefix, output in
        let prefix = String(prefix)
        let names = on(context) { $0.services.storage.names(beginningWith: prefix) }
        write(Data(names.map { $0 + "\n" }.joined().utf8), to: output)
    }

    platform.key_store_state = { context, store, output in
        write(encoded(on(context) { $0.services.keyStores[Int(store)].state }), to: output)
    }
    platform.key_create = { context, store, name, key, output in
        let name = String(name)
        return answer(output) { () throws(ServiceError) in
            try on(context) { core throws(ServiceError) in core.open(try core.services.keyStores[Int(store)].create(name), as: key) }
        }
    }
    platform.key_load = { context, store, name, key, output in
        let name = String(name)
        return answer(output) { () throws(ServiceError) in
            try on(context) { core throws(ServiceError) in
                guard let loaded = try core.services.keyStores[Int(store)].load(name) else { return nil }
                return core.open(loaded, as: key)
            }
        }
    }
    platform.key_sign = { context, key, input, output in
        let input = Data(input)
        return answer(output) { () throws(ServiceError) in
            try on(context) { core throws(ServiceError) in
                guard let opened = core.key(key) else { throw ServiceError("The key is not open.") }
                return try opened.signature(for: input)
            }
        }
    }
    platform.key_close = { context, key in on(context) { $0.closeKey(key) } }
    platform.key_remove = { context, store, name, output in
        let name = String(name)
        return answer(output) { () throws(ServiceError) in
            try on(context) { core throws(ServiceError) in try core.services.keyStores[Int(store)].remove(name) }
            return Data()
        }
    }
    platform.measure_loudness = { context, id, url in
        let address = String(url)
        on(context) { $0.measure(address, as: id) }
    }
    return platform
}

nonisolated func pinHasher() -> baander_pin_hasher {
    var hasher = baander_pin_hasher()
    hasher.size = MemoryLayout<baander_pin_hasher>.size
    hasher.argon2id = { context, pin, output in
        guard let pin = pin?.pointee else { return Int32(BAANDER_FAILED) }
        let digits = Data(pin.digits), salt = Data(pin.salt), count = pin.hash_size
        let cost = Argon2Cost(memoryKiB: Int(pin.memory_kib), iterations: Int(pin.iterations), lanes: Int(pin.lanes))
        return answer(output) { () throws(ServiceError) in
            try on(context) { core throws(ServiceError) in
                guard let pins = core.pins else { throw ServiceError("This app has no PINs.") }
                return try pins.argon2id(digits, salt: salt, cost: cost, count: count)
            }
        }
    }
    return hasher
}

func on<Answer: Sendable, Failure: Error>(
    _ context: UnsafeMutableRawPointer?, _ body: @MainActor (Core) throws(Failure) -> Answer
) throws(Failure) -> Answer {
    guard let context else { preconditionFailure("The client core passed no context.") }
    let address = UInt(bitPattern: context)
    let result: Result<Answer, Failure> = MainActor.assumeIsolated {
        guard let context = UnsafeRawPointer(bitPattern: address) else { preconditionFailure("The client core passed no context.") }
        do throws(Failure) {
            return .success(try body(Unmanaged<Core>.fromOpaque(context).takeUnretainedValue()))
        } catch {
            return .failure(error)
        }
    }
    return try result.get()
}

/// Nil means that there is no such entry or key.
func answer(_ output: OpaquePointer?, _ body: () throws(ServiceError) -> Data?) -> Int32 {
    do {
        guard let data = try body() else { return Int32(BAANDER_MISSING) }
        write(data, to: output)
        return Int32(BAANDER_DONE)
    } catch {
        write(Data(error.reason.utf8), to: output)
        return Int32(BAANDER_FAILED)
    }
}

private func write(_ data: Data, to output: OpaquePointer?) {
    data.withBytes { baander_output_write(output, $0) }
}
