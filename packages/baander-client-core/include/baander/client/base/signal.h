#pragma once

#include <algorithm>
#include <cstddef>
#include <functional>
#include <memory>
#include <type_traits>
#include <utility>
#include <vector>

namespace baander::client {

/** Ends one listener's connection when it goes. */
class Connection
{
public:
    Connection() = default;
    explicit Connection(std::function<void()> disconnect) : disconnect_(std::move(disconnect)) {}
    ~Connection() { disconnect(); }
    Connection(Connection &&other) noexcept : disconnect_(std::exchange(other.disconnect_, nullptr)) {}
    Connection &operator=(Connection &&other) noexcept
    {
        if (this == &other) return *this;
        disconnect();
        disconnect_ = std::exchange(other.disconnect_, nullptr);
        return *this;
    }

    void disconnect()
    {
        if (const auto disconnect = std::exchange(disconnect_, nullptr)) disconnect();
    }

private:
    std::function<void()> disconnect_;
};

/**
 * Calls its listeners in the order they connected. A listener may connect, disconnect itself or
 * another one, and delete the sender: a listener that is gone is not called, and one that connects
 * during a call hears the next one.
 */
template<class... Arguments>
class Signal
{
public:
    using Listener = std::function<void(Arguments...)>;

    Signal() = default;
    ~Signal() { listeners_->clear(); }
    Signal(const Signal &) = delete;
    Signal &operator=(const Signal &) = delete;

    [[nodiscard]] Connection connect(Listener listener)
    {
        auto entry = std::make_shared<Listener>(std::move(listener));
        listeners_->push_back(entry);
        return Connection([listeners = std::weak_ptr(listeners_), entry = std::weak_ptr(entry)] {
            const auto alive = listeners.lock();
            if (alive) std::erase_if(*alive, [&](const auto &other) { return other == entry.lock(); });
        });
    }

    void operator()(Arguments... arguments) const
    {
        const auto listeners = listeners_;
        const std::vector<std::shared_ptr<Listener>> called = *listeners;
        for (const auto &listener : called) {
            if (std::ranges::find(*listeners, listener) != listeners->end()) (*listener)(arguments...);
        }
    }

private:
    std::shared_ptr<std::vector<std::shared_ptr<Listener>>> listeners_ =
        std::make_shared<std::vector<std::shared_ptr<Listener>>>();
};

/** Sets a field and tells of it when the value is another one. */
template<class Value>
void change(Value &field, const std::type_identity_t<Value> &value, const Signal<> &changed)
{
    if (field == value) return;
    field = value;
    changed();
}

} // namespace baander::client
