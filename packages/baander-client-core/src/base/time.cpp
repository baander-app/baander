#include "baander/client/base/time.h"

#include <array>
#include <cstdio>

namespace baander::client {

namespace {

/** Reads fixed-width decimal fields and single characters off the front of a text. */
class Reader
{
public:
    explicit Reader(std::string_view text) : text_(text) {}

    bool ok() const { return ok_; }
    bool atEnd() const { return text_.empty(); }
    char next() const { return text_.empty() ? '\0' : text_.front(); }

    int digits(std::size_t count)
    {
        int value = 0;
        for (std::size_t i = 0; i < count; ++i) {
            const char c = take();
            ok_ = ok_ && c >= '0' && c <= '9';
            value = value * 10 + (c - '0');
        }
        return value;
    }

    char take()
    {
        const char c = next();
        if (!text_.empty()) text_.remove_prefix(1);
        return c;
    }

    void expect(std::string_view choices) { ok_ = ok_ && !atEnd() && choices.contains(take()); }

private:
    std::string_view text_;
    bool ok_ = true;
};

/** The first three digits after the point; the others are read and dropped. */
milliseconds fraction(Reader &reader)
{
    int value = 0;
    int taken = 0;
    for (; reader.next() >= '0' && reader.next() <= '9'; ++taken) {
        const int digit = reader.take() - '0';
        if (taken < 3) value = value * 10 + digit;
    }
    for (int i = taken; i < 3; ++i) value *= 10;
    return milliseconds(value);
}

} // namespace

std::optional<WallTime> parseIsoTime(std::string_view text)
{
    using namespace std::chrono;
    Reader reader(text);
    const int y = reader.digits(4);
    reader.expect("-");
    const int m = reader.digits(2);
    reader.expect("-");
    const int d = reader.digits(2);
    const year_month_day date{year(y), month(static_cast<unsigned>(m)), day(static_cast<unsigned>(d))};
    if (!reader.ok() || !date.ok()) return std::nullopt;
    WallTime time = sys_days(date);
    if (reader.atEnd()) return time;

    reader.expect("T ");
    const int h = reader.digits(2);
    reader.expect(":");
    const int min = reader.digits(2);
    int s = 0;
    milliseconds part(0);
    if (reader.next() == ':') {
        reader.take();
        s = reader.digits(2);
        if (reader.next() == '.' || reader.next() == ',') {
            reader.take();
            part = fraction(reader);
        }
    }
    if (!reader.ok() || h > 23 || min > 59 || s > 60) return std::nullopt;
    time += hours(h) + minutes(min) + seconds(s) + part;
    if (reader.atEnd()) return time;

    const char zone = reader.take();
    if (zone == '+' || zone == '-') {
        const int offsetHours = reader.digits(2);
        if (reader.next() == ':') reader.take();
        const int offsetMinutes = reader.digits(2);
        const auto offset = hours(offsetHours) + minutes(offsetMinutes);
        time += zone == '+' ? -offset : offset;
    } else if (zone != 'Z' && zone != 'z') {
        return std::nullopt;
    }
    return reader.ok() && reader.atEnd() ? std::optional(time) : std::nullopt;
}

std::optional<WallTime> parseHttpTime(std::string_view text)
{
    using namespace std::chrono;
    constexpr std::string_view kMonths = "JanFebMarAprMayJunJulAugSepOctNovDec";
    constexpr std::size_t kLength = std::string_view("Tue, 22 Dec 2026 21:45:00 GMT").size();
    if (text.size() != kLength || text.substr(3, 2) != ", " || !text.ends_with(" GMT")) return std::nullopt;
    const std::size_t m = kMonths.find(text.substr(8, 3));
    if (m == std::string_view::npos || m % 3 != 0) return std::nullopt;
    Reader reader(text.substr(5));
    const int d = reader.digits(2);
    for (int i = 0; i < 5; ++i) reader.take();
    const int y = reader.digits(4);
    reader.expect(" ");
    const int h = reader.digits(2);
    reader.expect(":");
    const int min = reader.digits(2);
    reader.expect(":");
    const int s = reader.digits(2);
    const year_month_day date{year(y), month(static_cast<unsigned>(m / 3 + 1)), day(static_cast<unsigned>(d))};
    if (!reader.ok() || !date.ok() || h > 23 || min > 59 || s > 60) return std::nullopt;
    return sys_days(date) + hours(h) + minutes(min) + seconds(s);
}

std::string isoTime(WallTime time)
{
    using namespace std::chrono;
    const auto midnight = floor<days>(time);
    const year_month_day date(midnight);
    const hh_mm_ss clock(time - midnight);
    std::array<char, 40> text;
    const int length = std::snprintf(text.data(), text.size(), "%04d-%02u-%02uT%02d:%02d:%02d.%03dZ",
                                     static_cast<int>(date.year()), static_cast<unsigned>(date.month()),
                                     static_cast<unsigned>(date.day()), static_cast<int>(clock.hours().count()),
                                     static_cast<int>(clock.minutes().count()), static_cast<int>(clock.seconds().count()),
                                     static_cast<int>(clock.subseconds().count()));
    return {text.data(), static_cast<std::size_t>(length)};
}

} // namespace baander::client
