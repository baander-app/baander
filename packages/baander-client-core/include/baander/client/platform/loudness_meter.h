#pragma once

#include "baander/client/media/loudness.h"

#include <functional>
#include <optional>
#include <string>

namespace baander::client {

/** Decodes media and measures it with measureLoudness(), away from the loop's thread. */
class LoudnessMeter
{
public:
    using Callback = std::function<void(std::optional<Loudness>)>;

    virtual ~LoudnessMeter() = default;

    /**
     * Measures one after the other. The callback runs on the loop's thread and never inside measure();
     * it gets nothing for media that cannot be decoded. The address may be signed, so it goes into no log.
     */
    virtual void measure(std::string url, Callback done) = 0;
};

} // namespace baander::client
