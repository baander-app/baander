#include "fake_input_sources.h"

#include "input/input_manager.h"

#include <QQmlComponent>
#include <QQmlEngine>
#include <QQuickItem>
#include <QQuickWindow>
#include <QTest>

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::input;
using namespace baander::input::test;

namespace {

struct FocusWindow
{
    QQmlEngine engine;
    QQmlComponent *component = nullptr;
    QQuickWindow *window = nullptr;
    QObject *root = nullptr;
    QQuickItem *first = nullptr;
    QQuickItem *second = nullptr;

    ~FocusWindow() { reset(); }

    void reset()
    {
        if (window != nullptr) window->hide();
        delete root;
        root = nullptr;
        delete window;
        window = nullptr;
        delete component;
        component = nullptr;
        first = nullptr;
        second = nullptr;
    }

    bool load()
    {
        component = new QQmlComponent(&engine);
        component->setData(QByteArrayLiteral(R"(
            import QtQuick
            Item {
                id: root
                objectName: "keyRoot"
                property var seen: []
                property alias firstItem: firstItem
                property alias secondItem: secondItem
                Item {
                    id: firstItem
                    objectName: "firstItem"
                    focus: true
                    Keys.onPressed: function(event) {
                        root.seen = root.seen.concat([event.key]);
                        event.accepted = true;
                    }
                }
                Item {
                    id: secondItem
                    objectName: "secondItem"
                    Keys.onPressed: function(event) {
                        root.seen = root.seen.concat([event.key]);
                        event.accepted = true;
                    }
                }
            }
        )"), QUrl(u"qrc:/input/FocusWindow.qml"_s));
        if (!component->isReady()) {
            qWarning("%s", qPrintable(component->errorString()));
            return false;
        }
        window = new QQuickWindow();
        window->resize(640, 480);
        root = component->create();
        if (root == nullptr) return false;
        auto *item = qobject_cast<QQuickItem *>(root);
        if (item == nullptr) return false;
        item->setParentItem(window->contentItem());
        first = root->property("firstItem").value<QQuickItem *>();
        second = root->property("secondItem").value<QQuickItem *>();
        window->show();
        if (first != nullptr) first->forceActiveFocus();
        QTest::qWait(0);
        return first != nullptr && second != nullptr;
    }

    QVariantList seen() const { return root->property("seen").toList(); }
};

QList<int> intKeys(const QVariantList &values)
{
    QList<int> keys;
    for (const QVariant &value : values) keys.append(value.toInt());
    return keys;
}

} // namespace

class InputManagerTest : public QObject
{
    Q_OBJECT

private slots:
    void syntheticKeyReachesTheFocusedQmlItem()
    {
        FocusWindow fixture;
        QVERIFY(fixture.load());
        QVERIFY(fixture.first->hasActiveFocus());

        InputManager input;
        input.start();
        QVERIFY(input.injectKey(InputKey::Ok));
        QTRY_COMPARE(intKeys(fixture.seen()), QList<int>{int(Qt::Key_Return)});

        QVERIFY(input.injectKey(InputKey::Left, fixture.window));
        QTRY_COMPARE(intKeys(fixture.seen()),
                     (QList<int>{int(Qt::Key_Return), int(Qt::Key_Left)}));
    }

    void syntheticKeyOnlyReachesTheFocusedItem()
    {
        FocusWindow fixture;
        QVERIFY(fixture.load());
        fixture.second->forceActiveFocus();
        QTRY_VERIFY(fixture.second->hasActiveFocus());

        InputManager input;
        input.start();
        QVERIFY(input.injectKey(InputKey::Down));
        QTRY_COMPARE(intKeys(fixture.seen()), QList<int>{int(Qt::Key_Down)});
    }

    void keyboardSelectAndBackReachQmlAsNormalizedKeys()
    {
        FocusWindow fixture;
        QVERIFY(fixture.load());

        InputManager input;
        input.start();
        QTest::keyClick(fixture.window, Qt::Key_Select);
        QTRY_COMPARE(intKeys(fixture.seen()), QList<int>{int(Qt::Key_Return)});
        QTest::keyClick(fixture.window, Qt::Key_Back);
        QTRY_COMPARE(intKeys(fixture.seen()),
                     (QList<int>{int(Qt::Key_Return), int(Qt::Key_Escape)}));
    }

