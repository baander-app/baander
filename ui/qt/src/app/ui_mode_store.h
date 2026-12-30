#pragma once

#include <QObject>
#include <QProcessEnvironment>
#include <QSettings>
#include <QString>
#include <QStringList>

#include <memory>

namespace baander::app {

/**
 * Chooses the shell the client shows and persists an explicit switch in the shared desktop
 * settings file (baander/desktop, key uiMode). An environment default applies to a TV box
 * session; a command-line override selects a mode for one start without being stored.
 */
class UiModeStore : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString mode READ mode NOTIFY modeChanged)
    Q_PROPERTY(bool desktop READ isDesktop NOTIFY modeChanged)
    Q_PROPERTY(bool tv READ isTv NOTIFY modeChanged)
    Q_PROPERTY(QString settingsPath READ settingsPath CONSTANT)
    /** The session starts in the TV mode by itself and may have no keyboard to come back to it. */
    Q_PROPERTY(bool tvBox READ isTvBox CONSTANT)
    /** How large the TV mode draws text and pictures: `small`, `normal` or `large`. A smaller size shows more on a page. */
    Q_PROPERTY(QString tvSize READ tvSize NOTIFY tvSizeChanged)

public:
    static constexpr const char *kModeKey = "uiMode";
    static constexpr const char *kTvModeExplainedKey = "tvModeExplained";
    static constexpr const char *kTvSizeKey = "tvSize";
    static constexpr const char *kDesktop = "desktop";
    static constexpr const char *kTv = "tv";

    explicit UiModeStore(QObject *parent = nullptr);
    UiModeStore(const QString &settingsPath, const QString &cliOverride,
                const QProcessEnvironment &environment, QObject *parent = nullptr);

    QString mode() const { return mode_; }
    bool isDesktop() const { return mode_ == QLatin1String(kDesktop); }
    bool isTv() const { return mode_ == QLatin1String(kTv); }
    QString settingsPath() const;
    bool isTvBox() const { return tvBox_; }
    QString tvSize() const { return tvSize_; }

    /** Normalizes tv/desktop; returns an empty string for anything else. */
    static QString normalizeMode(const QString &value);
    /** A TV box session defaults to tv; every other session defaults to desktop. */
    static QString defaultModeForEnvironment(const QProcessEnvironment &environment);
    /** Reads the last --mode or --mode=value from arguments (program name first). */
    static QString parseCliMode(const QStringList &arguments, bool *present = nullptr,
                                QString *error = nullptr);

    Q_INVOKABLE bool setMode(const QString &mode);
    Q_INVOKABLE bool switchToDesktop();
    Q_INVOKABLE bool switchToTv();
    Q_INVOKABLE void toggleMode();
    /** A dialog has said on this device how to come back from the TV mode. */
    Q_INVOKABLE bool tvModeExplained() const;
    Q_INVOKABLE void setTvModeExplained();
    /** Goes on to the next larger size, and from the largest to the smallest. */
    Q_INVOKABLE void changeTvSize();

signals:
    void modeChanged();
    void tvSizeChanged();

private:
    std::unique_ptr<QSettings> settings_;
    QString mode_;
    bool tvBox_ = false;
    QString tvSize_;
};

} // namespace baander::app
