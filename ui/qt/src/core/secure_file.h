#pragma once

#include <QByteArray>
#include <QByteArrayView>
#include <QString>

#include <optional>

namespace baander::core {

/**
 * Writes a file readable only by its owner, atomically in the target's directory: with mode 0600, or on Windows with an
 * access list that names this user alone. overwrite replaces an existing file, which is refused otherwise.
 */
bool writePrivateFile(const QString &path, QByteArrayView data, bool overwrite, QString *error = nullptr);

/**
 * Reads a secret file after checking that it is a regular file owned by this user and readable by nobody else.
 * A symlink or wider access is an error, not content.
 */
std::optional<QByteArray> readPrivateFile(const QString &path, QString *error = nullptr);

} // namespace baander::core
