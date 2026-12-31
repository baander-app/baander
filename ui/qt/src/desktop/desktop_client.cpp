#include "desktop/desktop_client.h"

#include "core/bridge/qt_loop_host.h"
#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_downloads.h"
#include "desktop/desktop_image_source.h"
#include "desktop/desktop_live.h"

#include "baander/client/app/book_names.h"
#include "baander/client/app/download_names.h"
#include "baander/client/app/reading_names.h"
#include "baander/client/app/server_names.h"

namespace baander::desktop {

DesktopClient::DesktopClient(DesktopAuthController *auth, DesktopLive *live, DesktopDownloads *downloads, client::PartyClient *party, QObject *parent)
    : ClientNames(parent)
{
    client::AccountSession &session = auth->session();
    client::addServerNames(registry_, core::appLoop(), session, live->updates(), auth->storage(), auth->log(), party);
    client::addDownloadNames(registry_, core::appLoop(), session.api(), live->updates(), downloads->core(), downloads->device());
    client::addReadingFileName(registry_, core::appLoop(), session.api(), files_);
    client::addBookFileName(registry_, core::appLoop(), session.api(), files_);
}

DesktopClient::~DesktopClient()
{
    emit ending();
}

QString DesktopClient::imageSource(const QString &url) const { return desktopImageSource(url); }

} // namespace baander::desktop
