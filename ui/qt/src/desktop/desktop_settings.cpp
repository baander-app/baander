#include "desktop/desktop_settings.h"

namespace baander::desktop {

namespace {

const QString kHardwareDecoding = QStringLiteral("hardwareDecoding");

} // namespace

DesktopSettings::DesktopSettings(const QString &settingsFile, QObject *parent)
    : QObject(parent)
    , settings_(settingsFile.isEmpty()
          ? std::make_unique<QSettings>(QSettings::IniFormat, QSettings::UserScope,
                                        QStringLiteral("baander"), QStringLiteral("desktop"))
          : std::make_unique<QSettings>(settingsFile, QSettings::IniFormat))
    , hardwareDecoding_(settings_->value(kHardwareDecoding, true).toBool())
{
}

DesktopSettings::~DesktopSettings() = default;

bool DesktopSettings::setHardwareDecoding(bool enabled)
{
    if (hardwareDecoding_ == enabled) return true;
    settings_->setValue(kHardwareDecoding, enabled);
    settings_->sync();
    if (settings_->status() != QSettings::NoError) return false;
    hardwareDecoding_ = enabled;
    emit hardwareDecodingChanged();
    return true;
}

} // namespace baander::desktop
