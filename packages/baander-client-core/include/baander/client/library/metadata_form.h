#pragma once

#include "baander/client/base/json.h"

#include <span>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** A field that an administrator sees or edits, by the name the server gives it. */
struct MetadataField
{
    enum class Type { Text, LongText, Number, Choice, Switch };
    struct Option
    {
        std::string_view value;
        std::string_view label;
    };

    std::string_view name;
    std::string_view label;
    Type type = Type::Text;
    std::string_view placeholder{};
    std::span<const Option> options{};
    /** The server refuses an empty value. */
    bool required = false;
    /** A protected field keeps its value when the server reads the files or a provider again. */
    bool lockable = false;
    bool readOnly = false;
};

struct MetadataSection
{
    std::string_view label;
    std::vector<MetadataField> fields;
};

/** The form that edits an `album`, an `artist` or a `song`. */
struct MetadataForm
{
    std::string_view kind;
    /** Where the items are; the id of one follows. */
    std::string_view route;
    std::string_view label;
    std::vector<MetadataSection> sections;

    const MetadataField *field(std::string_view name) const;
    /** The label of a field, or the name of one that the form does not have. */
    std::string labelOf(std::string_view name) const;
    /** A value as a person reads it. */
    std::string text(std::string_view name, const Json &value) const;
};

/** Null for a kind that has no form, such as a movie. */
const MetadataForm *metadataForm(std::string_view kind);

/** Every form by its kind. */
Json metadataForms();

} // namespace baander::client
