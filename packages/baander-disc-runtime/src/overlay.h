#ifndef BAANDER_DISC_OVERLAY_H
#define BAANDER_DISC_OVERLAY_H

#include "spu.h"

#include <zlib.h>

#include <algorithm>
#include <array>
#include <cstdint>
#include <string>
#include <vector>

namespace baander::disc {

struct Rgba {
    std::uint8_t r = 0, g = 0, b = 0, a = 0;

    friend bool operator==(const Rgba &, const Rgba &) = default;
};

/* Colour-lookup entries hold 8-bit Y, Cr and Cb in bits 16-23, 8-15 and 0-7.
 * Conversion uses the BT.601 limited-range matrix. */
inline Rgba lookupColour(std::uint32_t entry, std::uint8_t contrast)
{
    const double y = 1.164 * (static_cast<int>((entry >> 16) & 0xff) - 16);
    const double cr = static_cast<int>((entry >> 8) & 0xff) - 128;
    const double cb = static_cast<int>(entry & 0xff) - 128;
    const auto clamp = [](double value) {
        return static_cast<std::uint8_t>(std::clamp(value + 0.5, 0.0, 255.0));
    };
    return {clamp(y + 1.596 * cr), clamp(y - 0.813 * cr - 0.391 * cb), clamp(y + 2.018 * cb),
            static_cast<std::uint8_t>((contrast & 0x0f) * 17)};
}

struct Highlight {
    int button = 0;
    int x1 = 0, y1 = 0, x2 = -1, y2 = -1;
    std::uint32_t palette = 0;
};

/* Composes a subpicture over a transparent frame. Inside the highlighted button the
 * button colour entry replaces the subpicture's own codes: colour indices are in
 * bits 16-31 and contrasts in bits 0-15, four bits per pixel code. */
inline std::vector<Rgba> composeOverlay(int width, int height, const Subpicture *picture,
                                        const std::array<std::uint32_t, 16> &lookup,
                                        const Highlight &highlight)
{
    std::vector<Rgba> frame(static_cast<std::size_t>(width) * height);
    if (!picture) return frame;
    std::array<Rgba, 4> normal{}, selected{};
    for (int code = 0; code < 4; ++code) {
        normal[code] = lookupColour(lookup[picture->colour[code]], picture->contrast[code]);
        selected[code] = lookupColour(lookup[(highlight.palette >> (16 + 4 * code)) & 0x0f],
                                      static_cast<std::uint8_t>((highlight.palette >> (4 * code)) & 0x0f));
    }
    const bool hasHighlight = highlight.button > 0 && highlight.palette != 0;
    for (int row = 0; row < picture->height; ++row) {
        const int y = picture->y + row;
        if (y < 0 || y >= height) continue;
        for (int column = 0; column < picture->width; ++column) {
            const int x = picture->x + column;
            if (x < 0 || x >= width) continue;
            const auto code = picture->codes[static_cast<std::size_t>(row) * picture->width + column];
            const bool inside = hasHighlight && x >= highlight.x1 && x <= highlight.x2
                && y >= highlight.y1 && y <= highlight.y2;
            frame[static_cast<std::size_t>(y) * width + x] = inside ? selected[code] : normal[code];
        }
    }
    return frame;
}

inline void appendBigEndian(std::string &out, std::uint32_t value)
{
    for (int shift = 24; shift >= 0; shift -= 8) out.push_back(static_cast<char>((value >> shift) & 0xff));
}

inline void appendChunk(std::string &out, const char type[4], const std::string &data)
{
    appendBigEndian(out, static_cast<std::uint32_t>(data.size()));
    std::string body(type, 4);
    body += data;
    out += body;
    appendBigEndian(out, static_cast<std::uint32_t>(
        crc32(0L, reinterpret_cast<const Bytef *>(body.data()), static_cast<uInt>(body.size()))));
}

/* Encodes straight-alpha RGBA as an 8-bit PNG. Returns an empty string on failure. */
inline std::string encodePng(int width, int height, const std::vector<Rgba> &pixels)
{
    std::string raw;
    raw.reserve(static_cast<std::size_t>(height) * (1 + 4 * static_cast<std::size_t>(width)));
    for (int y = 0; y < height; ++y) {
        raw.push_back('\0');
        for (int x = 0; x < width; ++x) {
            const Rgba &pixel = pixels[static_cast<std::size_t>(y) * width + x];
            raw.push_back(static_cast<char>(pixel.r));
            raw.push_back(static_cast<char>(pixel.g));
            raw.push_back(static_cast<char>(pixel.b));
            raw.push_back(static_cast<char>(pixel.a));
        }
    }
    uLongf compressedLength = compressBound(static_cast<uLong>(raw.size()));
    std::string compressed(compressedLength, '\0');
    if (compress2(reinterpret_cast<Bytef *>(compressed.data()), &compressedLength,
                  reinterpret_cast<const Bytef *>(raw.data()), static_cast<uLong>(raw.size()), 6) != Z_OK) {
        return {};
    }
    compressed.resize(compressedLength);
    std::string header;
    appendBigEndian(header, static_cast<std::uint32_t>(width));
    appendBigEndian(header, static_cast<std::uint32_t>(height));
    header += std::string("\x08\x06\x00\x00\x00", 5);
    std::string png("\x89PNG\r\n\x1a\n", 8);
    appendChunk(png, "IHDR", header);
    appendChunk(png, "IDAT", compressed);
    appendChunk(png, "IEND", {});
    return png;
}

/* An empty select image means encoding failed. */
struct OverlayImages {
    std::string select;
    /* Empty when the action colours compose the same image as the select colours. */
    std::string action;
};

/* Encodes the overlay twice: with the highlighted button in its select colours, as
 * shown while the button is selected, and in its action colours, as shown when the
 * button is activated. */
inline OverlayImages encodeOverlayStates(int width, int height, const Subpicture *picture,
                                         const std::array<std::uint32_t, 16> &lookup,
                                         const Highlight &highlight, std::uint32_t actionPalette)
{
    const auto selected = composeOverlay(width, height, picture, lookup, highlight);
    Highlight activation = highlight;
    activation.palette = actionPalette;
    const auto activated = composeOverlay(width, height, picture, lookup, activation);
    OverlayImages images{encodePng(width, height, selected), {}};
    if (activated != selected) {
        images.action = encodePng(width, height, activated);
        if (images.action.empty()) images.select.clear();
    }
    return images;
}

} // namespace baander::disc

#endif
