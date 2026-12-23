#pragma once

#include "desktop/client_names.h"

namespace baander::client {
class PartyClient;
}

namespace baander::desktop {

class DesktopAuthController;
class DesktopDownloads;
class DesktopLive;

/** What the signed-in desktop account can read and do, and the downloads it has on this computer. */
class DesktopClient : public ClientNames
{
    Q_OBJECT

public:
    /** `party` follows the account's party. All of them have to outlive it. */
    DesktopClient(DesktopAuthController *auth, DesktopLive *live, DesktopDownloads *downloads, client::PartyClient *party, QObject *parent = nullptr);
    ~DesktopClient() override;

    /** The source for an Image: a picture that needs the account's credentials goes through DesktopImageProvider. */
    Q_INVOKABLE QString imageSource(const QString &url) const;
};

} // namespace baander::desktop
