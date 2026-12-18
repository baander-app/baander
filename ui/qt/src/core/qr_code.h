#pragma once

#include <QString>
#include <QVariantList>
#include <QVector>

namespace baander::core {

/**
 * A QR code rendered as a square matrix of dark (true) and light (false) modules.
 * The matrix includes the requested quiet-zone border.
 */
class QrCode
{
public:
    QrCode() = default;

    static QrCode encodeText(const QString &text, int border = 4, QString *error = nullptr);

    bool isValid() const { return !matrix_.isEmpty(); }
    int size() const { return static_cast<int>(matrix_.size()); }
    const QVector<QVector<bool>> &matrix() const { return matrix_; }
    QVariantList toVariantList() const;

private:
    QVector<QVector<bool>> matrix_;
};

} // namespace baander::core
