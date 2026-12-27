#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/platform/http.h"

namespace baander::client {

/**
 * What an app needs before it has a server.
 *
 * The state `servers.nearby`: the `servers` that ServerAnnouncements lists, each with `name`, `url`, `version`,
 * `address` (of the sender) and `encrypted`. The app hands over each datagram that it receives as the body of
 * `servers.receive`, with its `sender`.
 *
 * `server.check` with `address` asks whether a Bånder server is there, without showing it anything of an account.
 * `resolved` has the IP addresses to which the app has resolved its name. It answers with the `address` as it would
 * be saved, the `name` by which the search has found this address, or an empty one, `localNetwork`, `encrypted`, and
 * the `notice` of addressNotice() with `noticeAbout`, what it is about. It fails with `server_address` for a text that
 * is no address, `no_baander_server` when something else answers, and what is wrong with the connection.
 */
void addServerSearchNames(Registry &names, Loop &loop, Http &http);

} // namespace baander::client
