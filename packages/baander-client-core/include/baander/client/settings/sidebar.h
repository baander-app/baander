#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The media types to offer, in their order: podcasts and audiobooks only beside a library of them, and `ebooks`, which the
 * apps call Reading, beside one of publications or books. A library of the server cannot hold concerts, so they are not offered yet.
 */
Json offeredMediaTypes(const Json &libraries);

/** Those of the offered media types that the account has a library of. */
Json filledMediaTypes(const Json &libraries);
/** What the account has to read: `issues` and `books`. Without a library of either it is issues, which then are none yet. */
Json readingKinds(const Json &libraries);

/**
 * The sections of a sidebar that nobody has changed, for `music`, `movies`, `tv`, `podcasts`, `audiobooks`,
 * `concerts` or `ebooks`. Any other medium has those of music.
 */
Json defaultSidebar(std::string_view mediaType);

/** The saved sections, or the default ones where the account has none. */
Json sidebarOf(const Json &saved, std::string_view mediaType);

/**
 * What the navigation shows of `sections`, which are what an editor changes: with a section of `tvLibraries` where
 * there are any, and for a guest, who cannot own a party room, with the invitations in the place of the rooms.
 */
Json shownSidebar(Json sections, bool guest, const Json &tvLibraries);

/** The page whose entry of the navigation stands for this one. An open issue belongs to the list of all titles. */
std::string sidebarPlace(std::string_view path);

/** The links at the bottom of the sidebar, in their order: `key`, `label`, `icon` and `route` of each. */
Json pinnedLinks(bool admin);

/**
 * The sections with one more item at the end of `sectionId`, or of the first section when that is empty.
 * The item has `type`, `label`, `icon` and `route`; a `panel_action` opens the panel's `tab` instead of a route.
 */
std::expected<Json, Failure> withSidebarItem(Json sections, const std::string &sectionId, const Json &item, const std::string &itemId);

} // namespace baander::client
