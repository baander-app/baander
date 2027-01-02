#include "core/secure_file.h"

#include "../private_file.h"

#include <QDir>
#include <QFile>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;
using baander::tests::isPrivateFile;
using baander::tests::letOthersRead;

class SecureFileTest : public QObject
{
    Q_OBJECT

private slots:
    void init()
    {
        directory_ = std::make_unique<QTemporaryDir>();
        QVERIFY(directory_->isValid());
    }

    void whatWasWrittenIsReadBack_data()
    {
        QTest::addColumn<QByteArray>("bytes");
        QTest::newRow("text") << "a token"_ba;
        QTest::newRow("nothing") << ""_ba;
        QTest::newRow("every byte") << QByteArray("\0\r\n\x1a\xff", 5);
        QTest::newRow("more than a block") << QByteArray(10'000, 'x');
    }

    void whatWasWrittenIsReadBack()
    {
        QFETCH(const QByteArray, bytes);
        // The folder is made on the way, and a name may hold what Danish has.
        const QString path = directory_->filePath(u"nøgler/Ghita Nørby.key"_s);
        QString error;
        QVERIFY2(writePrivateFile(path, bytes, false, &error), qPrintable(error));
        QVERIFY(isPrivateFile(path));
        const auto contents = readPrivateFile(path, &error);
        QVERIFY2(contents.has_value(), qPrintable(error));
        QCOMPARE(*contents, bytes);
    }

    void anExistingFileStaysUnlessItMayBeReplaced()
    {
        const QString path = directory_->filePath(u"token"_s);
        QVERIFY(writePrivateFile(path, "first", false));
        QString error;
        QVERIFY(!writePrivateFile(path, "second", false, &error));
        QVERIFY2(error.contains(u"already exists"_s), qPrintable(error));
        QCOMPARE(readPrivateFile(path), "first"_ba);

        QVERIFY2(writePrivateFile(path, "second", true, &error), qPrintable(error));
        QCOMPARE(readPrivateFile(path), "second"_ba);
        QVERIFY(isPrivateFile(path));
        QCOMPARE(QDir(directory_->path()).entryList(QDir::AllEntries | QDir::Hidden | QDir::NoDotAndDotDot), {u"token"_s});
    }

    void aFileThatOthersCanReadIsRefused()
    {
        const QString path = directory_->filePath(u"token"_s);
        QVERIFY(writePrivateFile(path, "secret", false));
        QVERIFY(letOthersRead(path));
        QVERIFY(!isPrivateFile(path));
        QString error;
        QVERIFY(!readPrivateFile(path, &error).has_value());
        QVERIFY2(error.contains(u"permissions"_s), qPrintable(error));

        // Replacing it takes the access of others away again.
        QVERIFY(writePrivateFile(path, "secret", true));
        QVERIFY(isPrivateFile(path));
        QCOMPARE(readPrivateFile(path), "secret"_ba);
    }

    void aLinkIsRefused()
    {
        const QString target = directory_->filePath(u"target"_s);
        QVERIFY(writePrivateFile(target, "secret", false));
        const QString link = directory_->filePath(u"token"_s);
        QVERIFY2(baander::tests::makeSymbolicLink(target, link), "Windows lets administrators and developers make one.");
        QString error;
        QVERIFY(!readPrivateFile(link, &error).has_value());
        QVERIFY2(error.contains(u"symbolic link"_s), qPrintable(error));
    }

    void aMissingFileIsNamed()
    {
        QString error;
        QVERIFY(!readPrivateFile(directory_->filePath(u"nothing"_s), &error).has_value());
        QVERIFY2(error.contains(u"does not exist"_s), qPrintable(error));
        QVERIFY(!readPrivateFile(directory_->filePath(u"no folder/nothing"_s), &error).has_value());
        QVERIFY2(error.contains(u"does not exist"_s), qPrintable(error));
    }

private:
    std::unique_ptr<QTemporaryDir> directory_;
};

QTEST_GUILESS_MAIN(SecureFileTest)
#include "tst_secure_file.moc"
