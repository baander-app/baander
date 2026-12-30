#include "baander/client/library/correction_form.h"

#include "baander/client/base/text.h"

#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

using Kind = CorrectionField::Kind;

std::string textOf(const Json &stored, Kind kind)
{
    return kind == Kind::Names ? join(textsOf(stored), "\n") : asText(stored);
}

Json valueOf(const std::string &text, Kind kind)
{
    if (kind == Kind::Names) {
        Json names = Json::array();
        for (const std::string_view line : split(text, '\n')) {
            if (const std::string_view name = trimmed(line); !name.empty()) names.append(std::string(name));
        }
        return names;
    }
    if (text.empty()) return {};
    return kind == Kind::Number ? Json(wholeNumber(text)) : Json(text);
}

} // namespace

Json correctionForm(std::span<const CorrectionField> fields, const Json &stored, const Json &entered, const CorrectionCheck &check)
{
    Json texts = Json::object();
    Json changes = Json::object();
    for (const auto &[name, kind] : fields) {
        const std::string before(trimmed(textOf(stored[name], kind)));
        const std::string text = entered.contains(name) ? entered[name].string() : before;
        const std::string value(trimmed(text));
        texts.set(name, text);
        if (value != before) changes.set(name, valueOf(value, kind));
    }
    Json problems = Json::object();
    check([&texts](const char *field) { return std::string(trimmed(texts[field].string())); }, problems, changes);
    const bool ready = problems.empty() && !changes.empty();
    return Json::object({{"fields", std::move(texts)}, {"problems", std::move(problems)}, {"changes", std::move(changes)}, {"ready", ready}});
}

std::expected<Json, Failure> correctionChanges(std::span<const CorrectionField> fields, const Json &form)
{
    for (const CorrectionField &field : fields) {
        if (const auto problem = form["problems"][field.name].maybeString()) return refused("invalid_correction", *problem);
    }
    return form["changes"];
}

} // namespace baander::client
