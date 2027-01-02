#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/loop.h"
#include "baander/client/library/book_view.h"
#include "baander/client/library/last_searches.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <memory>

namespace baander::client {

/** What the reader of issues and that of books know together about the account on this device. */
struct ReaderHabits
{
    /** All of them have to outlive it. */
    ReaderHabits(Storage &storage, Log &log, SignedInAccount &account) : bookViews(storage, log, account), searches(storage, log, account) {}

    BookViews bookViews;
    LastSearches searches;
};

/** `reader.*`: what both readers share, such as the last searches and the way of a pointer that asks for the controls. */
std::shared_ptr<ReaderHabits> addReaderNames(Registry &names, Loop &loop, SignedInAccount &account, Storage &storage, Log &log);

} // namespace baander::client
