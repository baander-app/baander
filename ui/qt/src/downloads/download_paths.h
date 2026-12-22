#pragma once

#include <QSet>
#include <QString>
#include <QUrl>

#include <optional>

namespace baander::downloads {

/** A server origin and a member's public ID; entries and progress reports are kept apart per account. */
struct Account {
    QString serverOrigin;
    QString userId;

    bool operator==(const Account &) const = default;
};

/** `scheme://host[:port]` of an HTTP(S) URL without credentials, else empty. A default port is left out. */
QString urlOrigin(const QUrl &url);

std::optional<Account> makeAccount(const QUrl &serverUrl, const QString &userId);

/** Whether a server-issued ID may name an entry: 1 to 128 URL-safe characters. */
bool isValidId(const QString &id);

/** `mp4`, or an Original's own media extension when it is a known one. */
QString mediaExtension(const QString &fileName, bool original);

/** The title as a file name without extension, legal on Linux, macOS and Windows and at most 200 bytes. */
QString safeFileStem(const QString &title);

/**
 * A name in the folder that neither an existing file nor `usedPaths` holds, with a numeric suffix
 * for a duplicate title. `usedPaths` are case-folded, as macOS and Windows file systems compare them.
 */
QString chooseFileName(const QString &folder, const QString &title, const QString &extension,
                       const QSet<QString> &usedPaths);

} // namespace baander::downloads
