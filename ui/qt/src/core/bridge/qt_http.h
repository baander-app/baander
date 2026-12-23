#pragma once

#include "baander/client/platform/http.h"

#include <QByteArray>
#include <QNetworkAccessManager>
#include <QPointer>

#include <functional>

namespace baander::core {

/** A sink that takes the bytes as they arrive. */
class QtHttpSink : public client::HttpSink
{
public:
    virtual void write(const QByteArray &bytes) = 0;
};

/** The largest block a QtHttpBlockSink gets, and what QtHttp reads ahead of it. */
inline constexpr qint64 kHttpBlockBytes = 1024 * 1024;

/**
 * A sink that may take its time, as a file on a slow disk does. It gets the next block when it has
 * stored the last one, and meanwhile the server is held back.
 */
class QtHttpBlockSink : public client::HttpSink
{
public:
    /** Calls `done` once on this thread, after this call has returned: false when the block was not stored whole. */
    virtual void write(const QByteArray &block, std::function<void(bool stored)> done) = 0;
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
