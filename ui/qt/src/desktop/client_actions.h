#pragma once

#include "desktop/client_names.h"

#include <QJSValue>
#include <QPointer>
#include <QQmlParserStatus>
#include <QtQmlIntegration/qqmlintegration.h>
#include <QUrl>
#include <QVariantMap>

#include <map>

namespace baander::desktop {

/**
 * Operations of the client core by their names. Each answers its callback once with
 * `{ok, value, text, error, code, status, reason}`, where `text` is that of an operation that gives a file and
 * `error` is a sentence to show. Nothing is called back after the element has gone, though the server may
 * still carry the operation out.
 */
class ClientActions : public QObject, public QQmlParserStatus
{
    Q_OBJECT
    Q_INTERFACES(QQmlParserStatus)
    QML_ELEMENT
    /** The `desktopClient` of the context when a page sets none. */
    Q_PROPERTY(QObject *client READ client WRITE setClient NOTIFY clientChanged)
    /** An operation is on its way. */
    Q_PROPERTY(bool busy READ isBusy NOTIFY busyChanged)

public:
    explicit ClientActions(QObject *parent = nullptr);

    QObject *client() const { return client_; }
    void setClient(QObject *client);
    bool isBusy() const { return !running_.empty(); }

    Q_INVOKABLE void call(const QString &name, const QVariantMap &parameters = {}, const QJSValue &callback = {});
    /** Calls an operation that takes a picture with the one in this file. */
    Q_INVOKABLE void upload(const QString &name, const QVariantMap &parameters, const QUrl &file, const QJSValue &callback = {});
    /** Calls an operation that takes a file with the bytes of this one, or with none when it cannot be read, which the operation refuses. */
    Q_INVOKABLE void uploadFile(const QString &name, const QVariantMap &parameters, const QUrl &file, const QJSValue &callback = {});
    /** Calls an operation that writes a file, with the one that the person chose as its `path`. */
    Q_INVOKABLE void saveTo(const QString &name, QVariantMap parameters, const QUrl &file, const QJSValue &callback = {});

    void classBegin() override {}
    void componentComplete() override;

signals:
    void clientChanged();
    void busyChanged();

private:
    void start(const QString &name, client::NamedCall call, const QJSValue &callback);
    void answer(QJSValue callback, const client::NamedOutcome &outcome);

    QPointer<QObject> client_;
    int lastCall_ = 0;
    std::map<int, client::Connection> running_;
};

} // namespace baander::desktop
