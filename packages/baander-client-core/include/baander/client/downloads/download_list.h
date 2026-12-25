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

#include <cstdint>
#include <expected>
#include <functional>
#include <optional>
#include <set>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The downloads of the account that is shown: those that the server prepares or keeps a file of, those that
 * ended there without reaching a device, and the files on this device. A download that the server has
 * finished for this device is fetched by itself, once, and a transfer that the client's end or the network
 * stopped goes on. Signed out, or while the server does not answer, the files here stay listed.
 *
 * Every screen shows the same list. What the server prepares or keeps is read again when it tells of a
 * change: soon while a screen shows the list, and now and then while none does, for the files to fetch. The
 * undelivered ones come in pages while a screen shows them, and again when their number has changed or a
 * download has moved between the two.
 */
class DownloadList
{
public:
    /** All of them have to outlive it. */
    DownloadList(Loop &loop, ApiClient &api, LiveUpdates &live, LocalDownloads &local, DownloadRequests &requests);
    ~DownloadList();

    /** A screen begins to watch the list. It begins anew: what was hidden is there again. */
    void open();
    /** Each screen that watches says so once when it is shown, and once when it is not any more. */
    void setShown(bool shown);
    void setHeld(bool held);
    /** Reads again and says so, as after a failure. */
    void retry();
    /** Reads again and keeps what is shown until the answer is there. */
    void refresh();
    /** Reads the next page of the undelivered downloads, or the first one after it has failed. */
    void more();

    /**
     * Rows as describeDownload() makes them, the newest first, and `busy` while a change of one is on its way.
     * The value has the `devices`, and a `problem` when a file could not be fetched by itself. A failure leaves
     * the rows. The list is complete when no undelivered download is left to read.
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
    void startAnew();
    void read();
    void readDownloads(int id);
    void show(const Json &answer);
    /** The download is no longer a kept one. Its row stays until the undelivered ones are read. */
    void leave(Json download);
    /** Reads the undelivered downloads when a screen shows them and what was read of them is old. A read that is on its way ends first. */
    void readUndelivered();
    bool isReadingUndelivered() const { return undelivered_.state().loading || undelivered_.state().refreshing; }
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

    /** Those that the server prepares or keeps a file of. */
    Json::Array kept_;
    /** Those that have left since the undelivered ones were read. */
    Json::Array left_;
    /** Whether the kept ones have been read since this list began. */
    bool known_ = false;
    Resource undelivered_;
    /** By the last answer about the kept ones. */
    std::int64_t undeliveredCount_ = 0;
    /** Whether `undelivered_` has a request: it has none while there are no such downloads. */
    bool undeliveredOpen_ = false;
    /** They may be others than those that were read last. */
    bool undeliveredOld_ = false;
    std::set<std::string, std::less<>> hidden_;
    std::set<std::string, std::less<>> busy_;
    /** Those that were fetched by themselves or deleted here: neither is fetched by itself again. */
    std::set<std::string, std::less<>> settled_;
    std::string problem_;
    bool loading_ = false;
    bool outdated_ = false;
    std::optional<Failure> failure_;

    /** The screens that are shown, and those that hold it. */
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
