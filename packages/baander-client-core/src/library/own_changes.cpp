#include "baander/client/library/own_changes.h"

#include <utility>

namespace baander::client {

void OwnChanges::follow(Resource &resource, Scope &scope)
{
    scope.connect(begun_, [&resource] { resource.setHeld(true); });
    scope.connect(ended_, [this, &resource](const Outcome &outcome) {
        resource.setHeld(running_ > 0);
        if (!outcome.reads && outcome.shows.empty()) return;
        // An answer that is still on its way may have been given before the change.
        if (resource.state().loading) return resource.retry();
        if (outcome.reads) return resource.refresh();
        for (const auto &show : outcome.shows) show(resource);
    });
    if (running_ > 0) resource.setHeld(true);
}

void OwnChanges::begin()
{
    if (running_++ == 0) begun_();
}

void OwnChanges::end()
{
    if (--running_ == 0) ended_(std::exchange(outcome_, {}));
}

Connection OwnChanges::hold()
{
    begin();
    return Connection(scope_.callback([this] { end(); }));
}

void OwnChanges::send(ApiRequest request, std::string sentence, Report report, Show show)
{
    begin();
    api_.send(std::move(request), scope_.callback([this, sentence = std::move(sentence), report = std::move(report),
                                                   show = std::move(show)](const ApiAnswer &answer) {
        std::expected<Json, Failure> outcome;
        if (answer.ok()) {
            const Json &body = answer.json();
            outcome = body.contains("data") ? body["data"] : body;
            if (show) outcome_.shows.push_back([show, saved = *outcome](Resource &shown) { show(shown, saved); });
            else outcome_.reads = true;
        } else {
            Failure refused = failureOf(answer, loop_.wallNow());
            if (!refused.explained) refused.message = sentence;
            if (refused.status == 404 || refused.status == 409) outcome_.reads = true;
            outcome = std::unexpected(std::move(refused));
        }
        // What is shown is settled before the one who asked hears of it.
        end();
        report(std::move(outcome));
    }));
}

} // namespace baander::client
