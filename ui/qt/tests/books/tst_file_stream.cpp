#include "books/file_stream.h"

#include <QSignalSpy>
#include <QTest>
#include <QThread>

#include <memory>

using baander::books::FileStream;

class FileStreamTest : public QObject
{
    Q_OBJECT

private slots:
    /** The browser reads until -1: 0 means that more comes. */
    void waitsForWhatIsOnItsWay()
    {
        FileStream stream;
        QSignalSpy arrived(&stream, &QIODevice::readyRead);
        char data[8];
        QCOMPARE(stream.read(data, 8), 0);
        QVERIFY(!stream.atEnd());

        stream.add("Fyr");
        stream.add("et");
        QCOMPARE(arrived.count(), 2);
        QCOMPARE(stream.bytesAvailable(), 5);
        QCOMPARE(stream.read(data, 4), 4);
        QCOMPARE(QByteArray(data, 4), QByteArray("Fyre"));
        QVERIFY(!stream.atEnd());

        stream.finish();
        QCOMPARE(arrived.count(), 3);
        QVERIFY(!stream.atEnd());
        QCOMPARE(stream.read(data, 8), 1);
        QVERIFY(stream.atEnd());
        QCOMPARE(stream.read(data, 8), -1);
    }

    void anEmptyFileEnds()
    {
        FileStream stream;
        char data[1];
        stream.finish();
        QCOMPARE(stream.read(data, 1), -1);
    }

    void everyByteArrivesWhenAnotherThreadReads()
    {
        FileStream stream;
        QByteArray read;
        const std::unique_ptr<QThread> reader(QThread::create([&stream, &read] {
            char data[700];
            for (qint64 count = 0; count >= 0; count = stream.read(data, sizeof data)) read.append(data, count);
        }));
        reader->start();
        QByteArray sent;
        for (int part = 0; part < 500; ++part) {
            const QByteArray bytes(1 + part * 7 % 1500, static_cast<char>('a' + part % 26));
            stream.add(bytes);
            sent += bytes;
        }
        stream.finish();
        QVERIFY(reader->wait(10000));
        QCOMPARE(read, sent);
    }
};

QTEST_GUILESS_MAIN(FileStreamTest)
#include "tst_file_stream.moc"
