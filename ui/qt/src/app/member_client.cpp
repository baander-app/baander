#include "app/member_client.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include "baander/client/app/server_names.h"
#include "baander/client/base/text.h"

#include <utility>

namespace baander::app {

MemberClient::MemberClient(std::shared_ptr<client::MemberLiveSession> session, client::Storage &storage, client::Log &log,
                           const std::function<void(client::Registry &names)> &addNames, QObject *parent)
    : ClientNames(parent)
    , session_(std::move(session))
    , account_(session_->api(), session_->member())
{
    client::addServerNames(registry_, core::appLoop(), account_, session_->updates(), storage, log);
    addNames(registry_);
    session_->setListening(true);
    types_ = registry_.watch("library.mediaTypes", {.parameters = client::Json::object({{"filled", true}}), .commands = commands_},
                             [this](const client::NamedOutcome &types) { takeTypes(types); });
}

MemberClient::~MemberClient()
{
    end();
    // The names use the session and the account, which go before them.
    registry_ = {};
}

void MemberClient::end()
{
    if (std::exchange(ended_, true)) return;
    emit ending();
    types_.disconnect();
    session_->setListening(false);
}

void MemberClient::takeTypes(const client::NamedOutcome &types)
{
    if (!types || !types->value["value"]["filled"].isArray()) return;
    QStringList kinds = core::listToQt(client::textsOf(types->value["value"]["filled"]));
    // The stations come from the internet, so there are some without a library too.
    kinds.append(QStringLiteral("radio"));
    if (mediaKinds_ == QVariant(kinds)) return;
    mediaKinds_ = kinds;
    emit mediaKindsChanged();
}

} // namespace baander::app
