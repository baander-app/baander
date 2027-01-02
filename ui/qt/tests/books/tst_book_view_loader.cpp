#include "desktop/book_view_loader.h"

#include <QCoreApplication>
#include <QDir>
#include <QFile>
#include <QRegularExpression>
#include <QTest>

using namespace Qt::StringLiterals;
using baander::desktop::bookViewModule;

namespace {

/** Where the app looks first, with a view for books of another version. */
QString viewPath()
{
#if defined(Q_OS_WIN)
    return QCoreApplication::applicationDirPath() + u"/baander-book-view.dll"_s;
#elif defined(Q_OS_MACOS)
    return QDir::cleanPath(QCoreApplication::applicationDirPath() + u"/../../../baander-book-view.dylib"_s);
#else
    return QCoreApplication::applicationDirPath() + u"/baander-book-view.so"_s;
#endif
}

/** The package that Linux has for the view. Elsewhere the view comes with the app. */
QString remedy()
{
#if defined(Q_OS_WIN) || defined(Q_OS_MACOS)
    return u"again to read books"_s;
#else
    return u"baander-books "_s + QStringLiteral(PACKAGED_VERSION);
#endif
}

} // namespace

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
        QVERIFY2(module.error().contains(remedy()), qPrintable(module.error()));
    }

    void withoutAViewTheSentenceNamesTheRemedy()
    {
        const QString file = viewPath();
        QVERIFY(QFile::rename(file, file + u".away"_s));
        const auto module = bookViewModule();
        QVERIFY(QFile::rename(file + u".away"_s, file));
        QVERIFY(!module);
        QVERIFY2(module.error().contains(u"Install "_s), qPrintable(module.error()));
        QVERIFY2(module.error().contains(remedy()), qPrintable(module.error()));
    }
};

QTEST_GUILESS_MAIN(BookViewLoaderTest)
#include "tst_book_view_loader.moc"
