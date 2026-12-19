#include "fake_input_sources.h"

#include "input/cec_wake.h"
#include "input/gamepad.h"
#include "input/key_mapping.h"

#include <QTest>

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::input;
using namespace baander::input::test;

class InputMappingTest : public QObject
{
    Q_OBJECT

private slots:
    void normalizesKeyboardAndMediaKeys_data()
    {
        QTest::addColumn<int>("qtKey");
        QTest::addColumn<InputKey>("inputKey");
        QTest::addColumn<int>("canonicalKey");

        QTest::newRow("left") << int(Qt::Key_Left) << InputKey::Left << int(Qt::Key_Left);
        QTest::newRow("right") << int(Qt::Key_Right) << InputKey::Right << int(Qt::Key_Right);
        QTest::newRow("up") << int(Qt::Key_Up) << InputKey::Up << int(Qt::Key_Up);
        QTest::newRow("down") << int(Qt::Key_Down) << InputKey::Down << int(Qt::Key_Down);
        QTest::newRow("return") << int(Qt::Key_Return) << InputKey::Ok << int(Qt::Key_Return);
        QTest::newRow("enter") << int(Qt::Key_Enter) << InputKey::Ok << int(Qt::Key_Return);
        QTest::newRow("select") << int(Qt::Key_Select) << InputKey::Ok << int(Qt::Key_Return);
        QTest::newRow("escape") << int(Qt::Key_Escape) << InputKey::Back << int(Qt::Key_Escape);
        QTest::newRow("back") << int(Qt::Key_Back) << InputKey::Back << int(Qt::Key_Escape);
        QTest::newRow("cancel") << int(Qt::Key_Cancel) << InputKey::Back << int(Qt::Key_Escape);
        QTest::newRow("media-toggle") << int(Qt::Key_MediaTogglePlayPause)
                                      << InputKey::PlayPause << int(Qt::Key_MediaTogglePlayPause);
        QTest::newRow("media-play") << int(Qt::Key_MediaPlay) << InputKey::Play << int(Qt::Key_MediaPlay);
        QTest::newRow("media-pause") << int(Qt::Key_MediaPause) << InputKey::Pause << int(Qt::Key_MediaPause);
        QTest::newRow("media-stop") << int(Qt::Key_MediaStop) << InputKey::Stop << int(Qt::Key_MediaStop);
        QTest::newRow("media-next") << int(Qt::Key_MediaNext) << InputKey::Next << int(Qt::Key_MediaNext);
        QTest::newRow("media-previous") << int(Qt::Key_MediaPrevious)
                                        << InputKey::Previous << int(Qt::Key_MediaPrevious);
        QTest::newRow("play") << int(Qt::Key_Play) << InputKey::Play << int(Qt::Key_MediaPlay);
        QTest::newRow("pause") << int(Qt::Key_Pause) << InputKey::Pause << int(Qt::Key_MediaPause);
        QTest::newRow("stop") << int(Qt::Key_Stop) << InputKey::Stop << int(Qt::Key_MediaStop);
    }

    void normalizesKeyboardAndMediaKeys()
    {
        QFETCH(int, qtKey);
        QFETCH(InputKey, inputKey);
        QFETCH(int, canonicalKey);
        const auto normalized = normalizeQtKey(qtKey);
        QVERIFY(normalized.has_value());
        QCOMPARE(*normalized, inputKey);
        QCOMPARE(int(qtKeyFor(*normalized)), canonicalKey);
    }

    void leavesTextAndEditingKeysUntouched()
    {
        for (const int key : {int(Qt::Key_A), int(Qt::Key_Z), int(Qt::Key_0), int(Qt::Key_Space),
                              int(Qt::Key_Backspace), int(Qt::Key_Tab), int(Qt::Key_F1)}) {
            QVERIFY(!normalizeQtKey(key).has_value());
        }
    }

