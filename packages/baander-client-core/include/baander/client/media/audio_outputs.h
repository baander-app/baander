#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/media/audio_settings.h"

#include <functional>
#include <map>
#include <string>
#include <vector>

namespace baander::client {

struct AudioOutput
{
    /** The player's name for it, which is the `outputKey` of an assignment; empty for the system default. */
    std::string name;
    std::string label;

    friend bool operator==(const AudioOutput &, const AudioOutput &) = default;
};

/**
 * Where this device plays music: one of the outputs its player found, or the system default. While
 * the chosen output is missing the default plays, and the output takes over again when it comes back.
 * The profile that the account assigned to the output on this device
 * (`/api/user/eq-output-assignments/`) is used with it.
 */
class AudioOutputs
{
public:
    explicit AudioOutputs(AudioSettings &settings) : settings_(settings) {}

    /** Another member's client, which stays alive until it is replaced, or none. */
    void setApiClient(ApiClient *api);
    /** This installation in the account's device list (`deviceId` of `/api/devices`). */
    void setDeviceId(std::string deviceId);
    /** Another account's choice as state() returned it; an empty one is the system default. */
    void restore(const Json &state);
    Json state() const;
    void setAvailable(std::vector<AudioOutput> outputs);
    /** Plays on one of the available outputs, or on the system default for an empty name. */
    void select(const std::string &name);
    /** Reads the account's assignments and profiles again, while an output is chosen. */
    void refresh();

    const std::vector<AudioOutput> &available() const { return available_; }
    /** Whether the outputs have been set since restore(). */
    bool isKnown() const { return known_; }
    const AudioOutput &selected() const { return selected_; }
    /** False while the chosen output is missing. */
    bool isConnected() const { return connected_ || selected_.name.empty(); }
    /** The output to play on; empty for the system default. */
    std::string output() const { return connected_ ? selected_.name : std::string(); }
    const std::string &deviceId() const { return deviceId_; }

    Signal<> availableChanged;
    /** The choice, or whether it is connected. */
    Signal<> selectedChanged;
    Signal<> deviceIdChanged;
    /** The chosen output is missing, and the system default plays. */
    Signal<std::string> lost;
    Signal<std::string> returned;

private:
    struct Assignment
    {
        std::string profileId;
        Json payload;
    };

    void followSelected();
    void useAssignment();
    void read(std::string path, std::function<void(const Json &data)> done);
    void readAssignments(const std::string &device, const Json &assignments, const Json &profiles);

    AudioSettings &settings_;
    ApiClient *api_ = nullptr;
    std::string deviceId_;
    std::vector<AudioOutput> available_;
    AudioOutput selected_;
    bool connected_ = false;
    bool known_ = false;
    bool missing_ = false;
    /** This device's assignments by output name, as last read. */
    std::map<std::string, Assignment> assignments_;
    /** The output and profile last put to use, so a profile chosen by hand stays until either changes. */
    std::string applied_;
    /** Ends with each refresh. */
    Scope reading_;
    Scope scope_;
};

} // namespace baander::client
