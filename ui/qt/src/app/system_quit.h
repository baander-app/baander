#pragma once

#include <QObject>

#include <functional>

namespace baander::app {

/**
 * Holds back the system's own request to quit, such as Quit in the Dock of macOS or the end of its session, until
 * the client has stopped playback. A refused request would cancel the end of the session, so the request waits in an
 * event loop of its own, which ends with the application.
 */
class SystemQuit : public QObject
{
    Q_OBJECT

public:
    /** The client's own quit arrives as the same event, and a second request is one not to wait: both pass once `ending` is true. */
    explicit SystemQuit(std::function<bool()> ending, QObject *parent = nullptr);

signals:
    /** Ends the client in order. When `ending` stays false after it, the request passes at once. */
    void requested();

protected:
    bool eventFilter(QObject *watched, QEvent *event) override;

private:
    std::function<bool()> ending_;
};

} // namespace baander::app
