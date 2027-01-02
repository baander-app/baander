#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/reader_names.h"
#include "baander/client/app/registry.h"
#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/loop.h"
#include "baander/client/library/favorites.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/platform/files.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <memory>

namespace baander::client {

/**
 * `reading.*`: the magazines and newspapers of the server, the reader of an issue, its bookmarks, the search for words on
 * the pages and the corrections of an administrator. `search.reading` finds titles and issues by name. The storage keeps
 * how each account reads on this device. The titles follow the changes that are made through `favorites`.
 */
void addReadingNames(Registry &names, Loop &loop, SignedInAccount &account, LiveUpdates &live, Storage &storage, Log &log,
                     std::shared_ptr<Favorites> favorites, std::shared_ptr<ReaderHabits> habits);

/**
 * `reading.saveFile`: stores the original file of `issueId` at `path`, which the person has chosen. It is for an app with
 * files, so an app adds it itself.
 */
void addReadingFileName(Registry &names, Loop &loop, ApiClient &api, Files &files);

} // namespace baander::client
