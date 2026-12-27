#include "desktop/desktop_settings.h"

#include "desktop/window_placement.h"

#include <algorithm>

namespace baander::desktop {

namespace {

const QString kHardwareDecoding = QStringLiteral("hardwareDecoding");
const QString kRefreshRateMatching = QStringLiteral("refreshRateMatching");
const QString kKeepPlayingWhenClosed = QStringLiteral("keepPlayingWhenClosed");
const QString kDesktopNotifications = QStringLiteral("desktopNotifications");
const QString kClosingExplained = QStringLiteral("closingExplained");
const QString kContextPanelWidth = QStringLiteral("contextPanelWidth");
const QString kTextSize = QStringLiteral("textSize");
const QString kAccountMood = QStringLiteral("accountMood");
const QString kAccentColor = QStringLiteral("accentColor");
const QString kFollowsSystemTheme = QStringLiteral("followsSystemTheme");
const QString kShowsEastAsian = QStringLiteral("showsEastAsian");
const QString kWindowSize = QStringLiteral("window/size");
const QString kWindowPosition = QStringLiteral("window/position");
const QString kWindowMaximized = QStringLiteral("window/maximized");
constexpr int kSmallestTextSize = 100;
constexpr int kLargestTextSize = 130;

QString viewKey(const QString &account, const QString &name)
{
    return QStringLiteral("views/") + account + QLatin1Char('/') + name;
}

} // namespace

DesktopSettings::DesktopSettings(const QString &settingsFile, QObject *parent)
    : QObject(parent)
    , settings_(settingsFile.isEmpty()
          ? std::make_unique<QSettings>(QSettings::IniFormat, QSettings::UserScope,
                                        QStringLiteral("baander"), QStringLiteral("desktop"))
          : std::make_unique<QSettings>(settingsFile, QSettings::IniFormat))
    , hardwareDecoding_(settings_->value(kHardwareDecoding, true).toBool())
    , refreshRateMatching_(settings_->value(kRefreshRateMatching, true).toBool())
    , keepPlayingWhenClosed_(settings_->value(kKeepPlayingWhenClosed, true).toBool())
    , desktopNotifications_(settings_->value(kDesktopNotifications, true).toBool())
    , contextPanelWidth_(settings_->value(kContextPanelWidth, 0).toInt())
    , textSize_(std::clamp(settings_->value(kTextSize, kSmallestTextSize).toInt(), kSmallestTextSize, kLargestTextSize))
{
}

DesktopSettings::~DesktopSettings() = default;

bool DesktopSettings::setHardwareDecoding(bool enabled)
{
    if (hardwareDecoding_ == enabled) return true;
    if (!save(kHardwareDecoding, enabled)) return false;
    hardwareDecoding_ = enabled;
    emit hardwareDecodingChanged();
    return true;
}

bool DesktopSettings::setRefreshRateMatching(bool enabled)
{
    if (refreshRateMatching_ == enabled) return true;
    if (!save(kRefreshRateMatching, enabled)) return false;
    refreshRateMatching_ = enabled;
    emit refreshRateMatchingChanged();
    return true;
}

bool DesktopSettings::setKeepPlayingWhenClosed(bool enabled)
{
    if (keepPlayingWhenClosed_ == enabled) return true;
    if (!save(kKeepPlayingWhenClosed, enabled)) return false;
    keepPlayingWhenClosed_ = enabled;
    emit keepPlayingWhenClosedChanged();
    return true;
}

bool DesktopSettings::setDesktopNotifications(bool enabled)
{
    if (desktopNotifications_ == enabled) return true;
    if (!save(kDesktopNotifications, enabled)) return false;
    desktopNotifications_ = enabled;
    emit desktopNotificationsChanged();
    return true;
}

bool DesktopSettings::closingExplained() const
{
    return settings_->value(kClosingExplained, false).toBool();
}

bool DesktopSettings::setClosingExplained()
{
    return save(kClosingExplained, true);
}

bool DesktopSettings::setContextPanelWidth(int width)
{
    if (contextPanelWidth_ == width) return true;
    if (!save(kContextPanelWidth, width)) return false;
    contextPanelWidth_ = width;
    emit contextPanelWidthChanged();
    return true;
}

bool DesktopSettings::setTextSize(int percent)
{
    const int size = std::clamp(percent, kSmallestTextSize, kLargestTextSize);
    if (textSize_ == size) return true;
    if (!save(kTextSize, size)) return false;
    textSize_ = size;
    emit textSizeChanged();
    return true;
}

QString DesktopSettings::accountMood() const
{
    return settings_->value(kAccountMood).toString();
}

bool DesktopSettings::setAccountMood(const QString &mood)
{
    return save(kAccountMood, mood);
}

QString DesktopSettings::accentColor() const
{
    return settings_->value(kAccentColor).toString();
}

bool DesktopSettings::setAccentColor(const QString &accent)
{
    return save(kAccentColor, accent);
}

std::optional<bool> DesktopSettings::followsSystemTheme() const
{
    if (!settings_->contains(kFollowsSystemTheme)) return std::nullopt;
    return settings_->value(kFollowsSystemTheme).toBool();
}

bool DesktopSettings::setFollowsSystemTheme(bool follows)
{
    return save(kFollowsSystemTheme, follows);
}

bool DesktopSettings::showsEastAsian() const
{
    return settings_->value(kShowsEastAsian, false).toBool();
}

bool DesktopSettings::setShowsEastAsian()
{
    return showsEastAsian() || save(kShowsEastAsian, true);
}

WindowPlace DesktopSettings::windowPlace() const
{
    WindowPlace place{.size = settings_->value(kWindowSize).toSize(), .maximized = settings_->value(kWindowMaximized).toBool()};
    if (settings_->contains(kWindowPosition)) place.position = settings_->value(kWindowPosition).toPoint();
    return place;
}

bool DesktopSettings::setWindowPlace(const WindowPlace &place)
{
    settings_->setValue(kWindowSize, place.size);
    if (place.position) settings_->setValue(kWindowPosition, *place.position);
    else settings_->remove(kWindowPosition);
    return save(kWindowMaximized, place.maximized);
}

QString DesktopSettings::viewState(const QString &account, const QString &name) const
{
    return settings_->value(viewKey(account, name)).toString();
}

bool DesktopSettings::setViewState(const QString &account, const QString &name, const QString &json)
{
    return save(viewKey(account, name), json);
}

bool DesktopSettings::save(const QString &key, const QVariant &value)
{
    settings_->setValue(key, value);
    settings_->sync();
    return settings_->status() == QSettings::NoError;
}

} // namespace baander::desktop
