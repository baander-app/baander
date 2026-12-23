#pragma once

#include "../desktop/desktop_test_helpers.h"

namespace preview_test {

inline constexpr int kTimeoutMs = 20'000;

/** One installation of the desktop client, signed in with its own key and data directory. */
struct Installation : desktop_test::Fixture
{
    std::unique_ptr<desktop_test::DesktopAuthController> auth;

    explicit Installation(const QUrl &server)
    {
        setServerUrl(server.toString());
        auth = controller();
    }

    /** The preview's accounts have their name as the password. */
    bool signIn(const QString &name = QStringLiteral("user"))
    {
        return desktop_test::login(*auth, name + QStringLiteral("@baander.test"), name);
    }
};

} // namespace preview_test
