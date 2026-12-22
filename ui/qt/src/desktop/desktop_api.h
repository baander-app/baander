#pragma once

#include "desktop/desktop_auth_controller.h"

#include <QJSValue>
#include <QObject>
#include <QString>
#include <QUrl>
#include <QVariantMap>

namespace baander::desktop {

/**
 * Authenticated JSON request bridge for desktop QML screens. It uses the desktop session's
 * DPoP-bound ApiClient (including automatic first-party refresh on expiry or one 401), and
 * answers callbacks and `responseReady` with `{ok, status, data, error, errorCode, errorReason,
 * retryAfterSeconds, networkError}`. Requests can be made with the convenience get/post/put/
 * patch/remove invokables or `request(method, path, body, query, callback)`. Passing no callback
 * is supported; connect to `responseReady(requestId, response)` instead.
 */
class DesktopApi : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool ready READ isReady NOTIFY readyChanged)
    Q_PROPERTY(bool authenticated READ isAuthenticated NOTIFY sessionChanged)

public:
    explicit DesktopApi(DesktopAuthController *auth, QObject *parent = nullptr);

    bool isReady() const;
    bool isAuthenticated() const;
    DesktopAuthController *auth() const { return auth_; }

    Q_INVOKABLE int request(const QString &method, const QString &path,
                            const QVariantMap &body = {}, const QVariantMap &query = {},
                            const QJSValue &callback = QJSValue());
    Q_INVOKABLE int get(const QString &path, const QJSValue &callback = QJSValue());
    Q_INVOKABLE int getWithQuery(const QString &path, const QVariantMap &query,
                                 const QJSValue &callback = QJSValue());
    Q_INVOKABLE int post(const QString &path, const QVariantMap &body,
                         const QJSValue &callback = QJSValue());
    Q_INVOKABLE int postWithQuery(const QString &path, const QVariantMap &body,
                                  const QVariantMap &query, const QJSValue &callback = QJSValue());
    Q_INVOKABLE int put(const QString &path, const QVariantMap &body,
                        const QJSValue &callback = QJSValue());
    Q_INVOKABLE int putWithQuery(const QString &path, const QVariantMap &body,
                                 const QVariantMap &query, const QJSValue &callback = QJSValue());
    Q_INVOKABLE int patch(const QString &path, const QVariantMap &body,
                          const QJSValue &callback = QJSValue());
    Q_INVOKABLE int patchWithQuery(const QString &path, const QVariantMap &body,
                                   const QVariantMap &query, const QJSValue &callback = QJSValue());
    Q_INVOKABLE int remove(const QString &path, const QVariantMap &body = {},
                           const QJSValue &callback = QJSValue());
    Q_INVOKABLE int removeWithQuery(const QString &path, const QVariantMap &body,
                                    const QVariantMap &query, const QJSValue &callback = QJSValue());
    Q_INVOKABLE int del(const QString &path, const QVariantMap &body = {},
                        const QJSValue &callback = QJSValue());
    /**
     * Posts one local image as multipart/form-data under fieldName. A file that is not JPEG, PNG or WebP, or
     * is larger than 10 MB, fails without a request: `image_type_unsupported` or `image_too_large`.
     */
    Q_INVOKABLE int upload(const QString &path, const QString &fieldName, const QUrl &fileUrl,
                           const QJSValue &callback = QJSValue());
    /** Answers `callback` with whether the configured server takes requests; needs no signed-in account. */
    Q_INVOKABLE void probeServer(const QJSValue &callback);
    Q_INVOKABLE QString imageSource(const QString &url) const;
    Q_INVOKABLE void reset();

signals:
    void responseReady(int requestId, const QVariantMap &response);
    void sessionChanged();
    void readyChanged();
    void resetOccurred();

private:
    int dispatch(const QString &method, const QString &path, const QVariantMap &body,
                 const QVariantMap &query, const QJSValue &callback);
    int sendRequest(const baander::core::ApiRequest &request, const QJSValue &callback);
    int deliverLocalResponse(const QVariantMap &response, const QJSValue &callback);
    static QString pathWithQuery(const QString &path, const QVariantMap &query);
    static QVariantMap responseMap(const baander::core::ApiResponse &response, bool sessionChanged);

    DesktopAuthController *auth_ = nullptr;
    quint64 sessionGeneration_ = 1;
    int nextRequestId_ = 1;
};

} // namespace baander::desktop
