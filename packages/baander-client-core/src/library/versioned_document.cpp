#include "baander/client/library/versioned_document.h"

#include <utility>

namespace baander::client {

Json toJson(const DocumentState &state)
{
    return Json::object({
        {"loading", state.loading},
        {"loaded", state.loaded},
        {"payload", state.payload},
        {"version", state.version},
        {"saving", state.saving},
        {"conflict", state.conflict ? Json(*state.conflict) : Json()},
        {"failure", state.failure ? toJson(*state.failure) : Json()},
    });
}

VersionedDocument::VersionedDocument(Loop &loop, ApiClient &api, LiveUpdates &live, std::string path, std::vector<std::string> families,
                                     DocumentSentences sentences)
    : loop_(loop)
    , api_(api)
    , path_(std::move(path))
    , sentences_(std::move(sentences))
    , schedule_(loop, live, [this] { read(); })
{
    schedule_.follow(std::move(families));
}

VersionedDocument::~VersionedDocument()
{
    api_.cancel(reading_);
    api_.cancel(sending_);
}

void VersionedDocument::load()
{
    state_.loading = true;
    state_.failure.reset();
    read();
    tell();
}

void VersionedDocument::save(Json payload)
{
    unsaved_ = std::move(payload);
    state_.payload = *unsaved_;
    state_.failure.reset();
    if (!state_.loaded) {
        if (reading_ == 0) return load();
    } else {
        // An answer that is on its way does not know this change.
        if (reading_ != 0) {
            api_.cancel(std::exchange(reading_, 0));
            state_.loading = false;
            schedule_.dropped();
        }
        send();
    }
    tell();
}

void VersionedDocument::keep()
{
    if (!state_.conflict) return;
    state_.version = *std::exchange(state_.conflict, std::nullopt);
    send();
    tell();
}

void VersionedDocument::adopt()
{
    if (!state_.conflict) return;
    state_.conflict.reset();
    unsaved_.reset();
    state_.payload = saved_;
    load();
}

void VersionedDocument::reset()
{
    api_.cancel(std::exchange(reading_, 0));
    api_.cancel(std::exchange(sending_, 0));
    schedule_.dropped();
    unsaved_.reset();
    saved_ = {};
    state_ = {};
    tell();
}

void VersionedDocument::setHeld(bool held)
{
    held_ = held;
    hold();
}

void VersionedDocument::read()
{
    api_.cancel(reading_);
    ApiRequest request;
    request.path = path_;
    reading_ = api_.send(std::move(request), [this](const ApiAnswer &answer) { readAnswered(answer); });
    schedule_.started();
}

void VersionedDocument::readAnswered(const ApiAnswer &answer)
{
    reading_ = 0;
    const bool wanted = std::exchange(state_.loading, false);
    if (answer.ok()) {
        const Json &data = answer.json()["data"];
        saved_ = data["payload"].isObject() ? data["payload"] : Json();
        state_.version = data["version"].integer();
        state_.loaded = true;
        state_.failure.reset();
        if (unsaved_) send();
        else state_.payload = saved_;
    } else if (!state_.loaded) {
        // There is no version to save over.
        unsaved_.reset();
        state_.payload = {};
        fail(answer, sentences_.readFailure);
    } else if (wanted) {
        fail(answer, sentences_.readFailure);
    }
    schedule_.ended(answer.ok());
    tell();
}

void VersionedDocument::send()
{
    if (sending_ != 0 || state_.conflict) return;
    state_.saving = true;
    sending_ = api_.send(jsonRequest("PUT", path_, Json::object({{"payload", *unsaved_}, {"version", state_.version}})),
                         [this, sent = *unsaved_](const ApiAnswer &answer) {
                             if (answer.ok()) saved_ = sent;
                             saveAnswered(answer);
                         });
}

void VersionedDocument::saveAnswered(const ApiAnswer &answer)
{
    sending_ = 0;
    state_.saving = false;
    if (answer.ok()) {
        state_.version = answer.json()["data"]["version"].integer(state_.version + 1);
        if (*unsaved_ == saved_) unsaved_.reset();
        else send();
    } else if (answer.status == 409) {
        state_.conflict = answer.json()["error"]["details"]["currentVersion"].integer(state_.version);
    } else {
        unsaved_.reset();
        state_.payload = saved_;
        fail(answer, sentences_.saveFailure);
    }
    tell();
}

void VersionedDocument::fail(const ApiAnswer &answer, const std::string &sentence)
{
    state_.failure = failureOf(answer, loop_.wallNow());
    if (!state_.failure->explained) state_.failure->message = sentence;
}

void VersionedDocument::hold()
{
    schedule_.setHeld(held_ || (state_.loaded && unsaved_.has_value()));
}

void VersionedDocument::tell()
{
    hold();
    changed();
}

} // namespace baander::client
