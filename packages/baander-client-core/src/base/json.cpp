#include "baander/client/base/json.h"

#include "baander/client/base/text.h"

#include <nlohmann/json.hpp>

#include <array>
#include <cmath>
#include <limits>
#include <utility>

namespace baander::client {

namespace {

/** Integers up to here have one double each. */
constexpr double kExactIntegers = 9007199254740992.0;

const Json kNull;
const Json::Array kNoItems;
const Json::Object kNoMembers;

/** Builds the value from the parser's events without recursion. */
class Builder
{
public:
    std::optional<Json> result() { return done_ ? std::optional(std::move(root_)) : std::nullopt; }

    bool null() { return add(Json()); }
    bool boolean(bool value) { return add(value); }
    bool number_integer(std::int64_t value) { return add(value); }
    bool number_unsigned(std::uint64_t value)
    {
        return value <= static_cast<std::uint64_t>(std::numeric_limits<std::int64_t>::max())
            ? add(static_cast<std::int64_t>(value))
            : add(static_cast<double>(value));
    }
    bool number_float(double value, const std::string &) { return add(value); }
    bool string(std::string &value) { return add(std::move(value)); }
    bool binary(std::vector<std::uint8_t> &) { return false; }
    bool start_object(std::size_t) { return open(Json(Json::Object())); }
    bool start_array(std::size_t) { return open(Json(Json::Array())); }
    bool key(std::string &name)
    {
        names_.back() = std::move(name);
        return true;
    }
    bool end_object() { return close(); }
    bool end_array() { return close(); }
    bool parse_error(std::size_t, const std::string &, const nlohmann::detail::exception &) { return false; }

private:
    bool add(Json value)
    {
        if (open_.empty()) {
            root_ = std::move(value);
            done_ = true;
        } else if (open_.back().isArray()) {
            open_.back().append(std::move(value));
        } else {
            open_.back().set(std::move(names_.back()), std::move(value));
        }
        return true;
    }

    bool open(Json container)
    {
        if (open_.size() >= Json::kMaxDepth) return false;
        open_.push_back(std::move(container));
        names_.emplace_back();
        return true;
    }

    bool close()
    {
        Json finished = std::move(open_.back());
        open_.pop_back();
        names_.pop_back();
        return add(std::move(finished));
    }

