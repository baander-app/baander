#include "playback/music_queue_store.h"

#include "core/secure_file.h"

#include <QCryptographicHash>
#include <QDebug>
#include <QDir>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QStandardPaths>

#include <algorithm>

namespace baander::playback {

namespace {

constexpr int kSaveDelayMs = 250;

} // namespace

MusicQueueStore::MusicQueueStore(QObject *parent)
    : QObject(parent)
    , directory_(QDir(QStandardPaths::writableLocation(QStandardPaths::AppDataLocation))
                     .filePath(QStringLiteral("music-queues")))
{
    timer_.setSingleShot(true);
    timer_.setInterval(kSaveDelayMs);
    connect(&timer_, &QTimer::timeout, this, &MusicQueueStore::flush);
}

MusicQueueStore::~MusicQueueStore()
{
    if (timer_.isActive()) flush();
}

void MusicQueueStore::setQueue(core::PlaybackQueue *queue)
{
    if (queue_) queue_->disconnect(this);
    queue_ = queue;
    if (!queue_) return;
    connect(queue_, &core::PlaybackQueue::queueChanged, this, &MusicQueueStore::saveLater);
    connect(queue_, &core::PlaybackQueue::currentIndexChanged, this, &MusicQueueStore::saveLater);
}

QString MusicQueueStore::filePath() const
{
    const QByteArray name = QCryptographicHash::hash(account_.toUtf8(), QCryptographicHash::Sha256).toHex();
    return QDir(directory_).filePath(QString::fromLatin1(name) + QStringLiteral(".json"));
}

QJsonObject MusicQueueStore::open(const QString &account)
{
    if (timer_.isActive()) flush();
    account_ = account;
    if (!queue_) return {};
    QJsonObject stored;
    if (QFile file(filePath()); !account_.isEmpty() && file.open(QIODevice::ReadOnly)) {
        stored = QJsonDocument::fromJson(file.readAll()).object();
    }
    const QJsonObject source = stored.value(QStringLiteral("source")).toObject();
    queue_->restore(source.value(QStringLiteral("id")).toString(), source.value(QStringLiteral("title")).toString(),
                    stored.value(QStringLiteral("queue")).toArray().toVariantList(),
                    stored.value(QStringLiteral("currentIndex")).toInt());
    timer_.stop();
    return stored;
}

void MusicQueueStore::saveLater()
{
    if (!account_.isEmpty()) timer_.start();
}

void MusicQueueStore::flush()
{
    timer_.stop();
    if (account_.isEmpty() || !queue_) return;
    QJsonObject stored = settings_ ? settings_() : QJsonObject{};
    const QJsonObject queue{
        {QStringLiteral("queue"), QJsonArray::fromVariantList(queue_->queue())},
        {QStringLiteral("currentIndex"), queue_->currentIndex()},
        {QStringLiteral("source"), QJsonObject{{QStringLiteral("id"), queue_->sourceId()},
                                               {QStringLiteral("title"), queue_->sourceTitle()}}},
    };
    for (auto it = queue.begin(); it != queue.end(); ++it) stored.insert(it.key(), it.value());
    QString error;
    if (!core::writePrivateFile(filePath(), QJsonDocument(stored).toJson(QJsonDocument::Compact), true, &error)) {
        qWarning().noquote() << "The music queue could not be saved:" << error;
    }
}

} // namespace baander::playback
