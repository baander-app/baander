#include "baander/client/api/failure.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

const WallTime kNow = std::chrono::sys_days(std::chrono::year(2026) / 12 / 22) + 21h + 45min;

ApiAnswer answered(int status, std::string body = {}, HttpHeaders headers = {})
{
    ApiAnswer answer;
    answer.status = status;
    answer.body = std::move(body);
    answer.headers = std::move(headers);
    return answer;
}

ApiAnswer failed(HttpError error, std::string detail = {}, int status = 0)
{
    ApiAnswer answer = answered(status);
    answer.error = error;
    answer.detail = std::move(detail);
    return answer;
}

} // namespace

TEST_CASE("the server's message wins over the general sentence")
{
    const Failure failure = failureOf(answered(409, R"({"error":{"code":"queue_changed","message":"The queue changed.","details":{"reason":"stale"}}})"), kNow);
    CHECK(failure.message == "The queue changed.");
    CHECK(failure.code == "queue_changed");
    CHECK(failure.reason == "stale");
    CHECK(failure.status == 409);
    CHECK(failure.explained);
}

TEST_CASE("an OAuth error is told by its description, or by its code without one")
{
    CHECK(failureOf(answered(400, R"({"error":"invalid_grant","error_description":"The code has expired."})"), kNow).message
          == "The code has expired.");
    const Failure bare = failureOf(answered(400, R"({"error":"slow_down"})"), kNow);
    CHECK(bare.message == "slow_down");
    CHECK(bare.code == "slow_down");
}

TEST_CASE("the fields of a validation error replace its general message")
{
    const Failure failure = failureOf(answered(422, R"({"error":{"code":422,"message":"Validation failed","details":{"name":["Name is required."],"year":"Year is a number."}}})"), kNow);
    CHECK(failure.message == "Name is required. Year is a number.");
    CHECK(failure.code == "422");
    CHECK(failureOf(answered(422, R"({"error":{"message":"No.","details":{"name":["Name is required."]}}})"), kNow).message == "No.");
}

TEST_CASE("an answer without a message is told by its status")
{
    for (const std::string body : {"", "<html>Bad gateway</html>", "[]", "{}", R"({"error":{}})"}) {
        const Failure failure = failureOf(answered(502, body), kNow);
        CHECK(failure.message == "The server answered with status 502.");
        CHECK(failure.code.empty());
        CHECK_FALSE(failure.explained);
    }
    CHECK(failureOf(answered(500, R"({"message":"Out of order."})"), kNow).message == "Out of order.");
    CHECK(failureOf(answered(500, R"({"error":{"code":"broken"}})"), kNow).message == "broken");
}

TEST_CASE("a failure without an answer has a code and names the system's reason")
{
    const Failure refused = failureOf(failed(HttpError::Unreachable, "Connection refused"), kNow);
    CHECK(refused.message == "The server cannot be reached: Connection refused");
    CHECK(refused.code == "server_unreachable");
    CHECK(refused.explained);
    CHECK(failureOf(failed(HttpError::Unreachable), kNow).message == "The server cannot be reached.");
    CHECK(failureOf(failed(HttpError::TimedOut), kNow).code == "server_timeout");
    CHECK(failureOf(failed(HttpError::TooLarge, {}, 200), kNow).code == "answer_too_large");
    const Failure lost = failureOf(failed(HttpError::Interrupted, {}, 200), kNow);
    CHECK(lost.message == "The connection to the server was lost.");
    CHECK(lost.status == 200);
}

TEST_CASE("a request that was not sent says why")
{
    ApiAnswer answer;
    answer.notSent = NotSent::SignedOut;
    CHECK(failureOf(answer, kNow).message == "You are not signed in.");
    CHECK(failureOf(answer, kNow).code == "signed_out");
    answer.notSent = NotSent::KeyFailed;
    answer.detail = "the TPM is locked";
    CHECK(failureOf(answer, kNow).message == "The key of this sign-in cannot be used: the TPM is locked");
}

TEST_CASE("a redirect names the new address")
{
    ApiAnswer answer = answered(307);
    answer.movedTo = "https://music.baander.app";
    CHECK(failureOf(answer, kNow).message == "The server is at another address: https://music.baander.app");
    CHECK(failureOf(answer, kNow).code == "server_moved");
}

TEST_CASE("Retry-After as seconds and as a date")
{
    const auto wait = [](std::string value) { return retryAfterOf({{"retry-after", std::move(value)}}, kNow); };
    CHECK(wait("7") == 7s);
    CHECK(wait(" 30 ") == 30s);
    CHECK(wait("Tue, 22 Dec 2026 21:46:30 GMT") == 90s);
    CHECK(wait("Tue, 22 Dec 2026 21:00:00 GMT") == 1s);
    for (const std::string text : {"", "0", "-5", "soon", "7 seconds", "Tue, 22 Foo 2026 21:46:30 GMT"}) CHECK(wait(text) == 0s);
    CHECK(retryAfterOf({}, kNow) == 0s);
    CHECK(failureOf(answered(429, {}, {{"Retry-After", "12"}}), kNow).retryAfter == 12s);
}

TEST_CASE("a sentence names the time to wait")
{
    Failure failure = failureOf(answered(429, R"({"error":{"message":"Too many attempts."}})"), kNow);
    CHECK(sentence(failure) == "Too many attempts.");
    failure.retryAfter = 1s;
    CHECK(sentence(failure) == "Too many attempts. Try again in 1 second.");
    failure.retryAfter = 30s;
    CHECK(sentence(failure) == "Too many attempts. Try again in 30 seconds.");
}

TEST_CASE("a server that is away or starts is unreachable, whatever its words")
{
    const auto lost = [](HttpError error) {
        ApiAnswer answer;
        answer.error = error;
        return isUnreachable(failureOf(answer, kNow));
    };
    CHECK(lost(HttpError::Unreachable));
    CHECK(lost(HttpError::TimedOut));
    CHECK(lost(HttpError::Interrupted));
    CHECK_FALSE(lost(HttpError::TooLarge));
    CHECK(isUnreachable(failureOf(answered(503), kNow)));
    // This one answered, and asking again would take as long.
    CHECK_FALSE(isUnreachable(failureOf(answered(503, R"({"error":{"message":"The database took too long to answer.","details":{"reason":"query_time_limit"}}})"), kNow)));
    CHECK_FALSE(isUnreachable(failureOf(answered(500), kNow)));
    CHECK_FALSE(isUnreachable(failure("not_allowed", "The host of this network cannot be reached by guests.")));
}
