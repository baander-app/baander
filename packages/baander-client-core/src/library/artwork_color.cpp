#include "baander/client/library/artwork_color.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <cstdint>
#include <numbers>
#include <optional>
#include <vector>

namespace baander::client {

namespace {

constexpr std::string_view kDigits = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz#$%*+,-.:;=?@[]^_{|}~";

/** The points that are looked at: enough for the few cosine waves that a BlurHash holds. */
constexpr int kColumns = 4;
constexpr int kRows = 3;

using Rgb = std::array<double, 3>;

std::optional<int> numberIn(std::string_view digits)
{
    int number = 0;
    for (const char digit : digits) {
        const auto value = kDigits.find(digit);
        if (value == std::string_view::npos) return {};
        number = number * static_cast<int>(kDigits.size()) + static_cast<int>(value);
    }
    return number;
}

double linear(int channel)
{
    const double value = channel / 255.0;
    return value <= 0.04045 ? value / 12.92 : std::pow((value + 0.055) / 1.055, 2.4);
}

int channel(double linear)
{
    const double value = std::clamp(linear, 0.0, 1.0);
    return static_cast<int>((value <= 0.0031308 ? value * 12.92 : 1.055 * std::pow(value, 1 / 2.4) - 0.055) * 255 + 0.5);
}

/** The strength of a wave: a sign and a square root in one of 19 steps. */
double wave(int step, double strongest)
{
    const double value = (step - 9) / 9.0;
    return std::copysign(value * value, value) * strongest;
}

} // namespace

std::string artworkColor(std::string_view blurhash)
{
    if (blurhash.size() < 6) return {};
    const auto size = numberIn(blurhash.substr(0, 1));
    const auto strongest = numberIn(blurhash.substr(1, 1));
    const auto average = numberIn(blurhash.substr(2, 4));
    if (!size || !strongest || !average) return {};
    const int columns = *size % 9 + 1;
    const int rows = *size / 9 + 1;
    if (blurhash.size() != static_cast<std::size_t>(4 + 2 * columns * rows)) return {};

    std::vector<Rgb> waves{{linear(*average >> 16 & 255), linear(*average >> 8 & 255), linear(*average & 255)}};
    for (std::size_t at = 6; at < blurhash.size(); at += 2) {
        const auto steps = numberIn(blurhash.substr(at, 2));
        if (!steps) return {};
        const double most = (*strongest + 1) / 166.0;
        waves.push_back({wave(*steps / 361, most), wave(*steps / 19 % 19, most), wave(*steps % 19, most)});
    }

    std::array<int, 3> color{};
    double best = -1;
    for (int y = 0; y < kRows; ++y) {
        for (int x = 0; x < kColumns; ++x) {
            Rgb sum{};
            for (int row = 0; row < rows; ++row) {
                for (int column = 0; column < columns; ++column) {
                    const double share = std::cos(std::numbers::pi * x * column / kColumns) * std::cos(std::numbers::pi * y * row / kRows);
                    const Rgb &part = waves[static_cast<std::size_t>(row * columns + column)];
                    for (std::size_t i = 0; i < sum.size(); ++i) sum[i] += part[i] * share;
                }
            }
            const std::array<int, 3> here{channel(sum[0]), channel(sum[1]), channel(sum[2])};
            const auto [least, most] = std::ranges::minmax(here);
            const double lightness = (least + most) / 510.0;
            const double saturation = least == most ? 0 : (most - least) / 255.0 / (1 - std::abs(2 * lightness - 1));
            if (saturation <= best) continue;
            best = saturation;
            color = here;
        }
    }
    const auto [least, most] = std::ranges::minmax(color);
    const double lightness = (least + most) / 510.0;
    if (best < 0.1 || lightness < 0.1 || lightness > 0.9) return {};
    std::string text = "#";
    for (const int part : color) {
        for (const int digit : {part / 16, part % 16}) text += "0123456789abcdef"[digit];
    }
    return text;
}

} // namespace baander::client
