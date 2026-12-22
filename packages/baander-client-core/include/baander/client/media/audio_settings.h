#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"

#include <string>
#include <vector>

namespace baander::client {

/**
 * The layers of audio settings one account can hear, each as the payload of
 * `/api/user/audio-preferences/`. An unsaved draft covers the active profile, and the profile covers
 * the saved preferences, so a layer can be replaced while a higher one stays audible.
 */
class AudioSettings
{
public:
    /** The account's saved preferences as last read; empty before the first answer. */
    const Json &saved() const { return saved_; }
    int savedVersion() const { return savedVersion_; }
    /** The EQ profile in use; empty while the saved preferences are. */
    const std::string &profileId() const { return profileId_; }
    const Json &profile() const { return profile_; }
    /** Edits that nothing has stored; empty without any. */
    const Json &draft() const { return draft_; }
    /** The saved version the draft started from. */
    int draftVersion() const { return draftVersion_; }
    /** The profile the draft started from; empty for the saved preferences. */
    const std::string &draftProfileId() const { return draftProfileId_; }

    const Json &audible() const { return !draft_.empty() ? draft_ : !profileId_.empty() ? profile_ : saved_; }

    void setSaved(Json payload, int version);
    /** A payload without `schemaVersion` holds some settings only; the saved ones fill in the rest. */
    void useProfile(std::string id, const Json &payload);
    void useSaved();
    /** An empty payload changes nothing. */
    void setDraft(Json payload, int version, std::string profileId = {});
    void discardDraft();
    /** Forgets every layer, for another account. */
    void reset();

    Signal<> savedChanged;
    Signal<> profileChanged;
    Signal<> draftChanged;
    /** Comes after the signal of the layer. */
    Signal<> audibleChanged;

private:
    void announce(std::vector<Signal<> *> changed, const Json &previouslyAudible);

    Json saved_ = Json::object();
    int savedVersion_ = 0;
    std::string profileId_;
    Json profile_ = Json::object();
    Json draft_ = Json::object();
    int draftVersion_ = 0;
    std::string draftProfileId_;
    Scope scope_;
};

} // namespace baander::client
