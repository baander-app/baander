#include "baander/client/downloads/transfers.h"

#include "baander/client/api/answer.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

using namespace transfer_failure;

constexpr std::int64_t kSpaceCheckBytes = 8 * 1024 * 1024;
constexpr milliseconds kProgressInterval{250};
constexpr milliseconds kFirstPause{2000};
constexpr milliseconds kLongestPause{60'000};
constexpr int kMostFailures = 30;
constexpr std::string_view kConverted = "mp4";

bool isSha256(std::string_view text)
{
    return text.size() == 64 && text.find_first_not_of("0123456789abcdef") == std::string_view::npos;
}

std::string_view refusalCode(int status)
{
    switch (status) {
    case 403: return kUrlRefused;
    case 409: return kSourceChanged;
    case 410: return kReleased;
    default: return kHttpError;
    }
}

struct ContentRange
{
    std::int64_t start = 0;
    /** 0 when the server does not know it. */
    std::int64_t total = 0;
};

/** `bytes 200-499/500`, or with `*` for a total that the server does not know */
std::optional<ContentRange> readContentRange(std::string_view header)
{
    constexpr std::string_view kUnit = "bytes ";
    header = trimmed(header);
    const std::size_t dash = header.find('-');
    const std::size_t slash = header.find('/');
    if (!header.starts_with(kUnit) || dash == std::string_view::npos || slash == std::string_view::npos || slash < dash) return std::nullopt;
    const auto start = wholeNumber(header.substr(kUnit.size(), dash - kUnit.size()));
    const auto last = wholeNumber(header.substr(dash + 1, slash - dash - 1));
    const std::string_view size = header.substr(slash + 1);
    const auto total = size == "*" ? std::optional<std::int64_t>(0) : wholeNumber(size);
    if (!start || !last || !total) return std::nullopt;
    return ContentRange{.start = *start, .total = *total};
}

/** The file name in a `Content-Disposition` header, whose extension names an original's container. */
std::string attachmentName(std::string_view header)
{
    constexpr std::string_view kParameter = "filename=";
    const std::size_t at = lowered(header).find(kParameter);
    if (at == std::string_view::npos) return {};
    const std::string_view value = header.substr(at + kParameter.size());
    if (!value.starts_with('"')) return std::string(trimmed(value.substr(0, value.find(';'))));
    std::string name;
    for (std::size_t i = 1; i < value.size() && value[i] != '"'; ++i) {
        if (value[i] == '\\' && i + 1 < value.size()) ++i;
        name += value[i];
    }
    return name;
}

} // namespace

DownloadTransfers::DownloadTransfers(Loop &loop, Http &http, Files &files, DownloadManifest &manifest, Log &log)
    : loop_(loop), http_(http), files_(files), manifest_(manifest), log_(log)
{
}

std::expected<void, Failure> DownloadTransfers::start(const DownloadAccount &account, const TransferRequest &request)
{
    const std::string sha256 = lowered(request.sha256);
    if (!isServerId(request.downloadId) || !isServerId(request.videoId) || !isSha256(sha256) || request.url.empty()) {
        return refused("download_not_ready", "The server has not prepared this download.");
    }
    const auto server = Url::parse(account.serverOrigin);
    const auto address = Url::parse(request.url);
    const Url url = server && address ? server->resolved(*address) : Url();
    if (downloadOrigin(url) != account.serverOrigin) {
        return refused("download_elsewhere", "The download address is not on this account's server.");
    }
    endWaiting(account, request.downloadId);
    if (find(account, request.downloadId) != nullptr) return {};

    auto existing = manifest_.entry(account, request.downloadId);
    DownloadEntry gone;
    if (existing && existing->status == DownloadStatus::Ready) {
        if (files_.size(existing->path())) return {};
        gone = *std::exchange(existing, std::nullopt);
    }
    const std::string folder = existing ? existing->folder : manifest_.folder();
    if (!files_.createFolder(folder)) {
        return refused("download_not_stored", "Could not create the downloads folder " + folder + '.');
    }

    DownloadEntry entry = existing.value_or(DownloadEntry());
    if (!existing) {
        entry.downloadId = request.downloadId;
        entry.title = gone.title;
        entry.positionSeconds = gone.positionSeconds;
        if (entry.title.name.empty()) entry.title.name = request.videoId;
        entry.folder = folder;
        entry.createdAt = loop_.wallNow();
    }
    if (!trimmed(request.title.name).empty()) entry.title.name = request.title.name;
    if (!request.title.kind.empty()) {
        entry.title.kind = request.title.kind;
        entry.title.id = request.title.id;
    }
    entry.order = request.order;
    if (request.sizeBytes > 0) entry.sizeBytes = request.sizeBytes;
    entry.videoId = request.videoId;
    entry.url = url.text();
    entry.original = request.original;
    // The part has bytes of a file that the server has prepared again since.
    if (existing && existing->sha256 != sha256) {
        discardPart(entry);
        entry.sizeBytes = request.sizeBytes;
    }
    entry.sha256 = sha256;

    if (!existing) {
        // Frees the name of a finished file that is gone.
        manifest_.remove(account, entry.downloadId);
        const std::string_view named = trimmed(stemOf(request.fileName));
        const std::string container = entry.original ? videoExtension(request.fileName) : std::string();
        entry.fileName = chooseFileName(files_, entry.folder, named.empty() ? entry.title.name : named, container.empty() ? kConverted : container,
                                        manifest_.usedPaths());
        if (const auto saved = manifest_.put(account, entry); !saved) {
            manifest_.remove(account, entry.downloadId);
            return refused("download_not_stored", saved.error());
        }
    }
    launch(account, std::move(entry));
    return {};
}

