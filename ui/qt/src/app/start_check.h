#pragma once

#include <QList>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QTemporaryDir>

#include <memory>
#include <optional>

class QQuickWindow;

namespace baander::app {

/**
 * Proves that an installation starts with all of its parts: a drawn first screen, the fonts of the app, libmpv, the view
 * for books and gamepads.
 * A library that is missing from a package shows only when it is loaded, and the view for books is loaded with the first book.
 * Its pages come from a program of their own, so the check waits until that one has loaded the engine.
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

    /**
     * False when the system gives the check the folders of the user, as macOS does with another HOME. The application has to
     * end then, before it reads or writes anything.
     */
    bool isApart() const { return !folders_.isEmpty(); }

    /** Ends the application with 0 when every part works, or else with 1. */
    void watch(QQuickWindow *window);

private:
    struct Part
    {
        QString name;
        /** Empty for a part that works. */
        QString problem;
    };

    class BookHost;

    void openBooks(QQuickWindow *window);
    void finish(const QString &windowProblem, const QString &bookProblem);

    QString report_;
    QTemporaryDir settings_;
    /** Folders for the data that are its own, and go with it. */
    QStringList folders_;
    std::unique_ptr<BookHost> bookHost_;
    bool windowDrawn_ = false;
    bool finished_ = false;
};

} // namespace baander::app
