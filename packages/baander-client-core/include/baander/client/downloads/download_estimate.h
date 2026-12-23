#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/downloads/local_downloads.h"
#include "baander/client/library/resource.h"

namespace baander::client {

/**
 * How large the file of a selection becomes. The server measures it with sample encodes, one member after
 * the other, and is asked until it has finished.
 */
class DownloadEstimate
{
public:
    /** The API client and the downloads have to outlive it. `body` is what the server's route takes. */
    DownloadEstimate(Loop &loop, ApiClient &api, const LocalDownloads &local, Json body);

    /** Asks a moment later, so that a number that is being typed is asked for once. */
    void open();
    void retry();

    /**
     * The value has a `text` from the beginning on. When it is there, `estimatedBytes`, a `qualityText`, and a
     * `spaceText` for a file that is larger than the free space of the downloads folder.
     */
    ResourceState state() const;
    Signal<> changed;

private:
    void ask();
    void send(ApiRequest request);
    void answered(const ApiAnswer &answer);

    Loop &loop_;
    ApiClient &api_;
    const LocalDownloads &local_;
    Json body_;
    /** The server's last word, or null. */
    Json estimate_;
    std::optional<Failure> failure_;
    bool loading_ = true;
    Timer next_;
    Scope scope_;
};

} // namespace baander::client
