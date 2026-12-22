#pragma once

#include <QObject>
#include <QSettings>
#include <QString>

#include <memory>

namespace baander::desktop {

/**
 * Settings of this installation of the desktop client, kept in the shared IniFormat user
 * settings (`baander`/`desktop`).
 */
class DesktopSettings : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool hardwareDecoding READ hardwareDecoding NOTIFY hardwareDecodingChanged)

public:
    explicit DesktopSettings(const QString &settingsFile = {}, QObject *parent = nullptr);
    ~DesktopSettings() override;

    /** True until it is switched off. */
    bool hardwareDecoding() const { return hardwareDecoding_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setHardwareDecoding(bool enabled);

signals:
    void hardwareDecodingChanged();

private:
    std::unique_ptr<QSettings> settings_;
    bool hardwareDecoding_ = true;
};

} // namespace baander::desktop
