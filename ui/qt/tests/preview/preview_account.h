#pragma once

#include "preview_installation.h"

#include "desktop/desktop_client.h"
#include "desktop/desktop_downloads.h"
#include "desktop/desktop_live.h"

#include <optional>
#include <utility>

namespace preview_test {

/** An account that is signed in on the preview, with the names of its client. */
struct Account
{
    using Json = baander::client::Json;

    Account(const QUrl &server, const QString &name)
        : installation(server)
        , signedIn(installation.signIn(name))
        , live(installation.auth.get())
        , downloads(installation.auth.get(), {.defaultFolder = installation.directory.filePath(QStringLiteral("Videos")), .deviceCapabilities = [] {
            return QVariantMap{
                {QStringLiteral("containers"), QStringList{QStringLiteral("mp4"), QStringLiteral("matroska")}},
                {QStringLiteral("videoCodecs"), QStringList{QStringLiteral("h264"), QStringLiteral("hevc"), QStringLiteral("av1")}},
                {QStringLiteral("audioCodecs"), QStringList{QStringLiteral("aac"), QStringLiteral("flac"), QStringLiteral("opus")}},
                {QStringLiteral("maxBitDepth"), 10},
                {QStringLiteral("screenClass"), QStringLiteral("desktop")},
            };
        }})
        , names(installation.auth.get(), &live, &downloads, nullptr)
    {}

    baander::client::NamedOutcome call(const char *name, Json parameters = Json::object())
    {
        std::optional<baander::client::NamedOutcome> outcome;
        const baander::client::Connection running = names.registry().call(name, {.parameters = std::move(parameters)}, [&outcome](baander::client::NamedOutcome answer) {
            outcome = std::move(answer);
        });
        desktop_test::waitUntil([&] { return outcome.has_value(); }, kTimeoutMs);
        if (!outcome) return std::unexpected(baander::client::failure("no_answer", "There was no answer."));
        return std::move(*outcome);
    }

    Installation installation;
    bool signedIn;
    baander::desktop::DesktopLive live;
    baander::desktop::DesktopDownloads downloads;
    baander::desktop::DesktopClient names;
};

} // namespace preview_test
