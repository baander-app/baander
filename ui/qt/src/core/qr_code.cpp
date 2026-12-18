#include "core/qr_code.h"

#include "core/qrcodegen/qrcodegen.hpp"

#include <QByteArray>

#include <exception>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

} // namespace

QrCode QrCode::encodeText(const QString &text, int border, QString *error)
{
    if (border < 0) {
        setError(error, QStringLiteral("The QR quiet-zone border cannot be negative."));
        return {};
    }

    QrCode result;
    try {
        const QByteArray utf8 = text.toUtf8();
        const qrcodegen::QrCode code = qrcodegen::QrCode::encodeText(utf8.constData(), qrcodegen::QrCode::Ecc::MEDIUM);
        const int moduleCount = code.getSize();
        const int total = moduleCount + 2 * border;
        result.matrix_.resize(total);
        for (int row = 0; row < total; ++row) {
            result.matrix_[row].fill(false, total);
        }
        for (int y = 0; y < moduleCount; ++y) {
            for (int x = 0; x < moduleCount; ++x) {
                result.matrix_[y + border][x + border] = code.getModule(x, y);
            }
        }
    } catch (const std::exception &exception) {
        setError(error, QStringLiteral("Could not encode the QR code: %1").arg(QString::fromUtf8(exception.what())));
        return {};
    }
    return result;
}

QVariantList QrCode::toVariantList() const
{
    QVariantList rows;
    rows.reserve(matrix_.size());
    for (const QVector<bool> &row : matrix_) {
        QVariantList cells;
        cells.reserve(row.size());
        for (bool dark : row) cells.append(dark);
        rows.append(QVariant(cells));
    }
    return rows;
}

} // namespace baander::core
