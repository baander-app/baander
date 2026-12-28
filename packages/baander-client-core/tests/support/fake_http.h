#pragma once

#include "baander/client/base/json.h"
#include "baander/client/platform/http.h"

#include <deque>
#include <memory>
#include <optional>
#include <string>
#include <utility>

namespace baander::client::test {

/** Keeps every request and answers when the test says so. */
class FakeHttp final : public Http
{
public:
    /** One request, which stays after its call has ended. */
    struct Exchange
    {
        HttpRequest request;
        HttpHandlers handlers;
        bool cancelled = false;
        bool finished = false;
        /** Where the client wants the body of a request with a sink. */
        std::optional<HttpBody> place;

        std::string header(std::string_view name) const { return std::string(headerValue(request.headers, name)); }
        std::string target() const { return request.url.text(); }
        Json json() const { return Json::parse(request.body).value_or(Json()); }
        bool isOpen() const { return !cancelled && !finished; }

        void head(int status, HttpHeaders headers = {})
        {
            if (cancelled) return;
            // The handler may start another request, which moves this one's call.
            const auto handler = handlers.head;
            handler({status, std::move(headers)});
        }

        /** The sink has taken this many bytes of the body. */
        void stored(std::size_t bytes)
        {
            if (cancelled) return;
            const auto handler = handlers.stored;
            handler(bytes);
        }

        void done(HttpResult result)
        {
            if (cancelled) return;
            finished = true;
            const auto handler = handlers.done;
            handler(std::move(result));
        }

        void answer(int status, const Json &body = {}, HttpHeaders headers = {})
        {
            head(status, std::move(headers));
            done({.error = HttpError::None, .detail = {}, .body = body.isNull() ? std::string() : body.dump()});
        }

        void fail(HttpError error, std::string detail = {}) { done({.error = error, .detail = std::move(detail), .body = {}}); }
    };

    std::unique_ptr<HttpCall> start(HttpRequest request, HttpHandlers handlers) override
    {
        auto exchange = std::make_shared<Exchange>();
        exchange->request = std::move(request);
        exchange->handlers = std::move(handlers);
        exchanges_.push_back(exchange);
        return std::make_unique<Call>(std::move(exchange));
    }

    std::size_t connections() const override { return room; }
    std::size_t room = 6;

    std::size_t count() const { return exchanges_.size(); }
    Exchange &at(std::size_t index) { return *exchanges_.at(index); }
    Exchange &last() { return *exchanges_.back(); }

private:
    struct Call final : HttpCall
    {
        explicit Call(std::shared_ptr<Exchange> started) : exchange(std::move(started)) {}
        ~Call() override { exchange->cancelled = !exchange->finished; }
        void receive(HttpBody place) override { exchange->place = place; }

        std::shared_ptr<Exchange> exchange;
    };

    std::deque<std::shared_ptr<Exchange>> exchanges_;
};

} // namespace baander::client::test
