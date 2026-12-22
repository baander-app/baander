#pragma once

#include <QObject>
#include <QString>
#include <QUrl>
#include <QVariantMap>

namespace baander::desktop {

/** Text files that the user picked in a file dialog. */
class DesktopFiles : public QObject
{
    Q_OBJECT

public:
    explicit DesktopFiles(QObject *parent = nullptr) : QObject(parent) {}

    /** The first `maximumBytes` of a UTF-8 file: `{ok, text, error}`. */
    Q_INVOKABLE QVariantMap readText(const QUrl &file, int maximumBytes) const;
    /** Replaces the file: `{ok, error}`. */
    Q_INVOKABLE QVariantMap writeText(const QUrl &file, const QString &text) const;
};

} // namespace baander::desktop
