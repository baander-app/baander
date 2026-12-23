#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/timer.h"
#include "baander/client/downloads/local_downloads.h"
#include "baander/client/downloads/offline_progress.h"
#include "baander/client/downloads/transfers.h"

#include <cstdint>
#include <expected>
#include <initializer_list>
#include <memory>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

struct AccountDownloadsOptions
{
    /** Used until the person picks a folder. */
    std::string defaultFolder;
    /** How long an undelivered confirmation or progress report waits for the next attempt. */
    milliseconds retryInterval = std::chrono::minutes(1);
};

/**
 * The downloads on this device as one account sees them. That is the signed-in member; signed out it is
 * the only account with downloads here, or the one passed to show(). Nothing of another account is
 * shown, changed or sent.
 *
 * It tells the server about verified files and sends it the progress made offline: when a member signs
 * in, after each finished file or new report, and again after `retryInterval` while a delivery fails.
 *
 * A device without lasting files has no downloads: it passes no Files, available() is false, and every
 * action is refused.
 */
class AccountDownloads final : public LocalDownloads
{
public:
    using Options = AccountDownloadsOptions;

    AccountDownloads(Loop &loop, ApiClient &api, Http &http, Storage &storage, Files *files, Log &log, Options options);
    ~AccountDownloads() override;

    bool available() const { return noFiles_ == nullptr; }

    /** The public id of the member who signed in at the client's server, or nothing after a sign-out. */
    void setMember(std::optional<std::string> userId);
    /** Shows one of accounts() while nobody is signed in, until somebody is. */
    void show(std::optional<DownloadAccount> account);

    const std::optional<DownloadAccount> &shown() const { return shown_; }
    bool online() const override { return online_; }
    /** Those with downloads or undelivered progress on this device. */
    const std::vector<DownloadAccount> &accounts() const { return accounts_; }
    const std::vector<DownloadRow> &rows() const override { return rows_; }
    std::string folder() const override { return manifest_.folder(); }
    std::int64_t storedBytes() const override { return storedBytes_; }
    std::optional<std::int64_t> freeBytes() const override { return freeBytes_; }

    void rememberTitle(std::string_view downloadId, DownloadTitle title) override;
    std::optional<DownloadTitle> titleOf(std::string_view downloadId) const override;
    DownloadIds deleted() const override;
    void setDeleted(DownloadIds downloadIds) override;

    std::expected<void, Failure> start(const Json &download, std::optional<DownloadTitle> title = {}) override;
    void pause(std::string_view downloadId);
    std::expected<void, Failure> resume(std::string_view downloadId) override;
    std::expected<void, Failure> remove(std::string_view downloadId) override;
    /** The path of a finished file that is still there. */
    std::expected<std::string, Failure> file(std::string_view downloadId);
    /** Stores later downloads in this folder. Files that exist stay where they are. */
    std::expected<void, Failure> setFolder(std::string folder);
    /** Looks for files that went or came back without the app, and at the free space. */
    void refresh();

    /**
     * Keeps the place of an offline playback, observed now, for the next one, and sends it when the file's
     * account is signed in. The action is `pause` or `end`. False when the title behind the file is
     * unknown, which the server needs.
     */
    bool reportProgress(std::string_view downloadId, double positionSeconds, std::string_view action);
    /** Delivers what waits for the signed-in member now. */
    void sync();

    Signal<> accountsChanged;
    /** The server refused a progress report for good, as for a deleted video. */
    Signal<const std::string &> progressDropped;

private:
    std::optional<DownloadAccount> signedIn() const;
    std::optional<DownloadAccount> accountToShow() const;
    std::optional<DownloadAccount> ownerOf(std::string_view downloadId) const;
    /** Whether the stored or the free bytes are others than before. */
    bool measure();
    void announce(std::initializer_list<std::pair<bool, const Signal<> *>> changes);
    void entryChanged(const DownloadAccount &account, const std::string &downloadId);
    void entryProgressed(const DownloadAccount &account, const std::string &downloadId, std::int64_t received, std::int64_t size);
    void confirm(const DownloadAccount &account, const DownloadEntry &entry);
    void sendNextReport(const DownloadAccount &account);
    void deliverLater();

    Loop &loop_;
    ApiClient &api_;
    milliseconds retryInterval_;
    /** Stands in where the app has none. */
    std::unique_ptr<Files> noFiles_;
    Files &files_;
    DownloadManifest manifest_;
    OfflineProgress progress_;
    DownloadTransfers transfers_;
    Timer retry_;

    /** Set while somebody is signed in. */
    std::optional<std::string> member_;
    std::optional<DownloadAccount> chosen_;
    std::optional<DownloadAccount> shown_;
    bool online_ = false;
    std::vector<DownloadAccount> accounts_;
    std::vector<DownloadRow> rows_;
    std::int64_t storedBytes_ = 0;
    std::optional<std::int64_t> freeBytes_;

    /** Counts sign-ins and sign-outs: the answer to an earlier session starts nothing in this one. */
    std::uint64_t session_ = 0;
    std::set<std::string, std::less<>> confirming_;
    bool sendingReport_ = false;
    Scope scope_;
};

} // namespace baander::client
