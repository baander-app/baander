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
    Q_PROPERTY(bool refreshRateMatching READ refreshRateMatching NOTIFY refreshRateMatchingChanged)
    Q_PROPERTY(int contextPanelWidth READ contextPanelWidth NOTIFY contextPanelWidthChanged)
    Q_PROPERTY(int textSize READ textSize NOTIFY textSizeChanged)

public:
    explicit DesktopSettings(const QString &settingsFile = {}, QObject *parent = nullptr);
    ~DesktopSettings() override;

    /** True until it is switched off. */
    bool hardwareDecoding() const { return hardwareDecoding_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setHardwareDecoding(bool enabled);
    /** Whether a film in full screen may change the refresh rate of its monitor. True until it is switched off. */
    bool refreshRateMatching() const { return refreshRateMatching_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setRefreshRateMatching(bool enabled);
    /** The width the context panel was dragged to; 0 until then. */
    int contextPanelWidth() const { return contextPanelWidth_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setContextPanelWidth(int width);
    /** The size of the text in percent of its normal size, from 100 to 130. */
    int textSize() const { return textSize_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setTextSize(int percent);
    /** What a page of `account` saved under `name`, as JSON text; empty when it saved nothing. */
    Q_INVOKABLE QString viewState(const QString &account, const QString &name) const;
    /** False when the settings file cannot be written. */
    Q_INVOKABLE bool setViewState(const QString &account, const QString &name, const QString &json);

signals:
    void hardwareDecodingChanged();
    void refreshRateMatchingChanged();
    void contextPanelWidthChanged();
    void textSizeChanged();

private:
    bool save(const QString &key, const QVariant &value);

    std::unique_ptr<QSettings> settings_;
    bool hardwareDecoding_ = true;
    bool refreshRateMatching_ = true;
    int contextPanelWidth_ = 0;
    int textSize_ = 100;
};

} // namespace baander::desktop
