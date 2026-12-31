#pragma once

#include <QByteArray>
#include <QIODevice>
#include <QMutex>

namespace baander::books {

/** The bytes of a file on their way to the browser view, which reads them on a thread of its own while more arrive. */
class FileStream final : public QIODevice
{
    Q_OBJECT

public:
    explicit FileStream(QObject *parent = nullptr) : QIODevice(parent) { open(QIODevice::ReadOnly | QIODevice::Unbuffered); }

    /** From the thread that it was made on, as the next one. */
    void add(const QByteArray &bytes);
    void finish();

    bool isSequential() const override { return true; }
    /** Unknown, because the browser would stop reading after so many bytes. */
    qint64 size() const override { return 0; }
    qint64 bytesAvailable() const override;
    bool atEnd() const override;

protected:
    qint64 readData(char *data, qint64 most) override;
    qint64 writeData(const char *, qint64) override { return -1; }

private:
    mutable QMutex mutex_;
    QByteArray bytes_;
    /** How many of them were read. */
    qsizetype taken_ = 0;
    bool finished_ = false;
};

} // namespace baander::books
