#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/downloads/local_downloads.h"
#include "baander/client/downloads/requests.h"
#include "baander/client/library/reload_schedule.h"
#include "baander/client/library/resource.h"

#include <expected>
#include <functional>
#include <optional>
#include <set>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The downloads of the account that is shown: what the server has of them joined with the files on this
 * device. A download that the server has finished for this device is fetched by itself, once. Signed out,
 * or while the server does not answer, the files here stay listed.
 *
 * Every screen shows the same list. It is read while one watches, and again when the server tells of a
 * change that one can see.
 */
class DownloadList
{
public:
    /** All of them have to outlive it. */
    DownloadList(Loop &loop, ApiClient &api, LiveUpdates &live, LocalDownloads &local, DownloadRequests &requests);
    ~DownloadList();

    /** A screen watches the list from here to close(). It begins anew: what was hidden is there again. */
    void open();
    void close();
    /** Each screen that watches says so once when it is shown, and once when it is not any more. */
    void setShown(bool shown);
    void setHeld(bool held);
    /** Reads again and says so, as after a failure. */
    void retry();
    /** Reads again and keeps what is shown until the answer is there. */
    void refresh();

    /**
     * Rows as describeDownload() makes them, and `busy` while a change of one is on its way. The value has the
     * `devices`, and a `problem` when a file could not be fetched by itself. A failure leaves the rows.
     */
    ResourceState state() const;
    Signal<> changed;

    using Done = std::function<void(std::expected<Json, Failure>)>;

    /** Fetches the file to this device, or goes on with a transfer that has stopped. */
    std::expected<void, Failure> fetch(const std::string &downloadId);
    /** Lets the server prepare a failed download again. A source that has changed makes another download of it. */
    void prepareAgain(const std::string &downloadId, Done done);
    /**
     * Deletes the file here and, signed in, the server's copy. The row is gone at once, and comes back when the
     * server refuses. What the server still has after it is not fetched by itself any more.
     */
    void remove(const std::string &downloadId, Done done);
    /** Hides the row until the list is opened again. */
    void hide(const std::string &downloadId);

private:
    const Json *find(std::string_view downloadId) const;
    /** Whether there is a screen to read for, and a server to ask. */
    bool isRead() const { return screens_ > 0 && local_.online(); }
    void startAnew();
    void read();
    void show(Json::Array downloads);
    void fail(Failure failure);
    /** Ends the read that is on its way, whose answer may not know of a change. */
    void drop();
    /** A change that the server answers. The answer has the download as it is now. */
    void change(ApiRequest request, std::function<void(const ApiAnswer &)> answered);
    void adopt(const Json &download);
    /** Also while the server has not told what it has. */
    bool mayBeKeptByServer(std::string_view downloadId) const;
    void fetchFinished();
    void sample();
    void updateSchedule();

    Loop &loop_;
    ApiClient &api_;
    LocalDownloads &local_;
    DownloadRequests &requests_;

    Json::Array downloads_;
    /** Whether the server's list has been read since this one began. */
    bool known_ = false;
    std::set<std::string, std::less<>> hidden_;
    std::set<std::string, std::less<>> busy_;
    /** Those that were fetched by themselves or deleted here: neither is fetched by itself again. */
    std::set<std::string, std::less<>> settled_;
    std::string problem_;
    bool loading_ = false;
    bool outdated_ = false;
    std::optional<Failure> failure_;

    /** The screens that watch, those that are shown, and those that hold it. */
    int screens_ = 0;
    int shown_ = 0;
    int holds_ = 0;
    /** Changes that the server has not answered. */
    int changes_ = 0;
    int reading_ = 0;
    int lastRead_ = 0;
    ReloadSchedule schedule_;
    Scope scope_;
};

} // namespace baander::client
