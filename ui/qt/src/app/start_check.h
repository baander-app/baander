#pragma once

#include <QList>
#include <QObject>
#include <QString>
#include <QTemporaryDir>

#include <optional>

class QQuickWindow;

namespace baander::app {

/**
 * Proves that an installation starts with all of its parts: a drawn first screen, the fonts of the app, libmpv, the view
 * for books and gamepads.
 * A library that is missing from a package shows only when it is loaded, and the view for books is loaded with the first book.
 *
 * It keeps its settings, keys and data apart from those of the user.
 */
class StartCheck : public QObject
{
    Q_OBJECT

public:
    /** The file after `--check-start`, which both leave the arguments. Nothing without the option. */
    static std::optional<QString> takeArgument(int &argc, char *argv[]);

    /** Before anything reads settings. The application exists already. */
    explicit StartCheck(QString report);
    ~StartCheck() override;

    /** Ends the application with 0 when every part works, or else with 1. */
    void watch(QQuickWindow *window);

private:
    struct Part
    {
        QString name;
        /** Empty for a part that works. */
        QString problem;
    };

    void finish(const QString &windowProblem);

    QString report_;
    QTemporaryDir settings_;
    bool finished_ = false;
};

} // namespace baander::app
