#include "baander/client/library/metadata_draft.h"

#include "baander/client/base/text.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr milliseconds kAutosaveDelay{800};
constexpr const char *kLockedFields = "lockedFields";

/** The order of a list and the ways to say nothing make no difference. */
bool same(const Json &left, const Json &right)
{
    const auto plain = [](Json value) {
        if (value.isArray()) std::ranges::sort(value.mutableItems(), {}, [](const Json &item) { return item.dump(); });
        return value.isNull() ? Json("") : value;
    };
    return plain(left) == plain(right);
}

/** `base` with the members of `over` in the place of its own. */
Json merged(Json base, const Json &over)
{
    for (const auto &[name, value] : over.members()) base.set(name, value);
    return base;
}

/** The number that a person typed. Text that is none stays, and none at all is null. */
Json numberOf(const Json &value)
{
    if (!value.isString()) return value;
    const std::string text(trimmed(value.string()));
    if (text.empty()) return {};
    const auto number = wholeNumber(text);
    return number ? Json(*number) : Json(text);
}

} // namespace

const Json &MetadataDraftState::value(std::string_view field) const
{
    if (edits.contains(field)) return edits[field];
    if (sending && sending->contains(field)) return (*sending)[field];
    return stored[field];
}

bool MetadataDraftState::isLocked(std::string_view field) const
{
    return std::ranges::contains(value(kLockedFields).items(), Json(field));
}

std::string MetadataDraftState::problem(std::string_view field) const
{
    const MetadataForm *form = metadataForm(kind);
    const MetadataField *known = form != nullptr ? form->field(field) : nullptr;
    if (known == nullptr || !edits.contains(field)) return {};
    const Json &edited = edits[field];
    if (known->required && trimmed(edited.string()).empty()) return "Enter a " + lowered(known->label) + ".";
    if (known->type != MetadataField::Type::Number) return {};
    // The server reads null as "unchanged".
    if (edited.isNull()) return "A saved number can be changed, not removed.";
    return edited.isInteger() ? "" : "Enter a whole number.";
}

Json toJson(const MetadataDraftState &state)
{
    const MetadataForm *form = metadataForm(state.kind);
    if (form == nullptr) return Json::object({{"kind", ""}, {"publicId", ""}, {"title", ""}, {"fields", Json::object()}, {"lockedFields", Json::array()},
                                              {"locks", Json::array()}, {"conflicts", Json::array()}, {"saving", false}, {"saveError", ""}});
    const Json &locked = state.value(kLockedFields);
    const auto named = [form](std::string_view name) { return Json::object({{"name", name}, {"label", form->labelOf(name)}}); };
    Json fields = Json::object();
    Json locks = Json::array();
    for (const MetadataSection &section : form->sections) {
        for (const MetadataField &field : section.fields) {
            const Json &value = state.value(field.name);
            Json shown = Json::object();
            if (field.readOnly) {
                shown.set("text", form->text(field.name, value));
            } else {
                shown.set("value", value);
                shown.set("locked", state.isLocked(field.name));
                // Some fields are missing from every answer.
                shown.set("placeholder", state.stored.contains(field.name) ? field.placeholder : "Saved value not shown");
                shown.set("problem", state.problem(field.name));
            }
            fields.set(std::string(field.name), std::move(shown));
            if (field.lockable || state.isLocked(field.name)) locks.append(named(field.name));
        }
    }
    for (const Json &name : locked.items()) {
        if (form->field(name.string()) == nullptr) locks.append(named(name.string()));
    }
    Json conflicts = Json::array();
    for (const auto &[name, theirs] : state.conflicts.members()) {
        Json conflict = named(name);
        if (name == kLockedFields) conflict.set("label", "Protected Fields");
        conflict.set("mine", form->text(name, state.edits[name]));
        conflict.set("theirs", form->text(name, theirs));
        conflicts.append(std::move(conflict));
    }
    return Json::object({
        {"kind", state.kind},
        {"publicId", state.publicId},
        {"title", state.value(state.kind == "artist" ? "name" : "title")},
        {"fields", std::move(fields)},
        {"lockedFields", locked.isArray() ? locked : Json::array()},
        {"locks", std::move(locks)},
        {"conflicts", std::move(conflicts)},
        {"saving", state.sending.has_value()},
        {"saveError", state.failure && !state.edits.empty() ? sentence(*state.failure) : ""},
    });
}

Json toJson(const MetadataNews &news)
{
    const char *tone = news.tone == MetadataNews::Tone::Success ? "success" : news.tone == MetadataNews::Tone::Warning ? "warning" : "error";
    return Json::object({{"kind", news.kind}, {"item", news.item}, {"message", news.message}, {"tone", tone}});
}

void MetadataDraft::receive(const std::string &kind, const std::string &publicId, const Json &item)
{
    // Another key is another account, for which nobody has edited anything here.
    if (account_ != api_.key()) {
        autosave_.stop();
        run_.reset();
        state_ = {};
    }
    if (metadataForm(kind) == nullptr) return leave();
    if (kind != state_.kind || publicId != state_.publicId) {
        leave();
        account_ = api_.key();
        state_.kind = kind;
        state_.publicId = publicId;
        state_.stored = item;
        return changed();
    }
    const bool wasConflict = !state_.conflicts.empty();
    // A field that is missing from the answer keeps the value saved here.
    Json stored = merged(state_.stored, item);
    state_.conflicts = Json::object();
    for (const auto &[name, edited] : state_.edits.members()) {
        if (!item.contains(name) || same(item[name], state_.stored[name]) || same(item[name], edited)) continue;
        state_.conflicts.set(name, item[name]);
        stored.set(name, state_.stored[name]);
    }
    state_.stored = std::move(stored);
    if (wasConflict && state_.conflicts.empty()) autosave_.start(kAutosaveDelay);
    changed();
}