bool DownloadTransfers::resume(const DownloadAccount &account, std::string_view downloadId)
{
    endWaiting(account, downloadId);
    if (find(account, downloadId) != nullptr) return true;
    auto entry = manifest_.entry(account, downloadId);
    if (!entry || entry->status == DownloadStatus::Ready) return false;
    launch(account, *std::move(entry));
    return true;
}

void DownloadTransfers::pause(const DownloadAccount &account, std::string_view downloadId)
{
    if (Transfer *transfer = find(account, downloadId)) endPaused(*transfer, DownloadPause::User);
}

bool DownloadTransfers::remove(const DownloadAccount &account, std::string_view downloadId)
{
    pause(account, downloadId);
    auto entry = manifest_.entry(account, downloadId);
    if (!entry) return false;
    if (entry->status != DownloadStatus::Ready && mayBeFinished(*entry)) {
        removeFinished(add(account, *std::move(entry)));
        return true;
    }
    if (!files_.remove(entry->status == DownloadStatus::Ready ? entry->path() : entry->partPath())) return false;
    forget(account, entry->downloadId);
    return true;
}

DownloadTransfers::Transfer *DownloadTransfers::find(const DownloadAccount &account, std::string_view downloadId)
{
    const auto found = std::ranges::find_if(transfers_, [&](const std::unique_ptr<Transfer> &transfer) {
        return !transfer->removing && transfer->entry.downloadId == downloadId && transfer->account == account;
    });
    return found == transfers_.end() ? nullptr : found->get();
}

void DownloadTransfers::endWaiting(const DownloadAccount &account, std::string_view downloadId)
{
    Transfer *transfer = find(account, downloadId);
    if (transfer != nullptr && transfer->next && transfer->next->isActive()) endPaused(*transfer, DownloadPause::Interrupted);
}

DownloadTransfers::Transfer &DownloadTransfers::add(const DownloadAccount &account, DownloadEntry entry)
{
    std::erase_if(transfers_, [&](const std::unique_ptr<Transfer> &transfer) {
        return transfer->removing && transfer->entry.downloadId == entry.downloadId && transfer->account == account;
    });
    auto transfer = std::make_unique<Transfer>();
    transfer->account = account;
    transfer->entry = std::move(entry);
    return *transfers_.emplace_back(std::move(transfer));
}

void DownloadTransfers::launch(const DownloadAccount &account, DownloadEntry entry)
{
    request(add(account, std::move(entry)));
}

bool DownloadTransfers::mayBeFinished(const DownloadEntry &entry) const
{
    const std::string path = entry.path();
    const std::int64_t size = files_.size(path).value_or(0);
    return size > 0 && size == entry.sizeBytes && !files_.exists(entry.partPath()) && manifest_.usedPaths().count(files_.caseFolded(path)) == 1;
}

void DownloadTransfers::removeFinished(Transfer &transfer)
{
    transfer.removing = true;
    transfer.digest = files_.sha256(transfer.entry.path(), [this, &transfer](const std::optional<std::string> &sha256) {
        const DownloadEntry &entry = transfer.entry;
        if (sha256 != entry.sha256 || files_.remove(entry.path())) forget(transfer.account, entry.downloadId);
        else log_.warning("Could not delete the finished file of download " + entry.downloadId + '.');
        drop(transfer);
    });
}

void DownloadTransfers::forget(const DownloadAccount &account, const std::string &downloadId)
{
    manifest_.remove(account, downloadId);
    scope_.post(loop_, [this, account, downloadId] { changed(account, downloadId); });
}

void DownloadTransfers::request(Transfer &transfer)
{
    DownloadEntry &entry = transfer.entry;
    if (entry.failure == kChecksumMismatch) discardPart(entry);
    entry.status = DownloadStatus::Transferring;
    entry.pause = DownloadPause::None;
    entry.failure.clear();
    if (!mayBeFinished(entry)) return fetch(transfer);
    entry.receivedBytes = entry.sizeBytes;
    save(transfer);
    transfer.digest = files_.sha256(entry.path(), [this, &transfer](const std::optional<std::string> &sha256) {
        if (sha256 == transfer.entry.sha256) endReady(transfer);
        else fetch(transfer);
    });
}

