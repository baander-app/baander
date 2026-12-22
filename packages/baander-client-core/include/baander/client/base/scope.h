#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"

#include <memory>
#include <utility>
#include <vector>

namespace baander::client {

/**
 * The life of the object that owns it, as its callbacks see it. A callback made through the scope
 * does nothing once the scope has ended, so an answer may outlive the object that asked. Declare it
 * as the last member, so that it ends before the members its callbacks use.
 */
class Scope
{
public:
    Scope() = default;
    Scope(const Scope &) = delete;
    Scope &operator=(const Scope &) = delete;

    /** Ends every callback made so far and starts a new life: their answers are of the past. */
    void restart()
    {
        connections_.clear();
        life_ = std::make_shared<bool>();
    }

    template<class Function>
    auto callback(Function function) const
    {
        return [life = std::weak_ptr(life_), function = std::move(function)]<class... Arguments>(Arguments &&...arguments) mutable {
            if (!life.expired()) function(std::forward<Arguments>(arguments)...);
        };
    }

    template<class... Arguments, class Function>
    void connect(Signal<Arguments...> &signal, Function function)
    {
        connections_.push_back(signal.connect(callback(std::move(function))));
    }

    template<class Function>
    void post(Loop &loop, Function function) const
    {
        loop.post(callback(std::move(function)));
    }

private:
    std::shared_ptr<bool> life_ = std::make_shared<bool>();
    std::vector<Connection> connections_;
};

} // namespace baander::client
