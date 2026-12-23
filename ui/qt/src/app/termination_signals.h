#pragma once

#include <QObject>

class QSocketNotifier;

namespace baander::app {

/**
 * Turns SIGTERM and SIGINT, with which a session or a terminal ends the client, into an event of the main thread.
 * Only the first of each: a second one ends the process at once. Windows has neither, and there it does nothing.
 *
 * There is one at a time.
 */
class TerminationSignals : public QObject
{
    Q_OBJECT

public:
    explicit TerminationSignals(QObject *parent = nullptr);
    ~TerminationSignals() override;

signals:
    void received();

private:
    QSocketNotifier *notifier_ = nullptr;
};

} // namespace baander::app
