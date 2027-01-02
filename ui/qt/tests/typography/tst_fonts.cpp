#include "typography/fonts.h"

#include <QFile>
#include <QFont>
#include <QFontDatabase>
#include <QFontInfo>
#include <QFontMetrics>
#include <QRegularExpression>
#include <QSet>
#include <QTest>

using namespace Qt::StringLiterals;

class FontsTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
        QString error;
        QVERIFY2(baander::typography::registerBundledFonts(&error), qPrintable(error));
    }

    void bundledFontResourcesExist()
    {
        const QStringList files = {
            u"Geist.woff2"_s, u"GeistMono.woff2"_s, u"NotoSans.woff2"_s, u"NotoSansMono.woff2"_s,
            u"NotoSansThai.woff2"_s, u"NotoSansMyanmar.woff2"_s, u"NotoSansSC.woff2"_s,
            u"NotoSansTC.woff2"_s, u"NotoSansJP.woff2"_s, u"NotoSansKR.woff2"_s,
        };
        for (const QString &file : files) {
            QVERIFY2(baander::typography::bundledFontResourceExists(file), qPrintable(file));
        }
    }

    void thePagesOfBooksGetTheFontsOfText()
    {
        const QString families = baander::typography::bundledTextFamilies();
        QVERIFY2(families.startsWith(u"\"Geist\", "_s) && families.endsWith(u", sans-serif"_s), qPrintable(families));
        const QString rules = QString::fromUtf8(baander::typography::bundledFontRules("fonts/"));
        static const QRegularExpression file(u"font-family: \"([^\"]+)\"; src: url\\(\"fonts/([^\"]+)\"\\)"_s);
        int count = 0;
        for (const QRegularExpressionMatch &rule : file.globalMatch(rules)) {
            QVERIFY2(families.contains(u'"' + rule.captured(1) + u'"'), qPrintable(rule.captured(1)));
            QVERIFY2(baander::typography::bundledFontResourceExists(rule.captured(2)), qPrintable(rule.captured(2)));
            ++count;
        }
        QCOMPARE(count, families.count(u','));
    }

    void aBookHasTypefacesOfItsOwn()
    {
        const QString rules = QString::fromUtf8(baander::typography::readingFontRules("fonts/"));
        static const QRegularExpression file(u"font-family: '([^']+)';[^}]*src: url\\(fonts/([^)]+)\\)"_s);
        QSet<QString> families;
        int count = 0;
        for (const QRegularExpressionMatch &rule : file.globalMatch(rules)) {
            families.insert(u'"' + rule.captured(1) + u'"');
            QVERIFY2(baander::typography::bundledFontResourceExists(rule.captured(2)), qPrintable(rule.captured(2)));
            ++count;
        }
        QCOMPARE(count, 18);
        const QVariantMap typefaces = baander::typography::readingTypefaces();
        QCOMPARE(typefaces.keys(), (QStringList{u"readable"_s, u"serif"_s}));
        for (const QVariant &family : typefaces) QVERIFY2(families.contains(family.toString()), qPrintable(family.toString()));
        // The application itself has no use for them.
        QVERIFY(!QFontDatabase::families().contains(u"Literata Variable"_s));
    }

    void registersEveryBundledFamily()
    {
        const QStringList families = QFontDatabase::families();
        const QStringList expected = baander::typography::bundledFontFamilies();
        QCOMPARE(expected.size(), 10);
        for (const QString &family : expected) {
            QVERIFY2(families.contains(family), qPrintable(family));
        }
    }

    void resolvesVariableWeightsFrom400To700()
    {
        const QStringList families = {
            u"Geist"_s, u"Geist Mono"_s, u"Noto Sans"_s, u"Noto Sans Mono"_s,
            u"Noto Sans Thai"_s, u"Noto Sans Myanmar"_s, u"Noto Sans SC"_s,
            u"Noto Sans TC"_s, u"Noto Sans JP"_s, u"Noto Sans KR"_s,
        };
        for (const QString &family : families) {
            for (const int weight : { 400, 500, 600, 700 }) {
                QFont font(family);
                font.setPixelSize(20);
                font.setWeight(QFont::Weight(weight));
                const QFontInfo info(font);
                QCOMPARE(info.family(), family);
                QCOMPARE(static_cast<int>(info.weight()), weight);
            }
        }
    }

    void monoFiguresAreTabular()
    {
        QFont mono(u"Geist Mono"_s);
        mono.setPixelSize(20);
        mono.setFeature(QFont::Tag("tnum"), 1);
        QVERIFY(mono.isFeatureSet(QFont::Tag("tnum")));
        const QFontMetrics monoMetrics(mono);
        QCOMPARE(monoMetrics.horizontalAdvance(u"111"_s), monoMetrics.horizontalAdvance(u"888"_s));
        QCOMPARE(monoMetrics.horizontalAdvance(u"10:42"_s), monoMetrics.horizontalAdvance(u"88:88"_s));
    }

    void registersNoSystemFontDependencyForScripts()
    {
        for (const QString &text : { u"ไทย"_s, u"မြန်မာ"_s, u"日本語"_s, u"한국어"_s, u"中文"_s, u"Кириллица"_s }) {
            QFont font(u"Geist"_s);
            font.setPixelSize(20);
            const QFontMetrics metrics(font);
            QVERIFY2(metrics.horizontalAdvance(text) > 0, qPrintable(text));
        }
    }
};

QTEST_MAIN(FontsTest)
#include "tst_fonts.moc"
