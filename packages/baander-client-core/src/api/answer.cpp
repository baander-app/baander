#include "baander/client/api/answer.h"

namespace baander::client {

const Json &ApiAnswer::json() const
{
    if (!json_) json_ = Json::parse(body).value_or(Json());
    return *json_;
}

} // namespace baander::client
