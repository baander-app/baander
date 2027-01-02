#pragma once

#include "books/book_view_module.h"
#include "desktop/client_names.h"

#include <QColor>
#include <QPointer>
#include <QQuickItem>
#include <QVariantMap>
#include <QtQmlIntegration/qqmlintegration.h>

#include <memory>

namespace baander::desktop {

/**
 * The pages of the open book, which an engine lays out in a browser view. The view comes from a module that is loaded when
 * this element is there first. It carries the messages between the engine and the client core, `books.hear` and
 * `books.takeCommands`, and gets the files of the book from `books.file`. It draws nothing else and never keeps the focus.
 */
class BookView : public QQuickItem, private books::ViewHost
{
    Q_OBJECT
    QML_ELEMENT
    /** The `desktopClient` of the context when a page sets none. */
    Q_PROPERTY(QObject *client READ client WRITE setClient NOTIFY clientChanged)
    /** Behind the pages. */
    Q_PROPERTY(QColor pageColor READ pageColor WRITE setPageColor NOTIFY pageColorChanged)
    /** Why there is no view, for the member. Empty while there is one. */
    Q_PROPERTY(QString problem READ problem NOTIFY problemChanged)
    /** The `address`, the `simpleFont` and the `typefaces` that the reader of the client core is opened with. */
    Q_PROPERTY(QString address READ address CONSTANT)
    Q_PROPERTY(QString simpleFont READ simpleFont CONSTANT)
    Q_PROPERTY(QVariantMap typefaces READ typefaces CONSTANT)

public:
    explicit BookView(QQuickItem *parent = nullptr);
    ~BookView() override;

    QObject *client() const { return client_; }
    void setClient(QObject *client);
    QColor pageColor() const { return pageColor_; }
    void setPageColor(const QColor &color);
    QString problem() const { return problem_; }
    static QString address();
    static QString simpleFont();
    static QVariantMap typefaces();

    /** Makes the view, also after the module was missing. */
    Q_INVOKABLE void start();
    /**
     * Tells the core once more that the engine is ready, if it is. The engine says so once, and each reader of the core waits
     * for it: another book or place opens another reader, while the view stays.
     */
    Q_INVOKABLE void announce();
    /** Gives the engine what the core has for it. */
    Q_INVOKABLE void passCommands();

signals:
    void clientChanged();
    void pageColorChanged();
    void problemChanged();
    /** A press on the pages has taken the focus, which belongs to the reader. */
    void keysTaken();

protected:
    void componentComplete() override;
    void geometryChange(const QRectF &now, const QRectF &before) override;

private:
    void hear(const QString &event) override;
    std::function<void()> fetch(const QString &path, std::shared_ptr<books::FileReceiver> receiver) override;
    QByteArray fontRules() const override;
    void takeKeys() override { emit keysTaken(); }
    void giveUp() override;

    void setProblem(const QString &problem);
    const client::Registry *names() const;

    QPointer<QObject> client_;
    QColor pageColor_ = Qt::white;
    QString problem_;
    QQuickItem *view_ = nullptr;
    /** What the engine of this view has said when it was ready, or empty. */
    QString ready_;
};

} // namespace baander::desktop
