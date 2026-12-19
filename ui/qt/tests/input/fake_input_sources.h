#pragma once

#include "input/cec_wake.h"
#include "input/gamepad.h"

#include <QList>
#include <QString>

#include <utility>

namespace baander::input::test {

class FakeCecDevice : public CecDevice
{
public:
    bool transmit(const CecMessage &message, QString *error) override
    {
        const int call = calls++;
        if (failOnCall == call) {
            if (error != nullptr) *error = failureMessage;
            return false;
        }
        messages.append(message);
        return true;
    }

    QList<CecMessage> messages;
    int calls = 0;
    int failOnCall = -1;
    QString failureMessage = QStringLiteral("CEC device is not connected");
};

class FakeGamepadSource : public GamepadSource
{
public:
    bool start(ButtonCallback onButton) override
    {
        callback = std::move(onButton);
        started = true;
        return true;
    }

    void stop() override
    {
        started = false;
        callback = {};
    }

    void press(GamepadButton button)
    {
        if (callback) callback(button, true);
    }

    void release(GamepadButton button)
    {
        if (callback) callback(button, false);
    }

    bool started = false;
    ButtonCallback callback;
};

} // namespace baander::input::test
