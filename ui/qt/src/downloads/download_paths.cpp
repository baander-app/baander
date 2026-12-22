#include "downloads/download_paths.h"

#include <QDir>
#include <QFileInfo>
#include <QRegularExpression>
#include <QStringList>

namespace baander::downloads {

namespace {

// File systems allow 255 bytes; the rest holds a duplicate's suffix, the extension and `.part`.
constexpr qsizetype kMaxStemBytes = 200;

} // namespace

QString urlOrigin(const QUrl &url)
{
    const bool secure = url.scheme() == u"https";
    if (!url.isValid() || (!secure && url.scheme() != u"http") || url.host().isEmpty() || !url.userInfo().isEmpty()) {
        return {};
    }
    QUrl origin;
    origin.setScheme(url.scheme());
    origin.setHost(url.host());
    if (url.port() != -1 && url.port() != (secure ? 443 : 80)) origin.setPort(url.port());
    return origin.toString(QUrl::FullyEncoded);
}

std::optional<Account> makeAccount(const QUrl &serverUrl, const QString &userId)
{
    const QString origin = urlOrigin(serverUrl);
    if (origin.isEmpty() || !isValidId(userId)) return std::nullopt;
    return Account{origin, userId};
}

bool isValidId(const QString &id)
{
    static const QRegularExpression pattern(QStringLiteral("\\A[0-9A-Za-z_-]{1,128}\\z"));
    return pattern.match(id).hasMatch();
}

QString mediaExtension(const QString &fileName, bool original)
{
    static const QStringList known{QStringLiteral("mp4"), QStringLiteral("m4v"), QStringLiteral("mov"),
                                   QStringLiteral("mkv"), QStringLiteral("webm")};
    const QString suffix = QFileInfo(fileName).suffix().toLower();
    return original && known.contains(suffix) ? suffix : known.first();
}

QString safeFileStem(const QString &title)
{
    static const QRegularExpression illegal(QStringLiteral(R"([\x{00}-\x{1f}\x{7f}<>:"/\\|?*]+|\.{2,})"));
    static const QRegularExpression edges(QStringLiteral(R"(\A[.\s]+|[.\s]+\z)"));
    // Windows reserves these names with any extension.
    static const QRegularExpression reserved(QStringLiteral(R"(\A(con|prn|aux|nul|com[1-9]|lpt[1-9])(\..*)?\z)"),
                                             QRegularExpression::CaseInsensitiveOption);
    QString stem = title.normalized(QString::NormalizationForm_C)
                       .replace(illegal, QStringLiteral(" "))
                       .simplified()
                       .remove(edges);
    while (stem.toUtf8().size() > kMaxStemBytes) stem.chop(stem.back().isLowSurrogate() ? 2 : 1);
    stem.remove(edges);
    return stem.isEmpty() || reserved.match(stem).hasMatch() ? QStringLiteral("download") : stem;
}

QString chooseFileName(const QString &folder, const QString &title, const QString &extension,
                       const QSet<QString> &usedPaths)
{
    const QString stem = safeFileStem(title);
    for (int copy = 1;; ++copy) {
        const QString suffix = copy == 1 ? QString() : QStringLiteral(" (%1)").arg(copy);
        const QString name = QStringLiteral("%1%2.%3").arg(stem, suffix, extension);
        const QString path = QDir(folder).filePath(name);
        if (!usedPaths.contains(path.toCaseFolded()) && !QFileInfo::exists(path)
            && !QFileInfo::exists(path + QStringLiteral(".part"))) {
            return name;
        }
    }
}

} // namespace baander::downloads
