#include "playback/music_queue_store.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <QStandardPaths>

#include <utility>

namespace baander::playback {

MusicQueueStore::MusicQueueStore(QObject *parent)
    : QObject(parent)
    , storage_(QStandardPaths::writableLocation(QStandardPaths::AppDataLocation))
    , store_(core::appLoop(), storage_, log_)
{
}

void MusicQueueStore::setQueue(core::PlaybackQueue *queue)
{
    if (queue_) disconnect(queue_, nullptr, this, nullptr);
    queue_ = queue;
    store_.setQueue(queue != nullptr ? &queue->coreQueue() : nullptr);
    if (queue != nullptr) connect(queue, &QObject::destroyed, this, [this] { store_.setQueue(nullptr); });
}

void MusicQueueStore::setSettings(std::function<QJsonObject()> settings)
{
    store_.setSettings([settings = std::move(settings)] { return core::jsonToCore(settings()); });
}

QJsonObject MusicQueueStore::open(const QString &account)
{
    return core::objectToQt(store_.open(core::toCore(account)));
}

QString MusicQueueStore::account() const
{
    return core::toQt(store_.account());
}

} // namespace baander::playback
