#ifndef BAANDER_DISC_SPU_H
#define BAANDER_DISC_SPU_H

#include <dvdread/nav_types.h>

#include <algorithm>
#include <array>
#include <cstddef>
#include <cstdint>
#include <iterator>
#include <optional>
#include <vector>

namespace baander::disc {

/* A decoded DVD subpicture: two-bit pixel codes over the display area, with the
 * colour-lookup indices and contrasts that SET_COLOR and SET_CONTR assign to codes
 * 0 to 3. Coordinates are inclusive frame coordinates. */
struct Subpicture {
    int x = 0;
    int y = 0;
    int width = 0;
    int height = 0;
    std::array<std::uint8_t, 4> colour{};
    std::array<std::uint8_t, 4> contrast{};
    std::vector<std::uint8_t> codes;
    bool forced = false;
};

class NibbleReader {
public:
    NibbleReader(const std::uint8_t *data, std::size_t end, std::size_t offset)
        : data_(data), end_(end), position_(offset * 2) {}

    std::optional<unsigned> next()
    {
        if (position_ / 2 >= end_) return std::nullopt;
        const std::uint8_t byte = data_[position_ / 2];
        const unsigned value = position_ % 2 == 0 ? byte >> 4 : byte & 0x0f;
        ++position_;
        return value;
    }

    void alignToByte() { position_ += position_ % 2; }

private:
    const std::uint8_t *data_;
    std::size_t end_;
    std::size_t position_;
};

/* Run-length codes are 4, 8, 12 or 16 bits long. The leading zero nibbles select
 * the length and a 16-bit code with a zero count fills the rest of the line. */
inline bool decodeField(const std::uint8_t *data, std::size_t end, std::size_t offset,
                        int width, int firstLine, int height, std::vector<std::uint8_t> &codes)
{
    NibbleReader reader(data, end, offset);
    for (int line = firstLine; line < height; line += 2) {
        int x = 0;
        while (x < width) {
            unsigned code = 0;
            int nibbles = 0;
            do {
                const auto nibble = reader.next();
                if (!nibble) return false;
                code = (code << 4) | *nibble;
                ++nibbles;
            } while (code < (1U << (2 * nibbles)) && nibbles < 4);
            int run = static_cast<int>(code >> 2);
            if (run == 0) run = width - x;
            const auto pixel = static_cast<std::uint8_t>(code & 3);
            run = run > width - x ? width - x : run;
            for (int i = 0; i < run; ++i) codes[static_cast<std::size_t>(line) * width + x + i] = pixel;
            x += run;
        }
        reader.alignToByte();
    }
    return true;
}

/* Decodes one complete subpicture unit. The display control sequence table is
 * followed until its last sequence. Only the first sequence that starts display
 * determines the image; later sequences that stop display leave it decoded. */
inline std::optional<Subpicture> decodeSubpicture(const std::vector<std::uint8_t> &unit)
{
    if (unit.size() < 4) return std::nullopt;
    const std::size_t size = (static_cast<std::size_t>(unit[0]) << 8) | unit[1];
    const std::size_t controlOffset = (static_cast<std::size_t>(unit[2]) << 8) | unit[3];
    if (size != unit.size() || controlOffset < 4 || controlOffset >= size) return std::nullopt;

    Subpicture picture;
    std::size_t topField = 0, bottomField = 0;
    int x1 = -1, x2 = -1, y1 = -1, y2 = -1;
    std::size_t sequence = controlOffset;
    for (int guard = 0; guard < 64; ++guard) {
        if (sequence + 4 > size) return std::nullopt;
        const std::size_t next = (static_cast<std::size_t>(unit[sequence + 2]) << 8) | unit[sequence + 3];
        std::size_t command = sequence + 4;
        bool ended = false;
        while (!ended) {
            if (command >= size) return std::nullopt;
            switch (unit[command]) {
            case 0x00: picture.forced = true; ++command; break;
            case 0x01: case 0x02: ++command; break;
            case 0x03:
                if (command + 3 > size) return std::nullopt;
                picture.colour = {static_cast<std::uint8_t>(unit[command + 2] & 0x0f),
                                  static_cast<std::uint8_t>(unit[command + 2] >> 4),
                                  static_cast<std::uint8_t>(unit[command + 1] & 0x0f),
                                  static_cast<std::uint8_t>(unit[command + 1] >> 4)};
                command += 3;
                break;
            case 0x04:
                if (command + 3 > size) return std::nullopt;
                picture.contrast = {static_cast<std::uint8_t>(unit[command + 2] & 0x0f),
                                    static_cast<std::uint8_t>(unit[command + 2] >> 4),
                                    static_cast<std::uint8_t>(unit[command + 1] & 0x0f),
                                    static_cast<std::uint8_t>(unit[command + 1] >> 4)};
                command += 3;
                break;
            case 0x05:
                if (command + 7 > size) return std::nullopt;
                x1 = (unit[command + 1] << 4) | (unit[command + 2] >> 4);
                x2 = ((unit[command + 2] & 0x0f) << 8) | unit[command + 3];
                y1 = (unit[command + 4] << 4) | (unit[command + 5] >> 4);
                y2 = ((unit[command + 5] & 0x0f) << 8) | unit[command + 6];
                command += 7;
                break;
            case 0x06:
                if (command + 5 > size) return std::nullopt;
                topField = (static_cast<std::size_t>(unit[command + 1]) << 8) | unit[command + 2];
                bottomField = (static_cast<std::size_t>(unit[command + 3]) << 8) | unit[command + 4];
                command += 5;
                break;
            case 0x07: {
                if (command + 3 > size) return std::nullopt;
                const std::size_t length = (static_cast<std::size_t>(unit[command + 1]) << 8) | unit[command + 2];
                if (length < 2) return std::nullopt;
                command += 1 + length;
                break;
            }
            case 0xff: ended = true; break;
            default: return std::nullopt;
            }
        }
        if (next == sequence) break;
        if (next <= sequence) return std::nullopt;
        sequence = next;
    }
    if (x1 < 0 || x2 < x1 || y2 < y1 || topField < 4 || bottomField < 4) return std::nullopt;
    if (topField >= controlOffset || bottomField >= controlOffset) return std::nullopt;
    picture.x = x1;
    picture.y = y1;
    picture.width = x2 - x1 + 1;
    picture.height = y2 - y1 + 1;
    if (picture.width > 1920 || picture.height > 1088) return std::nullopt;
    picture.codes.assign(static_cast<std::size_t>(picture.width) * picture.height, 0);
    if (!decodeField(unit.data(), controlOffset, topField, picture.width, 0, picture.height, picture.codes)
        || !decodeField(unit.data(), controlOffset, bottomField, picture.width, 1, picture.height, picture.codes)) {
        return std::nullopt;
    }
    return picture;
}

/* Collects private stream 1 payloads for one subpicture stream into complete units.
 * The first two bytes of a unit give its length. */
class SubpictureAssembler {
public:
    explicit SubpictureAssembler(std::size_t limit = 65536) : limit_(limit) {}

