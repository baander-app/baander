#pragma once

#include <QObject>
#include <QString>

#include <optional>

namespace baander::desktop {

class DesktopSettings;

/**
 * The mood and the accent that the desktop client shows. It keeps those of the account on this device, so that the
 * sign-in page and the first moments after a start have them too, and follows the system where that is wanted.
 */
class DesktopAppearance : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString mood READ mood NOTIFY changed)
    /** Empty until an account has been read. */
    Q_PROPERTY(QString accent READ accent NOTIFY changed)
    Q_PROPERTY(bool followsSystem READ followsSystem NOTIFY changed)

public:
    explicit DesktopAppearance(DesktopSettings &settings, QObject *parent = nullptr);

    QString mood() const;
    QString accent() const { return accent_; }
    bool followsSystem() const;

    void setSystemLight(bool light);
    /** The mood that the server has for the account. */
    Q_INVOKABLE void readMood(const QString &mood);
    /** A mood that the person picks here, which the theme then keeps whatever the system has. */
    Q_INVOKABLE void chooseMood(const QString &mood);
    Q_INVOKABLE void setAccent(const QString &accent);
    /** False, with the value unchanged, when the settings file cannot be written. */
    Q_INVOKABLE bool setFollowsSystem(bool follows);

signals:
    void changed();

private:
    DesktopSettings &settings_;
    QString accountMood_;
    QString accent_;
    std::optional<bool> followChoice_;
    bool systemLight_ = false;
};

} // namespace baander::desktop
