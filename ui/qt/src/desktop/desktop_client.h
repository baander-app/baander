#pragma once

#include "desktop/client_names.h"

namespace baander::desktop {

class DesktopAuthController;
class DesktopLive;

/** What the signed-in desktop account can read and do. */
class DesktopClient : public ClientNames
{
    Q_OBJECT

public:
    /** Both have to outlive it. */
    DesktopClient(DesktopAuthController *auth, DesktopLive *live, QObject *parent = nullptr);
    ~DesktopClient() override;
};

} // namespace baander::desktop
