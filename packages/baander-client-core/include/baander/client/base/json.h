#pragma once

#include <concepts>
#include <cstdint>
#include <functional>
#include <initializer_list>
#include <map>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <variant>
#include <vector>

namespace baander::client {

/**
 * A JSON value. Reading the wrong type gives the default and reading a missing member gives null, so
 * an answer can be walked without checks. A number without a fraction, up to 2^53 in size, is an
 * integer, however it was written; equality ignores the order of an object's members.
 */
class Json
{
public:
    using Array = std::vector<Json>;
    using Object = std::map<std::string, Json, std::less<>>;
    struct Member;

    /** Deeper input is refused. */
    static constexpr int kMaxDepth = 512;

    Json() = default;
    Json(const Json &) = default;
    // MSVC's std::map has a move constructor that may throw, and a vector then copies its values when it grows.
    Json(Json &&) noexcept = default;
    Json &operator=(const Json &) = default;
    Json &operator=(Json &&) noexcept = default;
    ~Json() = default;
    Json(std::nullptr_t) {}
    Json(std::same_as<bool> auto value) : value_(value) {}
    Json(std::integral auto value) requires(!std::same_as<decltype(value), bool>) : value_(static_cast<std::int64_t>(value)) {}
    Json(std::floating_point auto value) : Json(fromDouble(static_cast<double>(value))) {}
    Json(std::string value) : value_(std::move(value)) {}
    Json(std::string_view value) : value_(std::string(value)) {}
    Json(const char *value) : value_(std::string(value)) {}
    Json(Array value) : value_(std::move(value)) {}
    Json(Object value) : value_(std::move(value)) {}
    /** An absent value is null. */
    template<class T>
    Json(const std::optional<T> &value) : Json(value ? Json(*value) : Json()) {}

    static Json object(std::initializer_list<Member> members = {});
    static Json array(std::initializer_list<Json> items = {});

    /** Nothing when the text is not one JSON value. */
    static std::optional<Json> parse(std::string_view text);
    /** Compact, members sorted by name. Bytes that are not UTF-8 become U+FFFD. */
    std::string dump() const;

    bool isNull() const { return std::holds_alternative<std::monostate>(value_); }
    bool isBool() const { return std::holds_alternative<bool>(value_); }
    bool isInteger() const { return std::holds_alternative<std::int64_t>(value_); }
    bool isNumber() const { return isInteger() || std::holds_alternative<double>(value_); }
    bool isString() const { return std::holds_alternative<std::string>(value_); }
    bool isArray() const { return std::holds_alternative<Array>(value_); }
    bool isObject() const { return std::holds_alternative<Object>(value_); }

    bool boolean(bool fallback = false) const;
    /** The fallback also for a number with a fraction. */
    std::int64_t integer(std::int64_t fallback = 0) const;
    double number(double fallback = 0) const;
    std::string string(std::string fallback = {}) const;
    std::optional<bool> maybeBoolean() const;
    std::optional<std::int64_t> maybeInteger() const;
    std::optional<double> maybeNumber() const;
    /** Nothing for an empty string too. */
    std::optional<std::string> maybeString() const;

    /**
     * Empty when this is no array or object. Like operator[] and at(), these move their part out of a
     * temporary, so that a loop over it does not run over what the end of its first expression destroyed.
     */
    const Array &items() const &;
    Array items() &&;
    const Object &members() const &;
    Object members() &&;
    std::size_t size() const;
    bool empty() const { return size() == 0; }

    bool contains(std::string_view name) const;
    const Json &operator[](std::string_view name) const &;
    Json operator[](std::string_view name) &&;
    const Json &operator[](const char *name) const & { return (*this)[std::string_view(name)]; }
    Json operator[](const char *name) && { return std::move(*this)[std::string_view(name)]; }
    const Json &at(std::size_t index) const &;
    Json at(std::size_t index) &&;

    /** Turns any other value into an object first. */
    Json &set(std::string name, Json value);
    /** Sets the member unless the value is null. */
    Json &setPresent(std::string name, Json value);
    void remove(std::string_view name);
    /** Removes the member and returns it, null when there is none. */
    Json take(std::string_view name);
    /** Turns any other value into an array first. */
    Json &append(Json value);
    Array &mutableItems();
    Json &member(std::string name);

    // Not defaulted: to check that, Clang 19 (Xcode 16) asks for the traits of an unfinished Json, and libc++ then keeps
    // the answer that a growing vector may copy its bytes. A map does not survive that.
    friend bool operator==(const Json &left, const Json &right) { return left.value_ == right.value_; }

private:
    static Json fromDouble(double value);
    void write(std::string &out) const;

    std::variant<std::monostate, bool, std::int64_t, double, std::string, Array, Object> value_;
};

struct Json::Member
{
    std::string name;
    /** object() moves it out of its list, whose elements are constant. */
    mutable Json value;
};

/** A string as it is, null as an empty text, and any other value as JSON. */
std::string asText(const Json &value);
/** As asText(), but null is `null`. */
std::string dumpedText(const Json &value);
/** The items of a list as strings, an empty one for an item that is none. */
std::vector<std::string> textsOf(const Json &list);
/** `base` with the members of `over` in the place of its own. */
Json merged(Json base, const Json &over);

} // namespace baander::client
