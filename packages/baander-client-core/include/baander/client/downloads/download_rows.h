#pragma once

#include "baander/client/base/json.h"
#include "baander/client/downloads/local_downloads.h"

#include <string>
#include <string_view>

namespace baander::client {

/** The server's `device` as lists name it: `publicId`, `name` and `isThis`, whether it is this installation. */
Json describeDevice(const Json &device, std::string_view installationId);

/** Whether the server prepares or keeps a file for this download, so that it can be deleted there. */
bool isKeptByServer(const Json &server);
/** Whether the file is ready there, also for a device that has fetched it before. */
bool isReadyOnServer(const Json &server);

/**
 * The title in an item of `GET /api/downloads`, with the series and the place of an episode in its name.
 * Kind and id are empty unless playback can be reported for them, and all of it when the title is gone.
 */
DownloadTitle titleInItem(const Json &server);

/** What an item of `GET /api/downloads` was asked for. */
DownloadOrder orderInItem(const Json &server);

/** A download that the server, this device or both know. */
struct KnownDownload
{
    /** An item of `GET /api/downloads`, or null when the server has let go of its copy or was not asked. */
    Json server;
    /** It is null because the server's list has not been read, so that the server may have the download. */
    bool unread = false;
    /** Null while the file is not here. */
    const DownloadRow *local = nullptr;
    /** The title it was asked for, when this device has kept it. Another one has the server's. */
    std::string title;
};

/**
 * The row that a list shows of it: its state on the server until the file is here, then its state on this
 * device. The package's README lists the members. `devices` are described ones.
 */
Json describeDownload(const KnownDownload &download, const Json::Array &devices);

} // namespace baander::client
