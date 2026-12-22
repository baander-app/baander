#pragma once

#include <QObject>
#include <QSettings>
#include <QString>
#include <QVariant>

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
    Q_PROPERTY(int contextPanelWidth READ contextPanelWidth NOTIFY contextPanelWidthChanged)

public:
    explicit DesktopSettings(const QString &settingsFile = {}, QObject *parent = nullptr);
    ~DesktopSettings() override;

    /** True until it is switched off. */
    bool hardwareDecoding() const { return hardwareDecoding_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setHardwareDecoding(bool enabled);
    /** The width the context panel was dragged to; 0 until then. */
    int contextPanelWidth() const { return contextPanelWidth_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setContextPanelWidth(int width);
    /** What a page of `account` saved under `name`, as JSON text; empty when it saved nothing. */
    Q_INVOKABLE QString viewState(const QString &account, const QString &name) const;
    /** False when the settings file cannot be written. */
    Q_INVOKABLE bool setViewState(const QString &account, const QString &name, const QString &json);

signals:
    void hardwareDecodingChanged();
    void contextPanelWidthChanged();

private:
    bool save(const QString &key, const QVariant &value);

    std::unique_ptr<QSettings> settings_;
    bool hardwareDecoding_ = true;
    int contextPanelWidth_ = 0;
};

} // namespace baander::desktop
