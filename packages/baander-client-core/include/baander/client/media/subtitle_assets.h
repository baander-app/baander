#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/timer.h"
#include "baander/client/media/subtitle_file.h"

#include <expected>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** A subtitle file and the fonts it is drawn with. */
struct SubtitleAssets
{
    std::string bytes;
    /** `vtt` or `ass` */
    std::string format;
    std::string revision;
    std::string sourceRevision;
    std::vector<SubtitleFont> fonts;
};

struct SubtitleAssetRequest
{
    std::string videoId;
    std::string key;
    std::string party;
    /** Refuses any other revision of the subtitle. Empty takes the present one. */
    std::string revision;
    /** Read for an `ass` subtitle only, and of the same source revision as it. */
    std::vector<std::string> fontKeys;
};

/** The code of the failure when the subtitle is no longer the one that was listed. */
inline constexpr std::string_view kSubtitleChanged = "subtitle_changed";

/**
 * Reads one subtitle and its fonts, one after the other: each is signed for the member and then read
 * from its signed address without credentials. The server answers 503 while a worker prepares a file,
 * and signing and reading start over. A worker may have to read the whole film for its subtitle, which
 * can take many minutes, so there is no limit while the server says that it prepares the file; after any
 * other 503 they start over until the attempts are used up.
 */
class SubtitleAssetLoader
{
public:
    /** The failure's code is `subtitle_unavailable`, `subtitle_changed`, `subtitle_timeout` or `subtitle_failed`. */
    using Callback = std::function<void(const std::expected<SubtitleAssets, Failure> &)>;

    SubtitleAssetLoader(Loop &loop, ApiClient &api) : api_(api), retry_(loop, [this] { sign(); }) {}

    void setRetryPolicy(int attempts, milliseconds delay);
    /** Ends a load that still runs. `slow` is called at most once, when a file is still not ready after a few seconds. */
    void load(SubtitleAssetRequest request, Callback callback, std::function<void()> slow = {});
    /** No callback follows. */
    void cancel();

private:
    struct Grant
    {
        std::string url;
        std::string revision;
        std::string sourceRevision;
        std::string format;
        std::string mimeType;
    };

    static std::optional<Grant> readGrant(const Json &answer);

    bool wantsFont() const { return !assets_.format.empty(); }
    const std::string &wantedKey() const { return wantsFont() ? request_.fontKeys[assets_.fonts.size()] : request_.key; }
    /** Whether a file that is gone or refused means that another revision replaced it. */
    bool expectsRevision() const { return wantsFont() || !request_.revision.empty(); }

    void sign();
    void granted(const ApiAnswer &answer);
    void received(const Grant &grant, const ApiAnswer &answer);
    void prepares();
    void next();
    void fail(std::string_view code, int status);

    ApiClient &api_;
    /** How often a file in preparation is asked for before the wait counts as slow. */
    static constexpr int kSlowAfter = 3;

    int attempts_ = 30;
    milliseconds retryDelay_{1000};

    SubtitleAssetRequest request_;
    Callback callback_;
    std::function<void()> slow_;
    SubtitleAssets assets_;
    int attempt_ = 0;
    int preparing_ = 0;
    Timer retry_;
    Scope scope_;
};

} // namespace baander::client
