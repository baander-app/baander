#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/timer.h"

#include <expected>
#include <functional>
#include <optional>
#include <string>

namespace baander::client {

/** The reason with which the server refuses an episode that it has yet to get from its publisher. */
inline constexpr const char *kFileAwaited = "file_awaited";

/**
 * Has the server get the file of a podcast episode, and asks once a second how far it is, because no live update tells
 * that. A few looks in a row without an answer are a lost connection, which ends this.
 */
class EpisodeFile
{
public:
    struct Progress
    {
        /** The episode can play. */
        bool isHere = false;
        /** Nothing while the size is not known. */
        std::optional<int> percent;
    };
    /** Hears every answer. The last one is that the file is here, or a failure with a sentence for the listener. */
    using Report = std::function<void(const std::expected<Progress, Failure> &)>;

    explicit EpisodeFile(Loop &loop);

    /** In place of the episode before. The client has to outlive this, or the next stop(). */
    void get(ApiClient &api, const std::string &publicId, Report report);
    /** Nothing is reported any more. The server goes on getting the file. */
    void stop();

private:
    struct Seen
    {
        std::string state;
        std::optional<int> percent;
        std::string failure;
    };

    static std::optional<Seen> seenFrom(const Json &answer);
    void ask(ApiRequest request);
    void received(const std::expected<Seen, Failure> &seen);
    void finish(const std::expected<Progress, Failure> &outcome);

    Loop &loop_;
    ApiClient *api_ = nullptr;
    std::string path_;
    Report report_;
    /** The server has taken the request. */
    bool isAsked_ = false;
    int unanswered_ = 0;
    Timer nextLook_;
    /** Ends with each episode. */
    Scope scope_;
};

} // namespace baander::client