bool MetadataDraft::edit(std::string_view field, Json value)
{
    const MetadataForm *form = metadataForm(state_.kind);
    const MetadataField *known = form != nullptr ? form->field(field) : nullptr;
    if (known == nullptr || known->readOnly || state_.isLocked(field)) return false;
    set(std::string(field), known->type == MetadataField::Type::Number ? numberOf(value) : std::move(value));
    changed();
    return true;
}

void MetadataDraft::setLocked(const std::string &field, bool locked)
{
    if (state_.kind.empty()) return;
    Json names = Json::array();
    for (const Json &name : state_.value(kLockedFields).items()) {
        if (name != Json(field)) names.append(name);
    }
    if (locked) names.append(field);
    set(kLockedFields, std::move(names));
    save();
    changed();
}

void MetadataDraft::set(const std::string &field, Json value)
{
    const Json &current = state_.sending && state_.sending->contains(field) ? (*state_.sending)[field] : state_.stored[field];
    if (same(value, current) && !state_.conflicts.contains(field)) state_.edits.remove(field);
    else state_.edits.set(field, std::move(value));
    state_.failure.reset();
    autosave_.start(kAutosaveDelay);
}

Json MetadataDraft::takeSendable(MetadataDraftState &state)
{
    Json sendable = Json::object();
    Json others = Json::object();
    for (const auto &[name, value] : state.edits.members()) (state.problem(name).empty() ? sendable : others).set(name, value);
    state.edits = std::move(others);
    return sendable;
}

void MetadataDraft::save()
{
    autosave_.stop();
    if (state_.sending || !state_.conflicts.empty()) return;
    const Json changes = takeSendable(state_);
    if (changes.empty()) return;
    state_.sending = changes;
    const auto run = std::make_shared<Run>();
    run_ = run;
    send(state_.kind, state_.publicId, changes, [this, run, changes](const std::optional<Failure> &failure, const Json &item) {
        if (run != run_) {
            if (run->next) run->next();
            return;
        }
        run_.reset();
        state_.sending.reset();
        state_.failure = failure;
        if (failure) {
            state_.edits = merged(changes, state_.edits);
        } else {
            state_.stored = merged(state_.stored, item);
            if (!state_.edits.empty()) autosave_.start(kAutosaveDelay);
        }
        changed();
    });
    changed();
}

void MetadataDraft::send(const std::string &kind, const std::string &publicId, const Json &changes, Saved saved)
{
    if (account_ != api_.key()) return;
    const MetadataForm &form = *metadataForm(kind);
    api_.send(jsonRequest("PATCH", std::string(form.route) + percentEncoded(publicId), changes),
              scope_.callback([this, &form, kind, publicId, changes, saved = std::move(saved)](const ApiAnswer &answer) {
                  if (!answer.ok()) {
                      const Failure failure = failureOf(answer, loop_.wallNow());
                      saved(failure, {});
                      // Nobody of the present account has edited anything.
                      if (answer.notSent == NotSent::None) news({.kind = kind, .item = {}, .message = sentence(failure), .tone = MetadataNews::Tone::Error});
                      return;
                  }
                  const Json &body = answer.json();
                  const Json item = merged(merged(Json::object({{"publicId", publicId}}), changes), body.contains("data") ? body["data"] : body);
                  saved(std::nullopt, item);
                  news({.kind = kind, .item = item, .message = std::string(form.label) + " updated"});
              }));
}

void MetadataDraft::leave()
{
    autosave_.stop();
    if (state_.kind.empty()) return;
    const std::string kind = state_.kind;
    const std::string publicId = state_.publicId;
    const bool conflict = !state_.conflicts.empty();
    const Json changes = takeSendable(state_);
    const auto run = std::exchange(run_, nullptr);
    state_ = {};
    if (!conflict && !changes.empty()) {
        std::function<void()> saveRest = [this, kind, publicId, changes] { send(kind, publicId, changes, [](const auto &, const Json &) {}); };
        if (run) run->next = std::move(saveRest);
        else saveRest();
    }
    changed();
    if (conflict) {
        news({.kind = kind, .item = {}, .message = "Your unsaved edits were dropped, because the " + kind + " changed on the server.",
              .tone = MetadataNews::Tone::Warning});
    }
}

void MetadataDraft::keep()
{
    settle(true);
}

void MetadataDraft::adopt()
{
    settle(false);
}

void MetadataDraft::settle(bool keepEdits)
{
    if (state_.conflicts.empty()) return;
    if (!keepEdits) {
        for (const auto &[name, theirs] : state_.conflicts.members()) state_.edits.remove(name);
    }
    state_.stored = merged(state_.stored, state_.conflicts);
    state_.conflicts = Json::object();
    autosave_.start(kAutosaveDelay);
    changed();
}

} // namespace baander::client
