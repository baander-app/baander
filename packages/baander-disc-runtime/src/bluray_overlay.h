#ifndef BAANDER_DISC_BLURAY_OVERLAY_H
#define BAANDER_DISC_BLURAY_OVERLAY_H

#include "overlay.h"

#include <libbluray/overlay.h>

#include <algorithm>
#include <array>
#include <cstdint>
#include <string>
#include <vector>

namespace baander::disc {

constexpr int PlaneLimit = 4096;
constexpr std::size_t ButtonLimit = 63;
constexpr std::uint8_t TransparentIndex = 0xff;

/* Converts a graphics palette entry with the limited-range BT.709 matrix for
 * high-definition planes and BT.601 otherwise. T is straight alpha. */
inline Rgba paletteColour(const BD_PG_PALETTE_ENTRY &entry, bool highDefinition)
{
    const double y = 1.164 * (static_cast<int>(entry.Y) - 16);
    const double cr = static_cast<int>(entry.Cr) - 128;
    const double cb = static_cast<int>(entry.Cb) - 128;
    const auto clamp = [](double value) {
        return static_cast<std::uint8_t>(std::clamp(value + 0.5, 0.0, 255.0));
    };
    if (highDefinition) {
        return {clamp(y + 1.793 * cr), clamp(y - 0.213 * cb - 0.533 * cr), clamp(y + 2.112 * cb), entry.T};
    }
    return {clamp(y + 1.596 * cr), clamp(y - 0.813 * cr - 0.391 * cb), clamp(y + 2.018 * cb), entry.T};
}

/* An inclusive rectangle in plane coordinates. */
struct Area {
    int x1 = 0, y1 = 0, x2 = -1, y2 = -1;