    void mediaRemoteKeysReachTheFocusedQmlItem()
    {
        FocusWindow fixture;
        QVERIFY(fixture.load());

        InputManager input;
        input.start();
        QTest::keyClick(fixture.window, Qt::Key_MediaTogglePlayPause);
        QTRY_COMPARE(intKeys(fixture.seen()), QList<int>{int(Qt::Key_MediaTogglePlayPause)});
        QTest::keyClick(fixture.window, Qt::Key_MediaPlay);
        QTRY_COMPARE(intKeys(fixture.seen()),
                     (QList<int>{int(Qt::Key_MediaTogglePlayPause), int(Qt::Key_MediaPlay)}));
        QTest::keyClick(fixture.window, Qt::Key_MediaPause);
        QTRY_COMPARE(intKeys(fixture.seen()),
                     (QList<int>{int(Qt::Key_MediaTogglePlayPause), int(Qt::Key_MediaPlay),
                                 int(Qt::Key_MediaPause)}));
    }

    void gamepadDpadABAndStartMapToNormalizedKeys()
    {
        FocusWindow fixture;
        QVERIFY(fixture.load());

        FakeGamepadSource *fake = nullptr;
        InputOptions options;
        options.gamepadSourceFactory = [&fake] {
            auto source = std::make_unique<FakeGamepadSource>();
            fake = source.get();
            return source;
        };
        InputManager input(options);
        input.start();
        QVERIFY(fake != nullptr);
        QVERIFY(fake->started);

        fake->press(GamepadButton::DpadUp);
        fake->press(GamepadButton::DpadDown);
        fake->press(GamepadButton::DpadLeft);
        fake->press(GamepadButton::DpadRight);
        fake->press(GamepadButton::A);
        fake->press(GamepadButton::B);
        fake->press(GamepadButton::Start);
        fake->release(GamepadButton::A);

        const QList<int> expected{
            int(Qt::Key_Up), int(Qt::Key_Down), int(Qt::Key_Left), int(Qt::Key_Right),
            int(Qt::Key_Return), int(Qt::Key_Escape), int(Qt::Key_MediaTogglePlayPause),
        };
        QTRY_COMPARE_WITH_TIMEOUT(intKeys(fixture.seen()), expected, 2000);
        QTest::qWait(30);
        QCOMPARE(intKeys(fixture.seen()), expected);
    }

    void cecWakeGoesThroughTheConfiguredDevice()
    {
        FakeCecDevice *fake = nullptr;
        InputOptions options;
        options.cecPhysicalAddress = u"2.1.0.0"_s;
        options.cecDeviceFactory = [&fake] {
            auto device = std::make_unique<FakeCecDevice>();
            fake = device.get();
            return device;
        };
        InputManager input(options);
        QVERIFY(input.sendWake());
        QVERIFY(fake != nullptr);
        QCOMPARE(fake->messages.size(), 2);
        QCOMPARE(fake->messages.at(0).bytes, QByteArray::fromHex("4004"));
        QCOMPARE(fake->messages.at(1).bytes, QByteArray::fromHex("4f822100"));
    }

    void stoppingRemovesTheFilterAndStopsTheGamepadSource()
    {
        FocusWindow fixture;
        QVERIFY(fixture.load());

        FakeGamepadSource *fake = nullptr;
        InputOptions options;
        options.gamepadSourceFactory = [&fake] {
            auto source = std::make_unique<FakeGamepadSource>();
            fake = source.get();
            return source;
        };
        InputManager input(options);
        input.start();
        QVERIFY(fake != nullptr && fake->started);
        input.stop();
        QVERIFY(!fake->started);

        QTest::keyClick(fixture.window, Qt::Key_Select);
        QTRY_COMPARE(intKeys(fixture.seen()), QList<int>{int(Qt::Key_Select)});
    }
};

QTEST_MAIN(InputManagerTest)
#include "tst_input_manager.moc"
