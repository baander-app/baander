#ifndef BAANDER_DISC_PROTOCOL_H
#define BAANDER_DISC_PROTOCOL_H

#include <unistd.h>

#include <cerrno>
#include <cstdio>
#include <string>
#include <string_view>

namespace baander::disc {

inline std::string jsonString(std::string_view value)
{
    std::string out = "\"";
    for (unsigned char c : value) {
        if (c == '"' || c == '\\') {
            out += '\\';
            out += static_cast<char>(c);
        } else if (c < 0x20) {
            char escaped[8];
            std::snprintf(escaped, sizeof(escaped), "\\u%04x", c);
            out += escaped;
        } else {
            out += static_cast<char>(c);
        }
    }
    return out + "\"";
}

/* Writes one protocol message: a JSON line followed by its payload bytes. */
class Output {
public:
    explicit Output(int fd) : fd_(fd) {}

    bool send(const std::string &json, const std::string &payload = {})
    {
        std::string message = json;
        message += '\n';
        message += payload;
        std::size_t written = 0;
        while (written < message.size()) {
            const ssize_t result = write(fd_, message.data() + written, message.size() - written);
            if (result < 0 && errno == EINTR) continue;
            if (result <= 0) return false;
            written += static_cast<std::size_t>(result);
        }
        return true;
    }

private:
    int fd_;
};

} // namespace baander::disc

#endif
