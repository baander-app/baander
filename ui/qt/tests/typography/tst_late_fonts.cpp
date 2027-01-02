#include "typography/fonts.h"

#include <QFile>
#include <QFont>
#include <QFontDatabase>
#include <QFontInfo>
#include <QSignalSpy>
#include <QTest>

using namespace Qt::StringLiterals;
using baander::typography::BundledFonts;
using baander::typography::unpackedFont;

namespace {

const QStringList kEastAsian{u"Noto Sans SC"_s, u"Noto Sans TC"_s, u"Noto Sans JP"_s, u"Noto Sans KR"_s};

bool isThere(const QString &family) { return QFontDatabase::families().contains(family); }

} // namespace

/** The fonts of the running application, which come one after the other. The tests go on where the one before ended. */
class LateFontsTest : public QObject
{
    Q_OBJECT

private slots:
    void aPackedFontIsUnpacked()
    {
        QFile file(u":/baander/fonts/Geist.woff2"_s);
        QVERIFY(file.open(QIODevice::ReadOnly));
        const QByteArray packed = file.readAll();
        QVERIFY(packed.startsWith("wOF2"));
#ifndef Q_OS_MACOS
        const QByteArray font = unpackedFont(packed);
        QVERIFY(font.startsWith(QByteArray("\0\1\0\0", 4)));
        QVERIFY(font.size() > packed.size());
#endif
        QCOMPARE(unpackedFont("no font"), QByteArray("no font"));
    }

    void theLatinFontsAreThereAtOnce()
    {
        fonts_ = new BundledFonts(this);
        QVERIFY(isThere(u"Geist"_s));
        QVERIFY(isThere(u"Geist Mono"_s));
    }

    void theSmallScriptsAreThereBeforeTheFirstText()
    {
        fonts_->finish();
        for (const QString &family : {u"Noto Sans"_s, u"Noto Sans Mono"_s, u"Noto Sans Thai"_s, u"Noto Sans Myanmar"_s}) {
            QVERIFY2(isThere(family), qPrintable(family));
        }
        for (const QString &family : kEastAsian) QVERIFY2(!isThere(family), qPrintable(family));
    }

    void theEastAsianFontsComeWhenATextNeedsThem()
    {
        const QSignalSpy needed(fonts_, &BundledFonts::eastAsianNeeded);
        const QSignalSpy added(fonts_, &BundledFonts::eastAsianAdded);
        fonts_->addEastAsian();
        fonts_->addEastAsian();
        QCOMPARE(needed.count(), 1);
        for (const QString &family : kEastAsian) QVERIFY2(!isThere(family), "Nothing waits for them.");
        QTRY_COMPARE_WITH_TIMEOUT(added.count(), 1, 10'000);
        for (const QString &family : kEastAsian) {
            QVERIFY2(isThere(family), qPrintable(family));
            QFont font(family);
            font.setWeight(QFont::DemiBold);
            QCOMPARE(QFontInfo(font).family(), family);
            QCOMPARE(QFontInfo(font).weight(), int(QFont::DemiBold));
        }
    }

private:
    BundledFonts *fonts_ = nullptr;
};

QTEST_MAIN(LateFontsTest)
#include "tst_late_fonts.moc"
