#include "core/device_identity.h"

#include "core/secure_file.h"

#include <QDir>
#include <QUuid>

namespace baander::core {

DeviceIdentity::DeviceIdentity(const QString &directory)
{
    const QString path = QDir(directory).filePath(QStringLiteral("device-id"));
    const QUuid stored = QUuid::fromString(QString::fromLatin1(readPrivateFile(path).value_or(QByteArray())).trimmed());
    const QUuid id = stored.isNull() ? QUuid::createUuid() : stored;
    id_ = id.toString(QUuid::WithoutBraces);
    QString error;
    if (stored.isNull() && !writePrivateFile(path, id_.toLatin1(), true, &error)) {
        qWarning("Could not save the device ID: %s", qPrintable(error));
    }
}

} // namespace baander::core
