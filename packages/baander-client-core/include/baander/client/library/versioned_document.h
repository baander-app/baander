#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/library/reload_schedule.h"

#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

struct DocumentState
{
    bool loading = false;
    /** The server has answered. A null payload with it means that nothing is saved. */
    bool loaded = false;
    /** The person's own version as long as the server has not refused it. */
    Json payload{};
    std::int64_t version = 0;
    bool saving = false;
    /** The version of the server that another client saved meanwhile. The person chooses a side. */
    std::optional<std::int64_t> conflict{};
    /**
     * Why it could not be read or saved. After a save the payload is the server's again. A read that a
     * change on the server caused fails without a word once there is something to show.
     */
    std::optional<Failure> failure{};
};

Json toJson(const DocumentState &state);

/** What a document says when the server gives no reason. */
struct DocumentSentences
{
    std::string readFailure = "Could not load these settings. Try again.";
    std::string saveFailure = "Could not save these settings. Try again.";
};

/**
 * Preferences that the clients of one account save over each other, `{payload, version}` at one address.
 * One save runs at a time, so two quick changes never meet each other's version, and the last one wins.
 */
class VersionedDocument
{
public:
    /** The services have to outlive it. A change in one of the families reads again. */
    VersionedDocument(Loop &loop, ApiClient &api, LiveUpdates &live, std::string path, std::vector<std::string> families,
                      DocumentSentences sentences = {});
    ~VersionedDocument();
    VersionedDocument(const VersionedDocument &) = delete;
    VersionedDocument &operator=(const VersionedDocument &) = delete;

    const DocumentState &state() const { return state_; }

    void load();
    /** Before the first answer it waits for the version to save over. */
    void save(Json payload);
    /** Settles a conflict: saves the person's side over the server's. */
    void keep();
    /** Settles a conflict: gives the person's side up and reads the server's. */
    void adopt();
    /** Forgets everything, for another account. */
    void reset();

    void setShown(bool shown) { schedule_.setShown(shown); }
    bool isShown() const { return schedule_.isShown(); }
    /** Nothing is read under a person's edits, so saving them finds out what another client saved meanwhile. */
    void setHeld(bool held);

    /** The state has changed. */
    Signal<> changed;

private:
    void read();
    void readAnswered(const ApiAnswer &answer);
    void send();
    void saveAnswered(const ApiAnswer &answer);
    void fail(const ApiAnswer &answer, const std::string &sentence);
    void hold();
    /** Tells of the change after the hold follows it. */
    void tell();

    Loop &loop_;
    ApiClient &api_;
    std::string path_;
    DocumentSentences sentences_;
    DocumentState state_;
    /** What the server has. */
    Json saved_;
    /** What the person saved and the server has not taken. */
    std::optional<Json> unsaved_;
    bool held_ = false;
    ApiClient::RequestId reading_ = 0;
    ApiClient::RequestId sending_ = 0;
    ReloadSchedule schedule_;
};

} // namespace baander::client