    bool operator==(const Area &) const = default;
};

/* Encodes 8-bit palette indices as an indexed PNG whose tRNS chunk carries each
 * entry's alpha. Returns an empty string on failure. */
inline std::string encodeIndexedPng(int width, int height, const std::vector<std::uint8_t> &indices,
                                    const std::array<Rgba, 256> &colours)
{
    std::string raw;
    raw.reserve(static_cast<std::size_t>(height) * (1 + static_cast<std::size_t>(width)));
    for (int y = 0; y < height; ++y) {
        raw.push_back('\0');
        raw.append(reinterpret_cast<const char *>(indices.data()) + static_cast<std::size_t>(y) * width,
                   static_cast<std::size_t>(width));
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
    header += std::string("\x08\x03\x00\x00\x00", 5);
    std::string palette, alpha;
    for (const Rgba &colour : colours) {
        palette += static_cast<char>(colour.r);
        palette += static_cast<char>(colour.g);
        palette += static_cast<char>(colour.b);
        alpha += static_cast<char>(colour.a);
    }
    std::string png("\x89PNG\r\n\x1a\n", 8);
    appendChunk(png, "IHDR", header);
    appendChunk(png, "PLTE", palette);
    appendChunk(png, "tRNS", alpha);
    appendChunk(png, "IDAT", compressed);
    appendChunk(png, "IEND", {});
    return png;
}

inline bool fitsPlane(int planeWidth, int planeHeight, int x, int y, int width, int height)
{
    return x >= 0 && y >= 0 && width >= 0 && height >= 0 && x <= planeWidth && y <= planeHeight
        && width <= planeWidth - x && height <= planeHeight - y;
}

/* The interactive graphics plane of an HDMV menu: palette indices composed from
 * libbluray's object draws. Each visible object draw marks a button area keyed by
 * its top-left corner, because HDMV draws every state of a button at the button's
 * position and every graphic on a page belongs to a button. */
class IndexedPlane {
public:
    bool initialize(int width, int height)
    {
        if (width <= 0 || height <= 0 || width > PlaneLimit || height > PlaneLimit) return false;
        width_ = width;
        height_ = height;
        pixels_.assign(static_cast<std::size_t>(width) * height, TransparentIndex);
        buttons_.clear();
        return true;
    }

    void close()
    {
        width_ = height_ = 0;
        pixels_.clear();
        buttons_.clear();
    }

    bool ready() const { return width_ > 0; }
    int width() const { return width_; }
    int height() const { return height_; }
    const std::vector<Area> &buttons() const { return buttons_; }

    void clear()
    {
        std::fill(pixels_.begin(), pixels_.end(), TransparentIndex);
        buttons_.clear();
    }

    void setPalette(const BD_PG_PALETTE_ENTRY *entries) { std::copy_n(entries, palette_.size(), palette_.begin()); }

    /* Decodes libbluray's run-length bitmap, whose rows each end with a zero-length run.
     * Without a width every run would end a row, and the loop would read as many runs
     * as the disc's crop height names, whatever the object holds. */
    bool draw(int x, int y, int width, int height, const BD_PG_RLE_ELEM *runs)
    {
        if (!ready() || !runs || width == 0 || !fitsPlane(width_, height_, x, y, width, height)) return false;
        bool shown = false;
        for (int row = 0, column = 0; row < height; ++runs) {
            if (runs->len == 0) {
                if (column != width) return false;
                column = 0;
                ++row;
                continue;
            }
            if (runs->len > width - column || runs->color > 0xff) return false;
            const auto index = static_cast<std::uint8_t>(runs->color);
            std::fill_n(pixels_.begin() + static_cast<std::ptrdiff_t>((y + row) * width_ + x + column), runs->len, index);
            shown = shown || visibleIndex(index);
            column += runs->len;
        }
        if (shown && width > 0 && height > 0) markButton({x, y, x + width - 1, y + height - 1});
        return true;
    }

    bool wipe(int x, int y, int width, int height)
    {
        if (!ready() || !fitsPlane(width_, height_, x, y, width, height)) return false;
        for (int row = y; row < y + height; ++row) {
            std::fill_n(pixels_.begin() + static_cast<std::ptrdiff_t>(row * width_ + x), width, TransparentIndex);
        }
        std::erase_if(buttons_, [&](const Area &area) {
            return area.x1 >= x && area.x1 < x + width && area.y1 >= y && area.y1 < y + height;
        });
        return true;
    }

    bool visible() const
    {
        return std::any_of(pixels_.begin(), pixels_.end(), [this](std::uint8_t index) { return visibleIndex(index); });
    }

    std::string png() const
    {
        std::array<Rgba, 256> colours{};
        for (std::size_t index = 0; index < colours.size(); ++index) {
            colours[index] = paletteColour(palette_[index], height_ > 576);
        }
        colours[TransparentIndex] = {};
        return encodeIndexedPng(width_, height_, pixels_, colours);
    }

private:
    int width_ = 0, height_ = 0;
    std::vector<std::uint8_t> pixels_;
    std::array<BD_PG_PALETTE_ENTRY, 256> palette_{};
    std::vector<Area> buttons_;

    bool visibleIndex(std::uint8_t index) const { return index != TransparentIndex && palette_[index].T != 0; }

    void markButton(const Area &area)
    {
        const auto existing = std::find_if(buttons_.begin(), buttons_.end(), [&](const Area &button) {
            return button.x1 == area.x1 && button.y1 == area.y1;
        });
        if (existing != buttons_.end()) {
            existing->x2 = std::max(existing->x2, area.x2);
            existing->y2 = std::max(existing->y2, area.y2);
        } else if (buttons_.size() < ButtonLimit) {
            buttons_.push_back(area);
        }
    }
};

/* The graphics plane of a BD-J title, drawn by the title's Java code as straight
 * alpha ARGB words. */
class ArgbPlane {
public:
    bool initialize(int width, int height)
    {
        if (width <= 0 || height <= 0 || width > PlaneLimit || height > PlaneLimit) return false;
        width_ = width;
        height_ = height;
        pixels_.assign(static_cast<std::size_t>(width) * height, 0);
        return true;
    }

    void close()
    {
        width_ = height_ = 0;
        pixels_.clear();
    }

    bool ready() const { return width_ > 0; }
    int width() const { return width_; }
    int height() const { return height_; }

    bool draw(int x, int y, int width, int height, int stride, const std::uint32_t *argb)
    {
        if (!ready() || !argb || stride < width || !fitsPlane(width_, height_, x, y, width, height)) return false;
        for (int row = 0; row < height; ++row) {
            std::copy_n(argb + static_cast<std::size_t>(row) * stride, width,
                        pixels_.begin() + static_cast<std::ptrdiff_t>((y + row) * width_ + x));
        }
        return true;
    }

    bool visible() const
    {
        return std::any_of(pixels_.begin(), pixels_.end(), [](std::uint32_t pixel) { return (pixel >> 24) != 0; });
    }

    std::string png() const
    {
        std::vector<Rgba> rgba(pixels_.size());
        std::transform(pixels_.begin(), pixels_.end(), rgba.begin(), [](std::uint32_t pixel) {
            return Rgba{static_cast<std::uint8_t>(pixel >> 16), static_cast<std::uint8_t>(pixel >> 8),
                        static_cast<std::uint8_t>(pixel), static_cast<std::uint8_t>(pixel >> 24)};
        });
        return encodePng(width_, height_, rgba);
    }

private:
    int width_ = 0, height_ = 0;
    std::vector<std::uint32_t> pixels_;
};

} // namespace baander::disc

#endif
