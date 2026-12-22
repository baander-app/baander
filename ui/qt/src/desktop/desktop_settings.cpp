#include "desktop/desktop_settings.h"

namespace baander::desktop {

namespace {

const QString kHardwareDecoding = QStringLiteral("hardwareDecoding");
const QString kContextPanelWidth = QStringLiteral("contextPanelWidth");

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
    , contextPanelWidth_(settings_->value(kContextPanelWidth, 0).toInt())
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

bool DesktopSettings::setContextPanelWidth(int width)
{
    if (contextPanelWidth_ == width) return true;
    if (!save(kContextPanelWidth, width)) return false;
    contextPanelWidth_ = width;
    emit contextPanelWidthChanged();
    return true;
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
