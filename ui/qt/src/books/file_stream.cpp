#include "books/file_stream.h"

#include <QMutexLocker>

#include <algorithm>
#include <cstring>

namespace baander::books {

void FileStream::add(const QByteArray &bytes)
{
    {
        const QMutexLocker lock(&mutex_);
        bytes_.remove(0, taken_);
        taken_ = 0;
        bytes_.append(bytes);
    }
    emit readyRead();
}

void FileStream::finish()
{
    {
        const QMutexLocker lock(&mutex_);
        finished_ = true;
    }
    // A read that found nothing waits for this.
    emit readyRead();
    emit readChannelFinished();
}

qint64 FileStream::bytesAvailable() const
{
    const QMutexLocker lock(&mutex_);
    return bytes_.size() - taken_;
}

bool FileStream::atEnd() const
{
    const QMutexLocker lock(&mutex_);
    return finished_ && taken_ == bytes_.size();
}

qint64 FileStream::readData(char *data, qint64 most)
{
    const QMutexLocker lock(&mutex_);
    const qsizetype count = std::min<qsizetype>(most, bytes_.size() - taken_);
    if (count == 0) return finished_ ? -1 : 0;
    std::memcpy(data, bytes_.constData() + taken_, static_cast<std::size_t>(count));
    taken_ += count;
    return count;
}

} // namespace baander::books
