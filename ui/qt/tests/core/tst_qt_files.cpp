#include "core/bridge/convert.h"
#include "core/bridge/qt_files.h"
#include "core/bridge/qt_http.h"

#include "baander/client/downloads/paths.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFile>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander;
using namespace baander::core;

namespace {

QByteArray read(const QString &path)
{
    QFile file(path);
    return file.open(QIODevice::ReadOnly) ? file.readAll() : "(no file)";
}

bool store(const QString &path, const QByteArray &bytes)
{
    QFile file(path);
    return file.open(QIODevice::WriteOnly) && file.write(bytes) == bytes.size();
}

} // namespace

class QtFilesTest : public QObject
{
    Q_OBJECT

private slots:
    void aWriterKeepsTheBytesItIsToldTo()
    {
        QTemporaryDir root;
        const QString path = root.filePath(u"A Film.mp4.part"_s);
        const auto written = [&](qint64 kept, const QByteArray &block) {
            const auto writer = files_.writer();
            const auto sink = std::dynamic_pointer_cast<QtHttpBlockSink>(writer->sink());
            bool stored = false;
            if (!writer->open(toCore(path), kept)) return false;
            sink->write(block, [&stored](bool whole) { stored = whole; });
            return !stored && QTest::qWaitFor([&] { return stored; });
        };
        QVERIFY(written(0, "abcdef"));
        QCOMPARE(read(path), "abcdef");
        QVERIFY(written(4, "XYZ"));
        QCOMPARE(read(path), "abcdXYZ");
        QVERIFY(written(0, "new"));
        QCOMPARE(read(path), "new");
        QVERIFY(!files_.writer()->open(toCore(path), 100));
        QCOMPARE(read(path), "new");
        QVERIFY(!files_.writer()->open(toCore(root.filePath(u"no folder/film"_s)), 0));
    }

    void closingAWriterWaitsForItsBlock()
    {
        QTemporaryDir root;
        const QByteArray block(kHttpBlockBytes, 'x');
        auto writer = files_.writer();
        QVERIFY(writer->open(toCore(root.filePath(u"film"_s)), 0));
        std::dynamic_pointer_cast<QtHttpBlockSink>(writer->sink())->write(block, [](bool) {});
        writer.reset();
        QCOMPARE(read(root.filePath(u"film"_s)), block);
    }

    void aDigestIsAnsweredLaterAndNotAfterItsEnd()
    {
        QTemporaryDir root;
        const QString path = root.filePath(u"film"_s);
        const QByteArray content(3 * kHttpBlockBytes + 5, 'f');
        QVERIFY(store(path, content));
        std::optional<std::string> sha256;
        int answers = 0;
        std::unique_ptr<client::FileDigest> digest;
        const auto answer = [&](std::optional<std::string> found) {
            sha256 = std::move(found);
            ++answers;
            digest.reset();
        };
        digest = files_.sha256(toCore(path), answer);
        QCOMPARE(answers, 0);
        QTRY_COMPARE(answers, 1);
        QCOMPARE(toQt(sha256.value_or("")), QString::fromLatin1(QCryptographicHash::hash(content, QCryptographicHash::Sha256).toHex()));

        digest = files_.sha256(toCore(root.filePath(u"nothing"_s)), answer);
        QTRY_COMPARE(answers, 2);
        QVERIFY(!sha256);

        digest = files_.sha256(toCore(path), answer);
        digest.reset();
        QTest::qWait(50);
        QCOMPARE(answers, 2);
    }

    void namesThatAreTakenStayAsTheyAre()
    {
        QTemporaryDir root;
        const auto path = [&root](const char *name) { return toCore(root.filePath(QString::fromLatin1(name))); };
        QVERIFY(store(root.filePath(u"one"_s), "1"));
        QVERIFY(store(root.filePath(u"two"_s), "22"));
        QVERIFY(!files_.rename(path("one"), path("two")));
        QCOMPARE(files_.size(path("two")), 2);
        QVERIFY(files_.rename(path("one"), path("three")));
        QVERIFY(!files_.exists(path("one")));
        QVERIFY(!files_.size(path("one")));
        QVERIFY(files_.remove(path("three")));
        QVERIFY(files_.remove(path("three")));

        QVERIFY(files_.createFolder(path("folder/inside")));
        QVERIFY(files_.exists(path("folder")));
        QVERIFY(!files_.size(path("folder")));
        QVERIFY(QFile::link(u"gone"_s, root.filePath(u"link"_s)));
        QVERIFY(files_.exists(path("link")));
        QVERIFY(files_.remove(path("link")));
        QVERIFY(!files_.exists(path("link")));
    }

    void aFolderIsTriedWithAFile()
    {
        QTemporaryDir root;
        QVERIFY(files_.canStoreIn(toCore(root.path())));
        QVERIFY(QDir(root.path()).isEmpty(QDir::AllEntries | QDir::Hidden | QDir::NoDotAndDotDot));
        QVERIFY(!files_.canStoreIn(toCore(root.filePath(u"not/there"_s))));
    }

    void freeSpaceOfAFolderThatDoesNotExistYetIsItsParents()
    {
        QTemporaryDir root;
        QVERIFY(files_.freeSpace(toCore(root.filePath(u"not/there/yet"_s))).value_or(0) > 0);
        QCOMPARE(QtFiles([](const QString &folder) { return folder.size(); }).freeSpace("/videos"), 7);
    }

    void titlesInAnyFormOfUnicodeGetOneName()
    {
        QCOMPARE(toQt(client::safeFileStem(files_, "Go\u0308teborg \u1112\u1161\u11AB.")), u"G\u00F6teborg \uD55C"_s);
        QCOMPARE(toQt(files_.caseFolded("/VIDEOS/\u00C5NGSTR\u00D6M \u03A3")), u"/videos/\u00E5ngstr\u00F6m \u03C3"_s);
    }

private:
    QtFiles files_;
};

QTEST_GUILESS_MAIN(QtFilesTest)
#include "tst_qt_files.moc"
