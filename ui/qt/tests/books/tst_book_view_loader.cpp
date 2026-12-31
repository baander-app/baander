#include "desktop/book_view_loader.h"

#include <QCoreApplication>
#include <QFile>
#include <QRegularExpression>
#include <QTest>

using namespace Qt::StringLiterals;
using baander::desktop::bookViewModule;

/** Its folder has a view for books of another version beside it, where the app looks first. */
class BookViewLoaderTest : public QObject
{
    Q_OBJECT

private slots:
    void aViewOfAnotherVersionIsNotLoaded()
    {
        QTest::ignoreMessage(QtWarningMsg, QRegularExpression(u"has the version 0\\.0\\.1-beta\\.2 and is not loaded"_s));
        const auto module = bookViewModule();
        QVERIFY(!module);
        QVERIFY2(module.error().contains(u"belongs to another version of Bånder"_s), qPrintable(module.error()));
        QVERIFY2(module.error().contains(QStringLiteral(PACKAGED_VERSION)), qPrintable(module.error()));
    }

    void withoutAViewTheSentenceNamesItsPackage()
    {
        const QString file = QCoreApplication::applicationDirPath() + u"/baander-book-view.so"_s;
        QVERIFY(QFile::rename(file, file + u".away"_s));
        const auto module = bookViewModule();
        QVERIFY(QFile::rename(file + u".away"_s, file));
        QVERIFY(!module);
        QVERIFY2(module.error().contains(u"Install baander-books "_s + QStringLiteral(PACKAGED_VERSION)), qPrintable(module.error()));
    }
};

QTEST_GUILESS_MAIN(BookViewLoaderTest)
#include "tst_book_view_loader.moc"
