#include "baander/client/settings/account.h"

#include "baander/client/base/qr_code.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <utility>

namespace baander::client {

bool isShortText(const std::string &text)
{
    const std::size_t count = characterCount(trimmed(text));
    return count > 0 && count <= 255;
}

std::optional<Failure> confirmationProblem(const Account &account, Json &parameters, const char *withoutPassword)
{
    if (!account.hasPassword) return failure("passkey_confirmation_unavailable", withoutPassword);
    if (parameters["currentPassword"].string().empty()) return failure("password_missing", "Enter your current password.");
    std::string code(trimmed(parameters["totpCode"].string()));
    parameters.remove("totpCode");
    if (!account.totpEnabled) return std::nullopt;
    if (code.empty()) return failure("second_factor_missing", "Enter the authentication code from your authenticator app.");
    parameters.set("totpCode", std::move(code));
    return std::nullopt;
}

std::optional<Failure> newEmailProblem(const Account &account, Json &parameters)
{
    std::string email(trimmed(parameters["email"].string()));
    const auto at = email.find('@');
    if (at == 0 || at == std::string::npos) return failure("email_invalid", "Enter a valid email address.");
    parameters.set("email", std::move(email));
    return confirmationProblem(account, parameters,
                               "Passkey confirmation is not available in the desktop client. Use the web app to change this account's email.");
}

std::optional<Failure> newPasswordProblem(const Account &account, Json &parameters)
{
    const std::string password = parameters["newPassword"].string();
    if (characterCount(password) < 8) return failure("password_length", "Password must be at least 8 characters.");
    if (parameters["repeatedPassword"].string() != password) return failure("password_mismatch", "The new passwords do not match.");
    parameters.remove("repeatedPassword");
    return confirmationProblem(account, parameters,
                               "Passkey confirmation is not available in the desktop client. Use the web app to set a password for this account.");
}

std::optional<Failure> firstCodeProblem(Json &parameters)
{
    std::string code = parameters["code"].string();
    std::erase_if(code, [](unsigned char byte) { return byte == ' ' || byte == '\t'; });
    const bool complete = code.size() == 6 && std::ranges::all_of(code, [](unsigned char byte) { return byte >= '0' && byte <= '9'; });
    if (!complete) return failure("code_incomplete", "Enter the six digits your authenticator app shows.");
    parameters.set("code", std::move(code));
    return std::nullopt;
}

void describeAuthenticatorSetup(Json &setup)
{
    const std::string secret = setup["secret"].string();
    std::string key;
    for (std::size_t at = 0; at < secret.size(); at += 4) {
        if (at > 0) key += ' ';
        key += secret.substr(at, 4);
    }
    setup.set("key", std::move(key));

    Json rows = Json::array();
    // Without a code to scan there is still the key to type.
    for (const std::vector<bool> &row : qrCode(setup["provisioningUri"].string()).value_or(QrCode())) {
        Json modules = Json::array();
        for (const bool dark : row) modules.append(dark);
        rows.append(std::move(modules));
    }
    setup.set("qr", std::move(rows));
}

bool isOnlyWayIn(const Account &account, std::size_t passkeys)
{
    return passkeys == 1 && !account.hasPassword;
}

} // namespace baander::client
