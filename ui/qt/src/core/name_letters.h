#pragma once

#include <QObject>
#include <QString>
#include <QtQmlIntegration/qqmlintegration.h>

namespace baander::core {

/** The client core's rules for the letter that stands for a name. */
class NameLetters : public QObject
{
    Q_OBJECT
    QML_ELEMENT
    QML_SINGLETON

public:
    using QObject::QObject;

    /** What stands in for a picture that is not there. */
    Q_INVOKABLE QString initialOf(const QString &name) const;
    /** The letter from A to Z under which an alphabetical list has the name, or `#`. */
    Q_INVOKABLE QString indexLetterOf(const QString &name) const;
};

} // namespace baander::core
