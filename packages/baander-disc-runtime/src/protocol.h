#ifndef BAANDER_DISC_PROTOCOL_H
#define BAANDER_DISC_PROTOCOL_H

#include <unistd.h>

#include <cerrno>
#include <cstddef>
#include <cstdio>
#include <string>
#include <string_view>

namespace baander::disc {

/* The largest payload of one "cell" message. */
constexpr std::size_t CellChunkLimit = 1024U * 1024U;

/* Adds one read unit of a cell to the chunk being collected; flush sends the
 * chunk and empties it. The chunk goes out before a unit that would take it past
 * CellChunkLimit and as soon as it reaches the limit, so a chunk holds whole
 * units and at most CellChunkLimit bytes. */
template <typename Flush>
void appendCellUnit(std::string &chunk, const void *unit, std::size_t length, Flush flush)
{
    if (chunk.size() + length > CellChunkLimit) flush();
    chunk.append(static_cast<const char *>(unit), length);
    if (chunk.size() >= CellChunkLimit) flush();
}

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