void DownloadTransfers::fetch(Transfer &transfer)
{
    DownloadEntry &entry = transfer.entry;
    entry.receivedBytes = files_.size(entry.partPath()).value_or(0);
    save(transfer);

    if (entry.receivedBytes > 0 && entry.receivedBytes == entry.sizeBytes) return verify(transfer);
    if (entry.sizeBytes > 0 && lacksSpace(entry)) return endPaused(transfer, DownloadPause::LowSpace);
    const auto url = Url::parse(entry.url);
    if (!url || downloadOrigin(*url) != transfer.account.serverOrigin) return endFailed(transfer, kUrlRefused);

    transfer.file = files_.writer();
    HttpRequest http;
    http.url = *url;
    // A content coding would make the byte ranges and the checksum describe other bytes.
    http.headers = {{"Accept-Encoding", "identity"}};
    if (entry.receivedBytes > 0) {
        http.headers.emplace_back("Range", "bytes=" + std::to_string(entry.receivedBytes) + '-');
        if (!entry.etag.empty()) http.headers.emplace_back("If-Range", entry.etag);
    }
    http.sink = transfer.file->sink();
    // The call belongs to the transfer and the transfer to this object, so no handler outlives them.
    transfer.call = http_.start(std::move(http), {
        .head = [this, &transfer](const HttpHead &head) { answered(transfer, head); },
        .stored = [this, &transfer](std::size_t bytes) { stored(transfer, bytes); },
        .done = [this, &transfer](const HttpResult &result) { received(transfer, result); },
    });
}

void DownloadTransfers::answered(Transfer &transfer, const HttpHead &head)
{
    DownloadEntry &entry = transfer.entry;
    const std::string etag(headerValue(head.headers, "ETag"));
    const bool otherFile = head.status == 416 || (head.status == 206 && !etag.empty() && !entry.etag.empty() && etag != entry.etag);
    if (otherFile && entry.receivedBytes > 0 && !std::exchange(transfer.startedAgain, true)) {
        release(transfer);
        discardPart(entry);
        return fetch(transfer);
    }

    if (head.status == 206) {
        const auto range = readContentRange(headerValue(head.headers, "Content-Range"));
        if (!range || range->start != entry.receivedBytes) return endFailed(transfer, kHttpError);
        if (range->total > 0) entry.sizeBytes = range->total;
        if (entry.etag.empty()) entry.etag = etag;
    } else if (head.status == 200) {
        if (const auto length = wholeNumber(trimmed(headerValue(head.headers, "Content-Length"))); length && *length > 0) entry.sizeBytes = *length;
        if (entry.receivedBytes == 0 && entry.original) {
            const std::string extension = videoExtension(attachmentName(headerValue(head.headers, "Content-Disposition")));
            if (!extension.empty() && extensionOf(entry.fileName) != extension) {
                entry.fileName = chooseFileName(files_, entry.folder, stemOf(entry.fileName), extension, manifest_.usedPaths());
            }
        }
        // An earlier part must never be stored under the validator of this file.
        discardPart(entry);
        entry.etag = etag;
    } else if (isTransientStatus(head.status)) {
        return tryLater(transfer, kHttpError, retryAfterOf(head.headers, loop_.wallNow()));
    } else {
        return endFailed(transfer, refusalCode(head.status));
    }

    entry.failure.clear();
    save(transfer);
    if (lacksSpace(entry)) return endPaused(transfer, DownloadPause::LowSpace);
    if (!transfer.file->open(entry.partPath(), entry.receivedBytes)) return endFailed(transfer, kStorageError);
    transfer.lastProgress = loop_.now();
    transfer.call->receive(HttpBody::Sink);
}

void DownloadTransfers::stored(Transfer &transfer, std::size_t bytes)
{
    DownloadEntry &entry = transfer.entry;
    entry.receivedBytes += static_cast<std::int64_t>(bytes);
    transfer.failures = 0;
    if (entry.sizeBytes > 0 && entry.receivedBytes > entry.sizeBytes) {
        // It is not the file that was announced.
        release(transfer);
        discardPart(entry);
        return endFailed(transfer, kHttpError);
    }
    transfer.bytesSinceSpaceCheck += static_cast<std::int64_t>(bytes);
    if (transfer.bytesSinceSpaceCheck >= kSpaceCheckBytes) {
        transfer.bytesSinceSpaceCheck = 0;
        if (lacksSpace(entry)) return endPaused(transfer, DownloadPause::LowSpace);
    }
    if (loop_.now() - transfer.lastProgress < kProgressInterval) return;
    transfer.lastProgress = loop_.now();
    manifest_.update(transfer.account, entry);
    scope_.post(loop_, [this, account = transfer.account, id = entry.downloadId, received = entry.receivedBytes, size = entry.sizeBytes] {
        progressed(account, id, received, size);
    });
}