    void mapsGamepadButtonsToNormalizedKeys()
    {
        QCOMPARE(*keyForGamepadButton(GamepadButton::DpadUp), InputKey::Up);
        QCOMPARE(*keyForGamepadButton(GamepadButton::DpadDown), InputKey::Down);
        QCOMPARE(*keyForGamepadButton(GamepadButton::DpadLeft), InputKey::Left);
        QCOMPARE(*keyForGamepadButton(GamepadButton::DpadRight), InputKey::Right);
        QCOMPARE(*keyForGamepadButton(GamepadButton::A), InputKey::Ok);
        QCOMPARE(*keyForGamepadButton(GamepadButton::B), InputKey::Back);
        QCOMPARE(*keyForGamepadButton(GamepadButton::Start), InputKey::PlayPause);
        QCOMPARE(*keyForGamepadButton(GamepadButton::Back), InputKey::Back);
        QCOMPARE(int(qtKeyFor(*keyForGamepadButton(GamepadButton::A))), int(Qt::Key_Return));
        QCOMPARE(int(qtKeyFor(*keyForGamepadButton(GamepadButton::B))), int(Qt::Key_Escape));
        QCOMPARE(int(qtKeyFor(*keyForGamepadButton(GamepadButton::Start))),
                 int(Qt::Key_MediaTogglePlayPause));
    }

    void parsesCecPhysicalAddresses()
    {
        quint16 address = 0;
        QVERIFY(parseCecPhysicalAddress(u"1.0.0.0"_s, &address));
        QCOMPARE(address, quint16(0x1000));
        QVERIFY(parseCecPhysicalAddress(u"2.1.0.0"_s, &address));
        QCOMPARE(address, quint16(0x2100));
        QVERIFY(parseCecPhysicalAddress(u"A.b.C.d"_s, &address));
        QCOMPARE(address, quint16(0xABCD));

        for (const QString &invalid : {u""_s, u"1.0.0"_s, u"1.0.0.0.0"_s, u"1.0.0.g"_s,
                                      u"10.0.0.0"_s, u"0.0.0.0"_s, u"f.f.f.f"_s}) {
            QVERIFY2(!parseCecPhysicalAddress(invalid, &address), qPrintable(invalid));
        }
    }

    void wakeWritesImageViewOnThenActiveSource()
    {
        auto device = std::make_unique<FakeCecDevice>();
        FakeCecDevice *fake = device.get();
        CecWakeSender sender(u"1.0.0.0"_s, std::move(device));
        QVERIFY(sender.configured());
        QVERIFY(sender.sendWake());
        QVERIFY(sender.lastError().isEmpty());
        QCOMPARE(fake->messages.size(), 2);
        QCOMPARE(fake->messages.at(0).bytes, QByteArray::fromHex("4004"));
        QCOMPARE(fake->messages.at(1).bytes, QByteArray::fromHex("4f821000"));
    }

    void wakeUsesTheConfiguredPhysicalAddress()
    {
        auto device = std::make_unique<FakeCecDevice>();
        FakeCecDevice *fake = device.get();
        CecWakeSender sender(u"2.1.0.0"_s, std::move(device));
        QVERIFY(sender.sendWake());
        QCOMPARE(fake->messages.size(), 2);
        QCOMPARE(fake->messages.at(1).bytes, QByteArray::fromHex("4f822100"));
    }

    void wakeStopsAtTheFirstFailureAndReportsIt()
    {
        auto device = std::make_unique<FakeCecDevice>();
        FakeCecDevice *fake = device.get();
        fake->failOnCall = 0;
        CecWakeSender sender(u"1.0.0.0"_s, std::move(device));
        QVERIFY(!sender.sendWake());
        QCOMPARE(fake->calls, 1);
        QVERIFY(fake->messages.isEmpty());
        QVERIFY(sender.lastError().contains(u"not connected"_s));
    }

    void wakeReportsASecondMessageFailure()
    {
        auto device = std::make_unique<FakeCecDevice>();
        FakeCecDevice *fake = device.get();
        fake->failOnCall = 1;
        CecWakeSender sender(u"1.0.0.0"_s, std::move(device));
        QVERIFY(!sender.sendWake());
        QCOMPARE(fake->calls, 2);
        QCOMPARE(fake->messages.size(), 1);
        QCOMPARE(fake->messages.at(0).bytes, QByteArray::fromHex("4004"));
        QVERIFY(sender.lastError().contains(u"not connected"_s));
    }

    void wakeRefusesAnInvalidPhysicalAddress()
    {
        auto device = std::make_unique<FakeCecDevice>();
        FakeCecDevice *fake = device.get();
        CecWakeSender sender(u"1.0.0"_s, std::move(device));
        QVERIFY(!sender.configured());
        QVERIFY(!sender.sendWake());
        QCOMPARE(fake->calls, 0);
        QVERIFY(sender.lastError().contains(u"Invalid CEC physical address"_s));
    }
};

QTEST_GUILESS_MAIN(InputMappingTest)
#include "tst_input_mapping.moc"