    std::vector<Json> open_;
    std::vector<std::string> names_;
    Json root_;
    bool done_ = false;
};

void writeString(std::string &out, std::string_view text)
{
    static constexpr char kHex[] = "0123456789abcdef";
    out += '"';
    for (const char byte : validUtf8(text)) {
        switch (byte) {
        case '"': out += "\\\""; break;
        case '\\': out += "\\\\"; break;
        case '\b': out += "\\b"; break;
        case '\f': out += "\\f"; break;
        case '\n': out += "\\n"; break;
        case '\r': out += "\\r"; break;
        case '\t': out += "\\t"; break;
        default:
            if (static_cast<unsigned char>(byte) < 0x20) {
                out += "\\u00";
                out += kHex[byte >> 4];
                out += kHex[byte & 0xf];
            } else {
                out += byte;
            }
        }
    }
    out += '"';
}

void writeDouble(std::string &out, double value)
{
    if (!std::isfinite(value)) {
        out += "null";
        return;
    }
    std::array<char, 64> buffer;
    const char *end = nlohmann::detail::to_chars(buffer.data(), buffer.data() + buffer.size(), value);
    out += std::string_view(buffer.data(), end);
}

} // namespace

void Json::write(std::string &out) const
{
    if (isNull()) {
        out += "null";
    } else if (isBool()) {
        out += boolean() ? "true" : "false";
    } else if (isInteger()) {
        out += std::to_string(integer());
    } else if (isNumber()) {
        writeDouble(out, number());
    } else if (const auto *text = std::get_if<std::string>(&value_)) {
        writeString(out, *text);
    } else if (isArray()) {
        out += '[';
        for (bool first = true; const Json &item : items()) {
            if (!std::exchange(first, false)) out += ',';
            item.write(out);
        }
        out += ']';
    } else {
        out += '{';
        for (bool first = true; const auto &[name, item] : members()) {
            if (!std::exchange(first, false)) out += ',';
            writeString(out, name);
            out += ':';
            item.write(out);
        }
        out += '}';
    }
}

Json Json::fromDouble(double value)
{
    Json json;
    if (std::trunc(value) == value && std::abs(value) <= kExactIntegers) {
        json.value_ = static_cast<std::int64_t>(value);
    } else {
        json.value_ = value;
    }
    return json;
}

Json Json::object(std::initializer_list<Member> members)
{
    Object object;
    for (const Member &member : members) object.insert_or_assign(member.name, std::move(member.value));
    return object;
}

Json Json::array(std::initializer_list<Json> items)
{
    return Array(items);
}

std::optional<Json> Json::parse(std::string_view text)
{
    Builder builder;
    if (!nlohmann::json::sax_parse(text.begin(), text.end(), &builder)) return std::nullopt;
    return builder.result();
}

std::string Json::dump() const
{
    std::string out;
    write(out);
    return out;
}

bool Json::boolean(bool fallback) const
{
    return maybeBoolean().value_or(fallback);
}

std::int64_t Json::integer(std::int64_t fallback) const
{
    return maybeInteger().value_or(fallback);
}

double Json::number(double fallback) const
{
    return maybeNumber().value_or(fallback);
}

std::string Json::string(std::string fallback) const
{
    const auto *text = std::get_if<std::string>(&value_);
    return text != nullptr ? *text : std::move(fallback);
}

std::optional<bool> Json::maybeBoolean() const
{
    const auto *value = std::get_if<bool>(&value_);
    return value != nullptr ? std::optional(*value) : std::nullopt;
}

std::optional<std::int64_t> Json::maybeInteger() const
{
    const auto *value = std::get_if<std::int64_t>(&value_);
    return value != nullptr ? std::optional(*value) : std::nullopt;
}

std::optional<double> Json::maybeNumber() const
{
    if (const auto *integer = std::get_if<std::int64_t>(&value_)) return static_cast<double>(*integer);
    const auto *value = std::get_if<double>(&value_);
    return value != nullptr ? std::optional(*value) : std::nullopt;
}

std::optional<std::string> Json::maybeString() const
{
    const auto *text = std::get_if<std::string>(&value_);
    return text != nullptr && !text->empty() ? std::optional(*text) : std::nullopt;
}

const Json::Array &Json::items() const &
{
    const auto *items = std::get_if<Array>(&value_);
    return items != nullptr ? *items : kNoItems;
}

Json::Array Json::items() &&
{
    auto *items = std::get_if<Array>(&value_);
    return items != nullptr ? std::move(*items) : Array();
}

const Json::Object &Json::members() const &
{
    const auto *members = std::get_if<Object>(&value_);
    return members != nullptr ? *members : kNoMembers;
}

Json::Object Json::members() &&
{
    auto *members = std::get_if<Object>(&value_);
    return members != nullptr ? std::move(*members) : Object();
}

std::size_t Json::size() const
{
    return isObject() ? members().size() : items().size();
}

bool Json::contains(std::string_view name) const
{
    return members().contains(name);
}

const Json &Json::operator[](std::string_view name) const &
{
    const auto member = members().find(name);
    return member != members().end() ? member->second : kNull;
}

Json Json::operator[](std::string_view name) &&
{
    auto *members = std::get_if<Object>(&value_);
    if (members == nullptr) return {};
    const auto member = members->find(name);
    return member != members->end() ? std::move(member->second) : Json();
}

const Json &Json::at(std::size_t index) const &
{
    return index < items().size() ? items()[index] : kNull;
}

Json Json::at(std::size_t index) &&
{
    auto *items = std::get_if<Array>(&value_);
    return items != nullptr && index < items->size() ? std::move((*items)[index]) : Json();
}

Json &Json::member(std::string name)
{
    if (!isObject()) value_ = Object();
    return std::get<Object>(value_)[std::move(name)];
}

Json &Json::set(std::string name, Json value)
{
    member(std::move(name)) = std::move(value);
    return *this;
}

Json &Json::setPresent(std::string name, Json value)
{
    return value.isNull() ? *this : set(std::move(name), std::move(value));
}

Json Json::take(std::string_view name)
{
    Json taken = std::move(*this)[name];
    remove(name);
    return taken;
}

void Json::remove(std::string_view name)
{
    auto *object = std::get_if<Object>(&value_);
    if (object == nullptr) return;
    if (const auto member = object->find(name); member != object->end()) object->erase(member);
}

Json::Array &Json::mutableItems()
{
    if (!isArray()) value_ = Array();
    return std::get<Array>(value_);
}

Json &Json::append(Json value)
{
    mutableItems().push_back(std::move(value));
    return *this;
}

std::string asText(const Json &value)
{
    return value.isNull() ? std::string() : dumpedText(value);
}

std::string dumpedText(const Json &value)
{
    return value.isString() ? value.string() : value.dump();
}

std::vector<std::string> textsOf(const Json &list)
{
    std::vector<std::string> texts;
    texts.reserve(list.size());
    for (const Json &item : list.items()) texts.push_back(item.string());
    return texts;
}

Json merged(Json base, const Json &over)
{
    for (const auto &[name, value] : over.members()) base.set(name, value);
    return base;
}

} // namespace baander::client
