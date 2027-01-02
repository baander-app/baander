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
 * `books.*`: the EPUB books of the server, the reader of a book, the member's marks, the search for words inside of books and
 * the corrections of an administrator. `search.books` finds books, authors and series by name. The storage keeps how each
 * account reads on this device. The books follow the changes that are made through `favorites`.
 */
void addBookNames(Registry &names, Loop &loop, SignedInAccount &account, LiveUpdates &live, Storage &storage, Log &log,
                  std::shared_ptr<Favorites> favorites, std::shared_ptr<ReaderHabits> habits);

/**
 * `books.saveFile`: stores the original file of `bookId` at `path`, which the person has chosen. It is for an app with files,
 * so an app adds it itself.
 */
void addBookFileName(Registry &names, Loop &loop, ApiClient &api, Files &files);

} // namespace baander::client
