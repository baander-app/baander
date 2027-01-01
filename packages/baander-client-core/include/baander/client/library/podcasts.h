#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/time.h"
#include "baander/client/library/issue_label.h"

#include <chrono>
#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** Each adds what a page says about the row or the value to the server's members; the package's README lists them. */
void describePodcastShow(Json &show);
void describePodcastEpisode(Json &episode, const DateWords &words);
void describePodcastReview(Json &review, const DateWords &words);

/** Who looks at a show, and what their clock and their words for dates are. */
struct ShowViewer
{
    bool isAdministrator = false;
    DateWords words;
    std::chrono::minutes utcOffset{0};
};
/** Adds to a show `mayEnd`, whether the viewer may end its subscription, and `unansweredText`, empty while its feed answers. */
void describeFeed(Json &show, const ShowViewer &viewer, WallTime now);
/**
 * Adds to the `feed` of a show that an administrator sees `lines`, each a `text` and the moment `at` to write behind it or
 * null, and `failureText`, which says what went wrong at the last reading.
 */
void describeAdministeredShow(Json &show);
/**
 * Adds to a member's subscriptions `canSubscribe`, `canCreateLibrary`, `emptyText` for a page without podcasts, `canExport`,
 * and to each of the `libraries` the `sharedText` that says who will see a podcast in it. The `list`, what is left of the
 * lists from other apps, gets `waitingText`, `refusedText` and `refusedAction`, each empty without such podcasts, and keeps
 * no address, which can hold the key of the member.
 */
void describeSubscriptions(Json &subscriptions, bool isAdministrator);
/** What becomes of the podcasts of a list, by the numbers `found`, `known` and `added` of the server. */
std::string broughtText(const Json &brought);
/** The `address` and the `library` to subscribe with, of what a member has entered. */
std::expected<Json, Failure> newSubscription(const Json &entered);
/** The question before a subscription ends, as `question`, `text`, `confirmText` and `cancelText`. One of the `libraries` is that of the show. */
Json endQuestion(const Json &show, const Json &libraries);

/**
 * The episodes under their seasons, `[{key, season, label, episodes}]`, parted where the season changes in the order they
 * came. One without a season, such as a trailer, stays with those around it.
 */
Json::Array episodesBySeason(const Json::Array &episodes);

/**
 * What a feed or a file says of a show or an episode, as `[{text, address}]`. Its text is no markup. A part that is a web
 * address has it as `address` too, and all others null.
 */
Json noteParts(std::string_view notes);

/** The forms that correct a show and an episode, as correctionForm() makes them. */
Json podcastShowForm(const Json &stored, const Json &entered);
Json podcastEpisodeForm(const Json &stored, const Json &entered);
/** What a correction sends of these forms, or what is wrong with them. */
std::expected<Json, Failure> podcastShowChanges(const Json &stored, const Json &entered);
std::expected<Json, Failure> podcastEpisodeChanges(const Json &stored, const Json &entered);

} // namespace baander::client