    void reset() { unit_.clear(); expected_ = 0; }

    /* Returns a complete unit when this payload finishes one. */
    std::optional<std::vector<std::uint8_t>> append(const std::uint8_t *payload, std::size_t length)
    {
        if (unit_.empty()) {
            if (length < 2) return std::nullopt;
            expected_ = (static_cast<std::size_t>(payload[0]) << 8) | payload[1];
            if (expected_ < 4 || expected_ > limit_) { reset(); return std::nullopt; }
        }
        unit_.insert(unit_.end(), payload, payload + length);
        if (unit_.size() < expected_) return std::nullopt;
        std::vector<std::uint8_t> complete(unit_.begin(), unit_.begin() + static_cast<std::ptrdiff_t>(expected_));
        reset();
        return complete;
    }

private:
    std::vector<std::uint8_t> unit_;
    std::size_t expected_ = 0;
    std::size_t limit_;
};

/* The colour entries of a button's colour group in the highlight information: one
 * for the selected state and one for the activated state. Colour group 0 leaves the
 * button without highlight colours. */
struct ButtonColours {
    std::uint32_t select = 0;
    std::uint32_t action = 0;
};

/* The number of buttons the highlight information defines, bounded by its table. */
inline int buttonCount(const pci_t &pci)
{
    if (!pci.hli.hl_gi.hli_ss) return 0;
    return std::min(pci.hli.hl_gi.btn_ns & 0x3f, static_cast<int>(std::size(pci.hli.btnit)));
}

inline ButtonColours buttonColours(const pci_t &pci, int button)
{
    if (button < 1 || button > buttonCount(pci)) return {};
    const unsigned group = pci.hli.btnit[button - 1].btn_coln;
    if (group == 0) return {};
    return {pci.hli.btn_colit.btn_coli[group - 1][0], pci.hli.btn_colit.btn_coli[group - 1][1]};
}

/* A direction key that selects a button with an auto action also activates it
 * inside libdvdnav. */
inline bool autoActivates(const pci_t &pci, int button)
{
    return button >= 1 && button <= buttonCount(pci) && pci.hli.btnit[button - 1].auto_action_mode != 0;
}

/* Calls visit(substream, payload, length) for every private stream 1 packet in a
 * 2048-byte program stream pack. */
template <typename Visit>
void forEachPrivateStream(const std::uint8_t *pack, std::size_t length, Visit visit)
{
    std::size_t position = 0;
    while (position + 6 <= length) {
        if (pack[position] != 0 || pack[position + 1] != 0 || pack[position + 2] != 1) return;
        const std::uint8_t id = pack[position + 3];
        if (id == 0xba) {
            if (position + 14 > length) return;
            position += 14 + (pack[position + 13] & 0x07);
            continue;
        }
        const std::size_t packet = (static_cast<std::size_t>(pack[position + 4]) << 8) | pack[position + 5];
        const std::size_t end = position + 6 + packet;
        if (end > length) return;
        if (id == 0xbd && packet >= 4) {
            const std::size_t header = position + 9 + pack[position + 8];
            if (header < end) visit(pack[header], pack + header + 1, end - header - 1);
        }
        position = end;
    }
}

} // namespace baander::disc

#endif
