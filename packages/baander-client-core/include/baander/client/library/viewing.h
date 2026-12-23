#pragma once

#include "baander/client/library/resource.h"

namespace baander::client {

/** Adds what a page says about a row to resume or to watch next; the package's README lists it. */
void describeViewingItem(Json &item);

/** The movies and episodes the member has begun, with the parameter `kind` for one of the two. */
ResourceRequest continueWatchingRequest();
ResourceRequest upNextRequest();

} // namespace baander::client
