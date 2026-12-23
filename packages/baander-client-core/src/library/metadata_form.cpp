#include "baander/client/library/metadata_form.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <cmath>

namespace baander::client {

namespace {

using Type = MetadataField::Type;
using Option = MetadataField::Option;

constexpr std::array kAlbumTypes{
    Option{"album", "Album"}, Option{"single", "Single"}, Option{"ep", "EP"}, Option{"compilation", "Compilation"},
    Option{"soundtrack", "Soundtrack"}, Option{"live", "Live"}, Option{"remix", "Remix"}, Option{"other", "Other"},
};
constexpr std::array kArtistTypes{
    Option{"", "—"}, Option{"person", "Person"}, Option{"group", "Group"}, Option{"other", "Other"}, Option{"character", "Character"},
};

const std::vector<MetadataForm> &forms()
{
    static const MetadataSection externalIds{.label = "External IDs", .fields = {{.name = "mbid", .label = "MusicBrainz", .readOnly = true}}};
    static const std::vector<MetadataForm> all{
        {.kind = "song", .route = "/api/songs/", .label = "Song", .sections = {
            {.label = "Song", .fields = {
                {.name = "title", .label = "Title", .placeholder = "Song title", .required = true, .lockable = true},
                {.name = "track", .label = "Track", .type = Type::Number, .placeholder = "#"},
                {.name = "disc", .label = "Disc", .type = Type::Number, .placeholder = "#"},
                {.name = "year", .label = "Year", .type = Type::Number, .placeholder = "Year"},
            }},
            {.label = "Details", .fields = {
                {.name = "comment", .label = "Comment", .placeholder = "Comment"},
                {.name = "lyrics", .label = "Lyrics", .type = Type::LongText, .placeholder = "Lyrics"},
                {.name = "explicit", .label = "Explicit", .type = Type::Switch},
            }},
            {.label = "File", .fields = {
                {.name = "path", .label = "Path", .readOnly = true},
                {.name = "bitrate", .label = "Bitrate", .readOnly = true},
            }},
            externalIds,
        }},
        {.kind = "album", .route = "/api/albums/", .label = "Album", .sections = {
            {.label = "Album", .fields = {
                {.name = "title", .label = "Title", .placeholder = "Album title", .required = true, .lockable = true},
                {.name = "type", .label = "Type", .type = Type::Choice, .options = kAlbumTypes, .required = true, .lockable = true},
                {.name = "year", .label = "Year", .type = Type::Number, .placeholder = "Year"},
            }},
            {.label = "Publisher", .fields = {
                {.name = "label", .label = "Label", .placeholder = "Record label"},
                {.name = "catalogNumber", .label = "Catalog #", .placeholder = "Catalog number"},
                {.name = "barcode", .label = "Barcode", .placeholder = "Barcode"},
            }},
            {.label = "Region", .fields = {
                {.name = "country", .label = "Country", .placeholder = "Country"},
                {.name = "language", .label = "Language", .placeholder = "Language"},
            }},
            {.label = "Notes", .fields = {
                {.name = "disambiguation", .label = "Disambiguation", .placeholder = "Disambiguation"},
                {.name = "annotation", .label = "Annotation", .type = Type::LongText, .placeholder = "Notes about this release"},
            }},
            externalIds,
        }},
        {.kind = "artist", .route = "/api/artists/", .label = "Artist", .sections = {
            {.label = "Artist", .fields = {
                {.name = "name", .label = "Name", .placeholder = "Artist name", .required = true, .lockable = true},
                {.name = "type", .label = "Type", .type = Type::Choice, .options = kArtistTypes},
            }},
            {.label = "Details", .fields = {
                {.name = "country", .label = "Country", .placeholder = "Country"},
                {.name = "gender", .label = "Gender", .placeholder = "Gender"},
                {.name = "sortName", .label = "Sort Name", .placeholder = "Sort as"},
                {.name = "disambiguation", .label = "Disambiguation", .placeholder = "Disambiguation"},
            }},
            {.label = "Biography", .fields = {
                {.name = "biography", .label = "Biography", .type = Type::LongText, .placeholder = "Artist biography"},
            }},
            externalIds,
        }},
    };
    return all;
}

std::string_view nameOf(Type type)
{
    switch (type) {
    case Type::Text: break;
    case Type::LongText: return "textarea";
    case Type::Number: return "number";
    case Type::Choice: return "select";
    case Type::Switch: return "toggle";
    }
    return "text";
}

Json toJson(const MetadataField &field)
{
    Json options = Json::array();
    for (const Option &option : field.options) options.append(Json::object({{"value", option.value}, {"label", option.label}}));
    return Json::object({
        {"name", field.name},
        {"label", field.label},
        {"type", nameOf(field.type)},
        {"options", std::move(options)},
        {"readOnly", field.readOnly},
    });
}

} // namespace

const MetadataField *MetadataForm::field(std::string_view name) const
{
    for (const MetadataSection &section : sections) {
        const auto found = std::ranges::find(section.fields, name, &MetadataField::name);
        if (found != section.fields.end()) return &*found;
    }
    return nullptr;
}

std::string MetadataForm::labelOf(std::string_view name) const
{
    const MetadataField *known = field(name);
    return std::string(known != nullptr ? known->label : name);
}

std::string MetadataForm::text(std::string_view name, const Json &value) const
{
    if (name == "lockedFields") {
        std::vector<std::string> labels;
        for (const Json &locked : value.items()) labels.push_back(labelOf(locked.string()));
        return labels.empty() ? "None" : join(labels, ", ");
    }
    if (name == "bitrate" && value.isNumber()) return std::to_string(std::lround(value.number() / 1000)) + " kbps";
    if (value.isBool()) return value.boolean() ? "Yes" : "No";
    if (value.isNumber()) return value.dump();
    const std::string text = value.string();
    if (const MetadataField *known = field(name)) {
        const auto option = std::ranges::find(known->options, text, &Option::value);
        if (option != known->options.end()) return std::string(option->label);
    }
    return text;
}

const MetadataForm *metadataForm(std::string_view kind)
{
    const auto form = std::ranges::find(forms(), kind, &MetadataForm::kind);
    return form == forms().end() ? nullptr : &*form;
}

Json metadataForms()
{
    Json all = Json::object();
    for (const MetadataForm &form : forms()) {
        Json sections = Json::array();
        for (const MetadataSection &section : form.sections) {
            Json fields = Json::array();
            for (const MetadataField &field : section.fields) fields.append(toJson(field));
            sections.append(Json::object({{"label", section.label}, {"fields", std::move(fields)}}));
        }
        all.set(std::string(form.kind), Json::object({{"label", form.label}, {"sections", std::move(sections)}}));
    }
    return all;
}

} // namespace baander::client
