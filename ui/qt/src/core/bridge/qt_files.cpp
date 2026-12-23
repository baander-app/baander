#include "core/bridge/qt_files.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_http.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QFuture>
#include <QPromise>
#include <QStorageInfo>
#include <QTemporaryFile>

#include <atomic>
#include <memory>
#include <utility>

namespace baander::core {

namespace {

/** The file's SHA-256 in lower-case hex, or nothing when it cannot be read or the work was ended. */
std::optional<std::string> sha256Of(const QString &path, const std::atomic_bool &ended)
{
    QFile file(path);
    if (!file.open(QIODevice::ReadOnly | QIODevice::Unbuffered)) return std::nullopt;
    QCryptographicHash hash(QCryptographicHash::Sha256);
    QByteArray block(kHttpBlockBytes, Qt::Uninitialized);
    for (;;) {
        if (ended) return std::nullopt;
        const qint64 length = file.read(block.data(), block.size());
        if (length < 0) return std::nullopt;
        if (length == 0) return hash.result().toHex().toStdString();
        hash.addData(QByteArrayView(block).first(length));
    }
}

/** Writes one block at a time into a file on a worker thread. */
class FileSink final : public QtHttpBlockSink
{
public:
    FileSink(QObject &results, QThreadPool &pool) : results_(results), pool_(pool) {}
    ~FileSink() override { close(); }

    bool open(const QString &path, qint64 keptBytes)
    {
        file_.setFileName(path);
        // A file that is shorter would get a hole.
        return file_.open(QIODevice::ReadWrite | QIODevice::Unbuffered) && file_.size() >= keptBytes && file_.resize(keptBytes)
            && file_.seek(keptBytes);
    }

    void write(const QByteArray &block, std::function<void(bool)> done) override
    {
        QPromise<void> promise;
        promise.start();
        writing_ = promise.future();
        pool_.start([this, block, done = std::move(done), promise = std::move(promise)]() mutable {
            const bool stored = file_.write(block) == block.size();
            QMetaObject::invokeMethod(&results_, [done = std::move(done), stored] { done(stored); }, Qt::QueuedConnection);
            promise.finish();
        });
    }

    void close()
    {
        writing_.waitForFinished();
        file_.close();
    }

private:
    QObject &results_;
    QThreadPool &pool_;
    QFile file_;
    QFuture<void> writing_;
};

class Writer final : public client::FileWriter
{
public:
    Writer(QObject &results, QThreadPool &pool) : sink_(std::make_shared<FileSink>(results, pool)) {}
    ~Writer() override { sink_->close(); }

    std::shared_ptr<client::HttpSink> sink() override { return sink_; }
    bool open(std::string_view path, std::int64_t keptBytes) override { return sink_->open(toQt(path), keptBytes); }

private:
    std::shared_ptr<FileSink> sink_;
};

class Digest final : public client::FileDigest
{
public:
    ~Digest() override { *ended = true; }

    const std::shared_ptr<std::atomic_bool> ended = std::make_shared<std::atomic_bool>(false);
};

} // namespace

QtFiles::QtFiles(FreeSpace freeSpace) : freeSpace_(std::move(freeSpace))
{
    // Two hashes at once would only make one disk seek between two files.
    hashing_.setMaxThreadCount(1);
}

QtFiles::~QtFiles()
{
    writing_.waitForDone();
    hashing_.waitForDone();
}

std::optional<qint64> QtFiles::availableBytes(const QString &folder)
{
    // The folder is created with the first download, so ask for its nearest existing parent.
    QString existing = QDir::cleanPath(folder);
    while (!QFileInfo::exists(existing) && existing != QFileInfo(existing).path()) existing = QFileInfo(existing).path();
    const QStorageInfo storage(existing);
    return storage.isValid() ? std::optional(storage.bytesAvailable()) : std::nullopt;
}

std::optional<std::int64_t> QtFiles::size(std::string_view path) const
{
    const QFileInfo file(toQt(path));
    return file.isFile() ? std::optional<std::int64_t>(file.size()) : std::nullopt;
}

bool QtFiles::exists(std::string_view path) const
{
    const QFileInfo file(toQt(path));
    // A link to nothing takes the name too.
    return file.exists() || file.isSymLink();
}

std::optional<std::int64_t> QtFiles::freeSpace(std::string_view folder) const
{
    return freeSpace_(toQt(folder));
}

bool QtFiles::createFolder(std::string_view folder)
{
    return QDir().mkpath(toQt(folder));
}

bool QtFiles::canStoreIn(std::string_view folder)
{
    QTemporaryFile probe(QDir(toQt(folder)).filePath(QStringLiteral(".baander-XXXXXX")));
    return probe.open();
}

bool QtFiles::rename(std::string_view from, std::string_view to)
{
    return QFile::rename(toQt(from), toQt(to));
}

bool QtFiles::remove(std::string_view path)
{
    return !exists(path) || QFile::remove(toQt(path));
}

std::unique_ptr<client::FileWriter> QtFiles::writer()
{
    return std::make_unique<Writer>(results_, writing_);
}

std::unique_ptr<client::FileDigest> QtFiles::sha256(std::string_view path, std::function<void(std::optional<std::string>)> done)
{
    auto digest = std::make_unique<Digest>();
    hashing_.start([this, path = toQt(path), done = std::move(done), ended = digest->ended]() mutable {
        auto sha256 = sha256Of(path, *ended);
        QMetaObject::invokeMethod(&results_, [done = std::move(done), ended, sha256 = std::move(sha256)] {
            if (!*ended) done(sha256);
        }, Qt::QueuedConnection);
    });
    return digest;
}

std::string QtFiles::composed(std::string_view text) const
{
    return toCore(toQt(text).normalized(QString::NormalizationForm_C));
}

std::string QtFiles::caseFolded(std::string_view text) const
{
    return toCore(toQt(text).toCaseFolded());
}

} // namespace baander::core
