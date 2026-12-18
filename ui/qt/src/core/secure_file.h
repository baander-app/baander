#pragma once

#include <QByteArray>
#include <QByteArrayView>
#include <QString>

#include <optional>

namespace baander::core {

/**
 * Writes a file readable only by its owner (mode 0600), atomically in the target's directory.
 * A file whose mode is wider is refused; overwrite replaces an existing file.
 */
bool writePrivateFile(const QString &path, QByteArrayView data, bool overwrite, QString *error = nullptr);

/**
 * Reads a secret file after checking that it is a regular file owned by this user with mode 0600.
 * A symlink or a wider mode is an error, not content.
 */
std::optional<QByteArray> readPrivateFile(const QString &path, QString *error = nullptr);

} // namespace baander::core
