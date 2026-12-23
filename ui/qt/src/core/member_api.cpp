#include "core/member_api.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "core/tv_client.h"

namespace baander::core {

client::MemberAccess memberAccess(client::Http &http, MemberStore &store, KeyStorage &keys)
{
    static QtLog log;
    return {
        .loop = appLoop(),
        .http = http,
        .members = store.core(),
        .keys = keys.core(),
        .log = log,
        .oauthClient = kTvDeviceClientId.data(),
    };
}

MemberApi::MemberApi(MemberStore &store, KeyStorage &keys, const QUrl &baseUrl, const QString &memberId, QObject *parent)
    : QObject(parent)
{
    auto api = client::MemberApi::open(memberAccess(http_, store, keys), toCore(memberId), urlToCore(baseUrl).value_or(client::Url()));
    if (!api) {
        error_ = toQt(api.error().message);
        return;
    }
    api_ = std::move(*api);
    client_ = std::make_unique<ApiClient>(api_->client());
}

} // namespace baander::core
