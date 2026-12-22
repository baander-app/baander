#include "baander/client/base/qr_code.h"

#include <qrcodegen/qrcodegen.hpp>

#include <exception>

namespace baander::client {

namespace {

constexpr int kBorder = 4;

} // namespace

std::expected<QrCode, std::string> qrCode(std::string_view text)
{
    try {
        const auto code = qrcodegen::QrCode::encodeText(std::string(text).c_str(), qrcodegen::QrCode::Ecc::MEDIUM);
        const int size = code.getSize() + 2 * kBorder;
        QrCode rows;
        for (int y = 0; y < size; ++y) {
            std::vector<bool> &row = rows.emplace_back();
            // A module outside the code is light.
            for (int x = 0; x < size; ++x) row.push_back(code.getModule(x - kBorder, y - kBorder));
        }
        return rows;
    } catch (const std::exception &error) {
        return std::unexpected(std::string("Could not encode the QR code: ") + error.what());
    }
}

} // namespace baander::client
