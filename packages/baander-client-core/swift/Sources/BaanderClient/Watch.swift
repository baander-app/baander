import BaanderClientCore

/// The values of a state: the present one, then every change, until the failure that ends it.
public struct Watch<Value: Sendable>: AsyncSequence, Sendable {
    let values: AsyncThrowingStream<Value, any Error>
    let state: WatchedState

    public func makeAsyncIterator() -> AsyncThrowingStream<Value, any Error>.Iterator { values.makeAsyncIterator() }

    /// A screen that is hidden reads nothing again before it is shown.
    @MainActor public func setShown(_ shown: Bool) { state.tell(shown ? BAANDER_SHOW : BAANDER_HIDE) }
    /// While held nothing changes under a person's edits or a write of the screen.
    @MainActor public func setHeld(_ held: Bool) { state.tell(held ? BAANDER_HOLD : BAANDER_RELEASE) }
    @MainActor public func refresh() { state.tell(BAANDER_REFRESH) }
    /// Reads the next part of a list too.
    @MainActor public func more() { state.tell(BAANDER_MORE) }
    /// Reads again after a failure and says so.
    @MainActor public func retry() { state.tell(BAANDER_RETRY) }
}

/// What tells the core about the screen of one watch.
@MainActor
final class WatchedState {
    var tell: (Int) -> Void = { _ in }
}
