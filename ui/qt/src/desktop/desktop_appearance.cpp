#include "desktop/desktop_appearance.h"

#include "baander/client/settings/appearance.h"
#include "desktop/desktop_settings.h"

namespace baander::desktop {

DesktopAppearance::DesktopAppearance(DesktopSettings &settings, QObject *parent)
    : QObject(parent)
    , settings_(settings)
    , accountMood_(settings.accountMood())
    , accent_(settings.accentColor())
    , followChoice_(settings.followsSystemTheme())
{
}

bool DesktopAppearance::followsSystem() const
{
    return client::followsSystemTheme(followChoice_, accountMood_.toStdString());
}

QString DesktopAppearance::mood() const
{
    return QString::fromStdString(client::shownMood(followsSystem(), accountMood_.toStdString(), systemLight_));
}

void DesktopAppearance::setSystemLight(bool light)
{
    if (systemLight_ == light) return;
    systemLight_ = light;
    emit changed();
}

void DesktopAppearance::readMood(const QString &mood)
{
    if (accountMood_ == mood) return;
    accountMood_ = mood;
    settings_.setAccountMood(mood);
    emit changed();
}

void DesktopAppearance::chooseMood(const QString &mood)
{
    followChoice_ = false;
    settings_.setFollowsSystemTheme(false);
    accountMood_ = mood;
    settings_.setAccountMood(mood);
    emit changed();
}

void DesktopAppearance::setAccent(const QString &accent)
{
    if (accent_ == accent) return;
    accent_ = accent;
    settings_.setAccentColor(accent);
    emit changed();
}

bool DesktopAppearance::setFollowsSystem(bool follows)
{
    if (!settings_.setFollowsSystemTheme(follows)) return false;
    followChoice_ = follows;
    emit changed();
    return true;
}

} // namespace baander::desktop
