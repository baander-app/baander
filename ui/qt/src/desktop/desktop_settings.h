#pragma once

#include <QObject>
#include <QSettings>
#include <QString>
#include <QVariant>

#include <memory>
#include <optional>

namespace baander::desktop {

struct WindowPlace;

/**
 * Settings of this installation of the desktop client, kept in the shared IniFormat user
 * settings (`baander`/`desktop`).
 */
class DesktopSettings : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool hardwareDecoding READ hardwareDecoding NOTIFY hardwareDecodingChanged)
    Q_PROPERTY(bool refreshRateMatching READ refreshRateMatching NOTIFY refreshRateMatchingChanged)
    Q_PROPERTY(bool keepPlayingWhenClosed READ keepPlayingWhenClosed NOTIFY keepPlayingWhenClosedChanged)
    Q_PROPERTY(bool desktopNotifications READ desktopNotifications NOTIFY desktopNotificationsChanged)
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
    /** True until it is switched off. */
    bool keepPlayingWhenClosed() const { return keepPlayingWhenClosed_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setKeepPlayingWhenClosed(bool enabled);
    /** True until it is switched off. */
    bool desktopNotifications() const { return desktopNotifications_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setDesktopNotifications(bool enabled);
    /** A message has said that the music goes on without the window. */
    Q_INVOKABLE bool closingExplained() const;
    Q_INVOKABLE bool setClosingExplained();
    /** The width the context panel was dragged to; 0 until then. */
    int contextPanelWidth() const { return contextPanelWidth_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setContextPanelWidth(int width);
    /** The size of the text in percent of its normal size, from 100 to 130. */
    int textSize() const { return textSize_; }
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setTextSize(int percent);
    /** The mood and the accent of the account that was read last; empty until then. */
    QString accountMood() const;
    bool setAccountMood(const QString &mood);
    QString accentColor() const;
    bool setAccentColor(const QString &accent);
    /** Whether the theme follows the system, if that was chosen here. */
    std::optional<bool> followsSystemTheme() const;
    bool setFollowsSystemTheme(bool follows);
    /** Whether the client has shown Chinese, Japanese or Korean text here, so that their fonts are fetched early. */
    bool showsEastAsian() const;
    bool setShowsEastAsian();
    WindowPlace windowPlace() const;
    bool setWindowPlace(const WindowPlace &place);
    /** What a page of `account` saved under `name`, as JSON text; empty when it saved nothing. */
    Q_INVOKABLE QString viewState(const QString &account, const QString &name) const;
    /** False when the settings file cannot be written. */
    Q_INVOKABLE bool setViewState(const QString &account, const QString &name, const QString &json);

signals:
    void hardwareDecodingChanged();
    void refreshRateMatchingChanged();
    void keepPlayingWhenClosedChanged();
    void desktopNotificationsChanged();
    void contextPanelWidthChanged();
    void textSizeChanged();

private:
    bool save(const QString &key, const QVariant &value);

    std::unique_ptr<QSettings> settings_;
    bool hardwareDecoding_ = true;
    bool refreshRateMatching_ = true;
    bool keepPlayingWhenClosed_ = true;
    bool desktopNotifications_ = true;
    int contextPanelWidth_ = 0;
    int textSize_ = 100;
};

} // namespace baander::desktop
