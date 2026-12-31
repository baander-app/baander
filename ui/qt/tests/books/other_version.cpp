#include "books/book_view_module.h"

#include <QObject>

/** A view for books that came with another version of the app. */
class OtherVersion final : public QObject, public baander::books::ViewModule
{
    Q_OBJECT
    Q_PLUGIN_METADATA(IID "app.baander.BookView/1" FILE "other_version.json")
    Q_INTERFACES(baander::books::ViewModule)

public:
    OtherVersion() { qFatal("The code of another version runs."); }
    QQuickItem *createView(QQmlEngine *, baander::books::ViewHost *) override { return nullptr; }
};

#include "other_version.moc"
