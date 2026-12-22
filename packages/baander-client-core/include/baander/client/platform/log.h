#pragma once

#include <string_view>

namespace baander::client {

/** The app's log. A line never holds a token, a key, a PIN or a signed address. */
class Log
{
public:
    virtual ~Log() = default;

    virtual void warning(std::string_view line) = 0;
};

} // namespace baander::client
