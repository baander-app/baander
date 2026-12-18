#include "core/qr_code.h"

#include <QVariantList>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;

class QrCodeTest : public QObject
{
    Q_OBJECT

private slots:
    void encodesAUrlWithQuietZoneAndFinderPattern()
    {
        QString error;
        const QrCode code = QrCode::encodeText(u"https://baander.app/device?user_code=BCDF-GHJK"_s, 4, &error);
        QVERIFY2(code.isValid(), qPrintable(error));
        QVERIFY(error.isEmpty());
        QVERIFY(code.size() >= 29);
        QCOMPARE(code.matrix().size(), code.size());

        for (int i = 0; i < code.size(); ++i) {
            QCOMPARE(code.matrix().at(i).size(), code.size());
            for (int border = 0; border < 4; ++border) {
                QCOMPARE(code.matrix().at(i).at(border), false);
                QCOMPARE(code.matrix().at(i).at(code.size() - 1 - border), false);
                QCOMPARE(code.matrix().at(border).at(i), false);
                QCOMPARE(code.matrix().at(code.size() - 1 - border).at(i), false);
            }
        }

        const int offset = 4;
        const QVector<bool> finderTop{true, true, true, true, true, true, true};
        const QVector<bool> finderSide{true, false, false, false, false, false, true};
        const QVector<bool> finderInner{true, false, true, true, true, false, true};
        for (int col = 0; col < 7; ++col) {
            QCOMPARE(code.matrix().at(offset).at(offset + col), finderTop.at(col));
            QCOMPARE(code.matrix().at(offset + 2).at(offset + col), finderInner.at(col));
        }
        QCOMPARE(code.matrix().at(offset + 1).mid(offset, 7), finderSide);

        const QVariantList rows = code.toVariantList();
        QCOMPARE(rows.size(), code.size());
        QCOMPARE(rows.first().toList().size(), code.size());
        QCOMPARE(rows.first().toList().first().toBool(), false);
        QCOMPARE(rows.at(4).toList().at(4).toBool(), true);
    }

    void sameTextIsDeterministicAndDifferentTextDiffers()
    {
        const QrCode first = QrCode::encodeText(u"https://baander.app/device?user_code=AAAA-BBBB"_s);
        const QrCode second = QrCode::encodeText(u"https://baander.app/device?user_code=AAAA-BBBB"_s);
        const QrCode other = QrCode::encodeText(u"https://baander.app/device?user_code=CCCC-DDDD"_s);
        QVERIFY(first.isValid());
        QCOMPARE(first.matrix(), second.matrix());
        QVERIFY(first.matrix() != other.matrix());
    }

    void negativeBorderIsAnError()
    {
        QString error;
        const QrCode code = QrCode::encodeText(u"https://baander.app"_s, -1, &error);
        QVERIFY(!code.isValid());
        QVERIFY(!error.isEmpty());
    }
};

QTEST_GUILESS_MAIN(QrCodeTest)
#include "tst_qr_code.moc"
