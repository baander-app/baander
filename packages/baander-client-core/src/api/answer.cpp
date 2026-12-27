#include "baander/client/api/answer.h"

namespace baander::client {

const Json &ApiAnswer::json() const
{
    if (!json_) json_ = Json::parse(body).value_or(Json());
    return *json_;
}

bool ApiAnswer::isFromBaander() const
{
    return status == 204 || !json()["data"].isNull() || !json()["error"]["message"].string().empty();
}

} // namespace baander::client
