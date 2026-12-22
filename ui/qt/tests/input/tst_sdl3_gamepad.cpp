#include "input/gamepad.h"

#include <SDL3/SDL.h>

#include <QTest>

#ifdef Q_OS_UNIX
#include <signal.h>
#endif

using namespace baander::input;

class Sdl3GamepadTest : public QObject
{
    Q_OBJECT

private slots:
    void mapsRealSdlButtonConstants()
    {
        QCOMPARE(gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_SOUTH), std::optional<GamepadButton>(GamepadButton::A));
        QCOMPARE(gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_EAST), std::optional<GamepadButton>(GamepadButton::B));
        QCOMPARE(gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_START), std::optional<GamepadButton>(GamepadButton::Start));
        QCOMPARE(gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_BACK), std::optional<GamepadButton>(GamepadButton::Back));
        QCOMPARE(gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_DPAD_UP),
                 std::optional<GamepadButton>(GamepadButton::DpadUp));
        QCOMPARE(gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_DPAD_DOWN),
                 std::optional<GamepadButton>(GamepadButton::DpadDown));
        QCOMPARE(gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_DPAD_LEFT),
                 std::optional<GamepadButton>(GamepadButton::DpadLeft));
        QCOMPARE(gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_DPAD_RIGHT),
                 std::optional<GamepadButton>(GamepadButton::DpadRight));
        QVERIFY(!gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_WEST).has_value());
        QVERIFY(!gamepadButtonForSdl(SDL_GAMEPAD_BUTTON_INVALID).has_value());
    }

    void startsAndStopsWithoutAWindowOrGamepad()
    {
        SdlGamepadSource source;
        if (!source.start([](GamepadButton, bool) {})) {
            QSKIP("SDL3 gamepad subsystem is not available in this environment");
        }
        QVERIFY(source.initialized());
        QTest::qWait(50);
        source.stop();
        QVERIFY(!source.initialized());

        QVERIFY(source.start([](GamepadButton, bool) {}));
        QTest::qWait(20);
        source.stop();
    }

#ifdef Q_OS_UNIX
    void leavesTheRequestsToEndTheProcessToTheSystem()
    {
        SdlGamepadSource source;
        for (const int request : {SIGTERM, SIGINT}) {
            // SDL replaces only the system's own handling, and Qt Test has replaced that already.
            struct sigaction system {};
            struct sigaction before {};
            struct sigaction during {};
            system.sa_handler = SIG_DFL;
            QCOMPARE(sigaction(request, &system, &before), 0);
            const bool started = source.start([](GamepadButton, bool) {});
            QCOMPARE(sigaction(request, nullptr, &during), 0);
            source.stop();
            QCOMPARE(sigaction(request, &before, nullptr), 0);
            if (!started) QSKIP("SDL3 gamepad subsystem is not available in this environment");
            QVERIFY(during.sa_handler == SIG_DFL);
        }
    }
#endif
};

QTEST_GUILESS_MAIN(Sdl3GamepadTest)
#include "tst_sdl3_gamepad.moc"