void DownloadTransfers::received(Transfer &transfer, const HttpResult &result)
{
    DownloadEntry &entry = transfer.entry;
    release(transfer);
    if (result.error == HttpError::NotStored) {
        return lacksSpace(entry) ? endPaused(transfer, DownloadPause::LowSpace) : endFailed(transfer, kStorageError);
    }
    if (result.error != HttpError::None || entry.receivedBytes < entry.sizeBytes) return tryLater(transfer, kNetworkError);
    entry.sizeBytes = entry.receivedBytes;
    save(transfer);
    verify(transfer);
}

void DownloadTransfers::verify(Transfer &transfer)
{
    transfer.digest = files_.sha256(transfer.entry.partPath(), [this, &transfer](const std::optional<std::string> &sha256) {
        verified(transfer, sha256);
    });
}

void DownloadTransfers::verified(Transfer &transfer, const std::optional<std::string> &sha256)
{
    DownloadEntry &entry = transfer.entry;
    if (!sha256) return endFailed(transfer, kStorageError);
    if (*sha256 != entry.sha256) return endFailed(transfer, kChecksumMismatch);

    DownloadEntry placed = entry;
    if (files_.exists(placed.path())) {
        // Another program took the name since the transfer started.
        placed.fileName = chooseFileName(files_, placed.folder, stemOf(entry.fileName), extensionOf(entry.fileName), manifest_.usedPaths());
    }
    if (!files_.rename(entry.partPath(), placed.path())) return endFailed(transfer, kStorageError);
    entry = std::move(placed);
    endReady(transfer);
}

bool DownloadTransfers::lacksSpace(const DownloadEntry &entry) const
{
    // While the size is unknown there has to be room until the next check.
    const std::int64_t missing = entry.sizeBytes > 0 ? entry.sizeBytes - entry.receivedBytes : kSpaceCheckBytes;
    if (missing <= 0) return false;
    const auto free = files_.freeSpace(entry.folder);
    return free && *free < missing;
}

void DownloadTransfers::discardPart(DownloadEntry &entry)
{
    files_.remove(entry.partPath());
    entry.receivedBytes = 0;
    entry.etag.clear();
}

void DownloadTransfers::release(Transfer &transfer)
{
    transfer.call.reset();
    transfer.digest.reset();
    if (!transfer.file) return;
    transfer.file.reset();
    transfer.entry.receivedBytes = files_.size(transfer.entry.partPath()).value_or(0);
}

void DownloadTransfers::tryLater(Transfer &transfer, std::string_view code, milliseconds atLeast)
{
    release(transfer);
    if (transfer.failures == kMostFailures) return endFailed(transfer, code);
    transfer.entry.failure = code;
    save(transfer);
    const milliseconds pause = std::min(kLongestPause, kFirstPause * (1 << std::min(transfer.failures, 5)));
    ++transfer.failures;
    transfer.next.emplace(loop_, [this, &transfer] { fetch(transfer); });
    transfer.next->start(std::max(pause, atLeast));
}

void DownloadTransfers::endReady(Transfer &transfer)
{
    transfer.entry.failure.clear();
    transfer.entry.status = DownloadStatus::Ready;
    transfer.entry.confirmationPending = true;
    end(transfer);
}

void DownloadTransfers::endPaused(Transfer &transfer, DownloadPause reason)
{
    transfer.entry.status = DownloadStatus::Paused;
    transfer.entry.pause = reason;
    transfer.entry.failure.clear();
    end(transfer);
}

void DownloadTransfers::endFailed(Transfer &transfer, std::string_view code)
{
    transfer.entry.status = DownloadStatus::Failed;
    transfer.entry.failure = code;
    end(transfer);
}

void DownloadTransfers::end(Transfer &transfer)
{
    release(transfer);
    save(transfer);
    drop(transfer);
}

void DownloadTransfers::drop(Transfer &transfer)
{
    std::erase_if(transfers_, [&transfer](const std::unique_ptr<Transfer> &other) { return other.get() == &transfer; });
}

void DownloadTransfers::save(Transfer &transfer)
{
    DownloadEntry &entry = transfer.entry;
    entry.updatedAt = loop_.wallNow();
    if (const auto saved = manifest_.put(transfer.account, entry); !saved) {
        log_.warning("Could not save the state of download " + entry.downloadId + ": " + saved.error());
    }
    scope_.post(loop_, [this, account = transfer.account, id = entry.downloadId] { changed(account, id); });
}

} // namespace baander::client
