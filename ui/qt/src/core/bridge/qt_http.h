#pragma once

#include "baander/client/platform/http.h"

#include <QByteArray>
#include <QNetworkAccessManager>
#include <QPointer>

namespace baander::core {

/** The kind of sink QtHttp fills. */
class QtHttpSink : public client::HttpSink
{
public:
    virtual void write(const QByteArray &bytes) = 0;
};

/** Sends the client core's requests through a QNetworkAccessManager. */
class QtHttp final : public client::Http
{
public:
    explicit QtHttp(QNetworkAccessManager *manager) : manager_(manager) {}

    std::unique_ptr<client::HttpCall> start(client::HttpRequest request, client::HttpHandlers handlers) override;

private:
    QPointer<QNetworkAccessManager> manager_;
};

} // namespace baander::core
