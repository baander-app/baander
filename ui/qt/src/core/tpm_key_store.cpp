#include "core/tpm_key_store.h"

#include "core/base64url.h"
#include "core/secure_file.h"

#include <QCryptographicHash>
#include <QDir>
#include <QElapsedTimer>
#include <QFile>
#include <QFileInfo>
#include <QStandardPaths>
#include <QString>

#ifdef BAANDER_QT_HAVE_TPM2
#include <tss2/tss2_esys.h>
#include <tss2/tss2_tctildr.h>

#include <cstring>
#include <memory>
#endif

namespace baander::core {

namespace {

constexpr const char *kTpmrmDevice = "/dev/tpmrm0";
constexpr const char *kTpmDevice = "/dev/tpm0";

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString tpmDevicePath()
{
    if (QFileInfo::exists(QString::fromLatin1(kTpmrmDevice))) return QString::fromLatin1(kTpmrmDevice);
    if (QFileInfo::exists(QString::fromLatin1(kTpmDevice))) return QString::fromLatin1(kTpmDevice);
    return {};
}

QByteArray keyIdDigest(const QString &keyId)
{
    return QCryptographicHash::hash(keyId.toUtf8(), QCryptographicHash::Sha256).toHex();
}

} // namespace

TpmProbeResult TpmProbeResult::missing(QString detail)
{
    TpmProbeResult result;
    result.state = TpmProbeState::Missing;
    result.detail = std::move(detail);
    return result;
}

TpmProbeResult TpmProbeResult::unopenable(QString detail)
{
    TpmProbeResult result;
    result.state = TpmProbeState::Unopenable;
    result.detail = std::move(detail);
    return result;
}

TpmProbeResult TpmProbeResult::tooSlow(double elapsedMs, int proofs)
{
    TpmProbeResult result;
    result.state = TpmProbeState::TooSlow;
    result.proofs = proofs;
    result.elapsedMs = elapsedMs;
    return result;
}

TpmProbeResult TpmProbeResult::ready(double elapsedMs, int proofs)
{
    TpmProbeResult result;
    result.state = TpmProbeState::Ready;
    result.proofs = proofs;
    result.elapsedMs = elapsedMs;
    return result;
}

QString tpmProbeStateName(TpmProbeState state)
{
    switch (state) {
    case TpmProbeState::Missing:
        return QStringLiteral("missing");
    case TpmProbeState::Unopenable:
        return QStringLiteral("unopenable");
    case TpmProbeState::TooSlow:
        return QStringLiteral("too_slow");
    case TpmProbeState::Ready:
        return QStringLiteral("ready");
    }
    return QStringLiteral("missing");
}

#ifdef BAANDER_QT_HAVE_TPM2

namespace {

QString tss2Error(TSS2_RC rc)
{
    return QStringLiteral("TSS2_RC 0x%1").arg(rc, 8, 16, QLatin1Char('0'));
}

struct EsysConnection {
    ESYS_CONTEXT *ctx = nullptr;
    TSS2_TCTI_CONTEXT *tcti = nullptr;

    void reset()
    {
        if (ctx != nullptr) Esys_Finalize(&ctx);
        if (tcti != nullptr) Tss2_TctiLdr_Finalize(&tcti);
    }

    ~EsysConnection() { reset(); }
};

bool openEsys(EsysConnection &connection, QString *error)
{
    const QString device = tpmDevicePath();
    if (device.isEmpty()) {
        setError(error, QStringLiteral("No TPM device node found."));
        return false;
    }
    const QByteArray tctiSpec = QStringLiteral("device:%1").arg(device).toUtf8();
    TSS2_RC rc = Tss2_TctiLdr_Initialize(tctiSpec.constData(), &connection.tcti);
    if (rc != TSS2_RC_SUCCESS) {
        setError(error, QStringLiteral("Could not open TPM device %1: %2").arg(device, tss2Error(rc)));
        return false;
    }
    rc = Esys_Initialize(&connection.ctx, connection.tcti, nullptr);
    if (rc != TSS2_RC_SUCCESS) {
        setError(error, QStringLiteral("Could not initialize tpm2-tss: %1").arg(tss2Error(rc)));
        return false;
    }
    return true;
}

TPM2B_PUBLIC eccTemplate(TPMA_OBJECT attributes, TPMI_ALG_ECC_SCHEME scheme, TPMI_ALG_SYM_OBJECT symmetric)
{
    TPM2B_PUBLIC keyTemplate{};
    keyTemplate.size = static_cast<UINT16>(sizeof(TPMT_PUBLIC));
    keyTemplate.publicArea.type = TPM2_ALG_ECC;
    keyTemplate.publicArea.nameAlg = TPM2_ALG_SHA256;
    keyTemplate.publicArea.objectAttributes = attributes;
    keyTemplate.publicArea.authPolicy.size = 0;
    keyTemplate.publicArea.parameters.eccDetail.symmetric.algorithm = symmetric;
    if (symmetric == TPM2_ALG_AES) {
        keyTemplate.publicArea.parameters.eccDetail.symmetric.keyBits.aes = 128;
        keyTemplate.publicArea.parameters.eccDetail.symmetric.mode.aes = TPM2_ALG_CFB;
    }
    keyTemplate.publicArea.parameters.eccDetail.scheme.scheme = scheme;
    if (scheme == TPM2_ALG_ECDSA) {
        keyTemplate.publicArea.parameters.eccDetail.scheme.details.ecdsa.hashAlg = TPM2_ALG_SHA256;
    }
    keyTemplate.publicArea.parameters.eccDetail.curveID = TPM2_ECC_NIST_P256;
    keyTemplate.publicArea.parameters.eccDetail.kdf.scheme = TPM2_ALG_NULL;
    keyTemplate.publicArea.unique.ecc.x.size = 0;
    keyTemplate.publicArea.unique.ecc.y.size = 0;
    return keyTemplate;
}

TPM2B_PUBLIC storageParentTemplate()
{
    return eccTemplate(TPMA_OBJECT_USERWITHAUTH | TPMA_OBJECT_RESTRICTED | TPMA_OBJECT_DECRYPT
                           | TPMA_OBJECT_FIXEDTPM | TPMA_OBJECT_FIXEDPARENT | TPMA_OBJECT_SENSITIVEDATAORIGIN,
                       TPM2_ALG_NULL, TPM2_ALG_AES);
}

TPM2B_PUBLIC signingKeyTemplate()
{
    return eccTemplate(TPMA_OBJECT_USERWITHAUTH | TPMA_OBJECT_SIGN_ENCRYPT | TPMA_OBJECT_FIXEDTPM
                           | TPMA_OBJECT_FIXEDPARENT | TPMA_OBJECT_SENSITIVEDATAORIGIN,
                       TPM2_ALG_ECDSA, TPM2_ALG_NULL);
}

void flushTransient(ESYS_CONTEXT *ctx, ESYS_TR &handle)
{
    if (ctx != nullptr && handle != ESYS_TR_NONE) {
        Esys_FlushContext(ctx, handle);
        handle = ESYS_TR_NONE;
    }
}

bool createPrimary(EsysConnection &connection, const TPM2B_PUBLIC &keyTemplate, ESYS_TR &handle, QString *error)
{
    TPM2B_SENSITIVE_CREATE sensitive{};
    sensitive.size = static_cast<UINT16>(sizeof(TPMS_SENSITIVE_CREATE));
    TPM2B_DATA outsideInfo{};
    outsideInfo.size = 0;
    TPML_PCR_SELECTION creationPcr{};
    creationPcr.count = 0;
    TPM2B_PUBLIC *outPublic = nullptr;
    TPM2B_CREATION_DATA *creationData = nullptr;
    TPM2B_DIGEST *creationHash = nullptr;
    TPMT_TK_CREATION *creationTicket = nullptr;
    ESYS_TR created = ESYS_TR_NONE;

    const TSS2_RC rc = Esys_CreatePrimary(connection.ctx, ESYS_TR_RH_OWNER, ESYS_TR_PASSWORD, ESYS_TR_NONE,
                                          ESYS_TR_NONE, &sensitive, &keyTemplate, &outsideInfo, &creationPcr,
                                          &created, &outPublic, &creationData, &creationHash, &creationTicket);
    if (outPublic != nullptr) Esys_Free(outPublic);
    if (creationData != nullptr) Esys_Free(creationData);
    if (creationHash != nullptr) Esys_Free(creationHash);
    if (creationTicket != nullptr) Esys_Free(creationTicket);
    if (rc != TSS2_RC_SUCCESS) {
        setError(error, QStringLiteral("Could not create a TPM primary key: %1").arg(tss2Error(rc)));
        return false;
    }
    handle = created;
    return true;
}

QByteArray paddedCoordinate(const BYTE *buffer, UINT16 size, bool *ok)
{
    if (size == 0 || size > 32) {
        *ok = false;
        return {};
    }
    QByteArray out(32, '\0');
    std::memcpy(out.data() + (32 - size), buffer, size);
    *ok = true;
    return out;
}

bool readPublicCoordinate(ESYS_CONTEXT *ctx, ESYS_TR handle, QByteArray &x, QByteArray &y, QString *error)
{
    TPM2B_PUBLIC *outPublic = nullptr;
    TPM2B_NAME *name = nullptr;
    TPM2B_NAME *qualifiedName = nullptr;
    const TSS2_RC rc = Esys_ReadPublic(ctx, handle, ESYS_TR_NONE, ESYS_TR_NONE, ESYS_TR_NONE, &outPublic,
                                       &name, &qualifiedName);
    if (rc != TSS2_RC_SUCCESS || outPublic == nullptr) {
        if (outPublic != nullptr) Esys_Free(outPublic);
        if (name != nullptr) Esys_Free(name);
        if (qualifiedName != nullptr) Esys_Free(qualifiedName);
        setError(error, QStringLiteral("Could not read the TPM public key: %1").arg(tss2Error(rc)));
        return false;
    }
    if (outPublic->publicArea.type != TPM2_ALG_ECC) {
        Esys_Free(outPublic);
        if (name != nullptr) Esys_Free(name);
        if (qualifiedName != nullptr) Esys_Free(qualifiedName);
        setError(error, QStringLiteral("The TPM key is not an ECC key."));
        return false;
    }
    bool okX = false;
    bool okY = false;
    x = paddedCoordinate(outPublic->publicArea.unique.ecc.x.buffer, outPublic->publicArea.unique.ecc.x.size, &okX);
    y = paddedCoordinate(outPublic->publicArea.unique.ecc.y.buffer, outPublic->publicArea.unique.ecc.y.size, &okY);
    Esys_Free(outPublic);
    if (name != nullptr) Esys_Free(name);
    if (qualifiedName != nullptr) Esys_Free(qualifiedName);
    if (!okX || !okY) {
        setError(error, QStringLiteral("The TPM ECC public key is not a P-256 point."));
        return false;
    }
    return true;
}

bool signWithTpm(ESYS_CONTEXT *ctx, ESYS_TR keyHandle, QByteArrayView input, QByteArray &raw, QString *error)
{
    const QByteArray digest = QCryptographicHash::hash(input, QCryptographicHash::Sha256);
    if (digest.size() > static_cast<qsizetype>(sizeof(TPM2B_DIGEST::buffer))) {
        setError(error, QStringLiteral("Digest is too large for the TPM."));
        return false;
    }
    TPM2B_DIGEST tpmDigest{};
    tpmDigest.size = static_cast<UINT16>(digest.size());
    std::memcpy(tpmDigest.buffer, digest.constData(), static_cast<size_t>(digest.size()));

    TPMT_SIG_SCHEME scheme{};
    scheme.scheme = TPM2_ALG_ECDSA;
    scheme.details.ecdsa.hashAlg = TPM2_ALG_SHA256;

    TPMT_TK_HASHCHECK validation{};
    validation.tag = TPM2_ST_HASHCHECK;
    validation.hierarchy = TPM2_RH_NULL;
    validation.digest.size = 0;

    TPMT_SIGNATURE *signature = nullptr;
    const TSS2_RC rc = Esys_Sign(ctx, keyHandle, ESYS_TR_PASSWORD, ESYS_TR_NONE, ESYS_TR_NONE, &tpmDigest,
                                 &scheme, &validation, &signature);
    if (rc != TSS2_RC_SUCCESS || signature == nullptr) {
        if (signature != nullptr) Esys_Free(signature);
        setError(error, QStringLiteral("TPM signing failed: %1").arg(tss2Error(rc)));
        return false;
    }
    if (signature->sigAlg != TPM2_ALG_ECDSA) {
        Esys_Free(signature);
        setError(error, QStringLiteral("The TPM returned a signature with an unexpected algorithm."));
        return false;
    }
    const TPM2B_ECC_PARAMETER &r = signature->signature.ecdsa.signatureR;
    const TPM2B_ECC_PARAMETER &s = signature->signature.ecdsa.signatureS;
    if (r.size == 0 || s.size == 0 || r.size > 32 || s.size > 32) {
        Esys_Free(signature);
        setError(error, QStringLiteral("The TPM returned an ECDSA signature that is not a P-256 pair."));
        return false;
    }
    raw = QByteArray(64, '\0');
    std::memcpy(raw.data() + (32 - r.size), r.buffer, r.size);
    std::memcpy(raw.data() + 64 - s.size, s.buffer, s.size);
    Esys_Free(signature);
    return true;
}

class TpmDpopKey final : public DpopKey
{
public:
    TpmDpopKey(std::unique_ptr<EsysConnection> connection, ESYS_TR handle, QByteArray x, QByteArray y)
        : connection_(std::move(connection))
        , handle_(handle)
        , x_(std::move(x))
        , y_(std::move(y))
    {
    }

    ~TpmDpopKey() override = default;

    KeyBackend backend() const override { return KeyBackend::Tpm; }
    QString algorithm() const override { return QStringLiteral("ES256"); }

    QJsonObject publicJwk() const override
    {
        return QJsonObject{
            {QStringLiteral("kty"), QStringLiteral("EC")},
            {QStringLiteral("crv"), QStringLiteral("P-256")},
            {QStringLiteral("x"), base64UrlEncode(x_)},
            {QStringLiteral("y"), base64UrlEncode(y_)},
        };
    }

    QByteArray sign(QByteArrayView signingInput, QString *error) override
    {
        if (!connection_ || connection_->ctx == nullptr || handle_ == ESYS_TR_NONE) {
            setError(error, QStringLiteral("The TPM key is not loaded."));
            return {};
        }
        QByteArray signature;
        if (!signWithTpm(connection_->ctx, handle_, signingInput, signature, error)) return {};
        return signature;
    }

private:
    std::unique_ptr<EsysConnection> connection_;
    ESYS_TR handle_ = ESYS_TR_NONE;
    QByteArray x_;
    QByteArray y_;
};

} // namespace

std::shared_ptr<DpopKey> TpmKeyStore::create(const QString &keyId, QString *error)
{
    if (keyId.isEmpty()) {
        setError(error, QStringLiteral("A key id is required."));
        return nullptr;
    }
    const QString handlePath = handleFilePath(keyId);
    if (QFile::exists(handlePath)) {
        setError(error, QStringLiteral("A TPM key for this id already exists."));
        return nullptr;
    }

    EsysConnection connection;
    if (!openEsys(connection, error)) return nullptr;

    ESYS_TR parent = ESYS_TR_NONE;
    if (!createPrimary(connection, storageParentTemplate(), parent, error)) return nullptr;

    const TPM2B_PUBLIC childTemplate = signingKeyTemplate();
    TPM2B_SENSITIVE_CREATE sensitive{};
    sensitive.size = static_cast<UINT16>(sizeof(TPMS_SENSITIVE_CREATE));
    TPM2B_DATA outsideInfo{};
    outsideInfo.size = 0;
    TPML_PCR_SELECTION creationPcr{};
    creationPcr.count = 0;
    TPM2B_PRIVATE *outPrivate = nullptr;
    TPM2B_PUBLIC *outPublic = nullptr;
    TPM2B_CREATION_DATA *creationData = nullptr;
    TPM2B_DIGEST *creationHash = nullptr;
    TPMT_TK_CREATION *creationTicket = nullptr;
    TSS2_RC rc = Esys_Create(connection.ctx, parent, ESYS_TR_PASSWORD, ESYS_TR_NONE, ESYS_TR_NONE,
                             &sensitive, &childTemplate, &outsideInfo, &creationPcr, &outPrivate,
                             &outPublic, &creationData, &creationHash, &creationTicket);
    if (creationData != nullptr) Esys_Free(creationData);
    if (creationHash != nullptr) Esys_Free(creationHash);
    if (creationTicket != nullptr) Esys_Free(creationTicket);
    if (rc != TSS2_RC_SUCCESS || outPrivate == nullptr || outPublic == nullptr) {
        if (outPrivate != nullptr) Esys_Free(outPrivate);
        if (outPublic != nullptr) Esys_Free(outPublic);
        flushTransient(connection.ctx, parent);
        setError(error, QStringLiteral("Could not create the TPM signing key: %1").arg(tss2Error(rc)));
        return nullptr;
    }

    ESYS_TR transient = ESYS_TR_NONE;
    rc = Esys_Load(connection.ctx, parent, ESYS_TR_PASSWORD, ESYS_TR_NONE, ESYS_TR_NONE, outPrivate,
                   outPublic, &transient);
    Esys_Free(outPrivate);
    Esys_Free(outPublic);
    if (rc != TSS2_RC_SUCCESS) {
        flushTransient(connection.ctx, parent);
        setError(error, QStringLiteral("Could not load the TPM signing key: %1").arg(tss2Error(rc)));
        return nullptr;
    }

    // A persistent handle range derived from the key id spreads a few members across the range.
    const QByteArray digest = keyIdDigest(keyId);
    const quint32 start = (static_cast<quint32>(digest.at(0)) << 8 | static_cast<quint32>(digest.at(1))) & 0x0FFF;
    constexpr quint32 kHandleBase = 0x81010000;
    constexpr quint32 kHandleRange = 0x1000;
    bool persisted = false;
    TPM2_HANDLE chosenHandle = 0;
    QString lastError;
    for (quint32 attempt = 0; attempt < kHandleRange; ++attempt) {
        const TPM2_HANDLE candidate = kHandleBase + ((start + attempt) % kHandleRange);
        ESYS_TR persistent = ESYS_TR_NONE;
        rc = Esys_EvictControl(connection.ctx, ESYS_TR_RH_OWNER, transient, ESYS_TR_PASSWORD, ESYS_TR_NONE,
                               ESYS_TR_NONE, candidate, &persistent);
        if (rc == TSS2_RC_SUCCESS) {
            persisted = true;
            chosenHandle = candidate;
            break;
        }
        if (rc == TPM2_RC_NV_DEFINED) continue;
        lastError = tss2Error(rc);
        break;
    }
    flushTransient(connection.ctx, transient);
    flushTransient(connection.ctx, parent);
    if (!persisted) {
        setError(error, QStringLiteral("Could not persist the TPM signing key: %1").arg(lastError));
        return nullptr;
    }

    const QByteArray handleText = QByteArray::number(chosenHandle, 16);
    if (!writePrivateFile(handlePath, handleText, false, error)) {
        // Roll back the persistent object so a failed write leaves no orphan behind.
        ESYS_TR created = ESYS_TR_NONE;
        if (Esys_TR_FromTPMPublic(connection.ctx, chosenHandle, ESYS_TR_NONE, ESYS_TR_NONE, ESYS_TR_NONE,
                                  &created) == TSS2_RC_SUCCESS) {
            ESYS_TR ignored = ESYS_TR_NONE;
            Esys_EvictControl(connection.ctx, ESYS_TR_RH_OWNER, created, ESYS_TR_PASSWORD, ESYS_TR_NONE,
                              ESYS_TR_NONE, chosenHandle, &ignored);
        }
        return nullptr;
    }
    connection.reset();
    return load(keyId, error);
}

std::shared_ptr<DpopKey> TpmKeyStore::load(const QString &keyId, QString *error)
{
    const auto contents = readPrivateFile(handleFilePath(keyId), error);
    if (!contents) return nullptr;
    bool ok = false;
    const QString text = QString::fromLatin1(contents->trimmed());
    const uint handleNumber = text.toUInt(&ok, 16);
    if (!ok || handleNumber < 0x81000000u || handleNumber > 0x81FFFFFFu) {
        setError(error, QStringLiteral("The TPM key handle file is malformed."));
        return nullptr;
    }

    auto connection = std::make_unique<EsysConnection>();
    if (!openEsys(*connection, error)) return nullptr;
    ESYS_TR objectHandle = ESYS_TR_NONE;
    const TSS2_RC rc = Esys_TR_FromTPMPublic(connection->ctx, static_cast<TPM2_HANDLE>(handleNumber),
                                             ESYS_TR_NONE, ESYS_TR_NONE, ESYS_TR_NONE, &objectHandle);
    if (rc != TSS2_RC_SUCCESS) {
        setError(error, QStringLiteral("Could not open the persistent TPM key 0x%1: %2")
                            .arg(handleNumber, 0, 16)
                            .arg(tss2Error(rc)));
        return nullptr;
    }
    QByteArray x;
    QByteArray y;
    if (!readPublicCoordinate(connection->ctx, objectHandle, x, y, error)) {
        return nullptr;
    }
    return std::make_shared<TpmDpopKey>(std::move(connection), objectHandle, std::move(x), std::move(y));
}

bool TpmKeyStore::remove(const QString &keyId, QString *error)
{
    const QString handlePath = handleFilePath(keyId);
    if (!QFile::exists(handlePath)) return true;
    const auto contents = readPrivateFile(handlePath, error);
    if (!contents) return false;
    bool ok = false;
    const uint handleNumber = QString::fromLatin1(contents->trimmed()).toUInt(&ok, 16);
    if (!ok || handleNumber < 0x81000000u || handleNumber > 0x81FFFFFFu) {
        setError(error, QStringLiteral("The TPM key handle file is malformed."));
        return false;
    }

    EsysConnection connection;
    if (!openEsys(connection, error)) return false;
    ESYS_TR objectHandle = ESYS_TR_NONE;
    TSS2_RC rc = Esys_TR_FromTPMPublic(connection.ctx, static_cast<TPM2_HANDLE>(handleNumber), ESYS_TR_NONE,
                                       ESYS_TR_NONE, ESYS_TR_NONE, &objectHandle);
    if (rc != TSS2_RC_SUCCESS) {
        setError(error, QStringLiteral("Could not open the persistent TPM key 0x%1: %2")
                            .arg(handleNumber, 0, 16)
                            .arg(tss2Error(rc)));
        return false;
    }
    ESYS_TR ignored = ESYS_TR_NONE;
    rc = Esys_EvictControl(connection.ctx, ESYS_TR_RH_OWNER, objectHandle, ESYS_TR_PASSWORD, ESYS_TR_NONE,
                           ESYS_TR_NONE, static_cast<TPM2_HANDLE>(handleNumber), &ignored);
    if (rc != TSS2_RC_SUCCESS) {
        setError(error, QStringLiteral("Could not evict the TPM key 0x%1: %2")
                            .arg(handleNumber, 0, 16)
                            .arg(tss2Error(rc)));
        return false;
    }
    if (!QFile::remove(handlePath)) {
        setError(error, QStringLiteral("Could not remove the TPM key handle file %1.").arg(handlePath));
        return false;
    }
    return true;
}

bool TpmKeyStore::contains(const QString &keyId) const
{
    return QFile::exists(handleFilePath(keyId));
}

TpmProbeResult TpmKeyStore::probeSigning(int proofs, double budgetMs)
{
    if (tpmDevicePath().isEmpty()) return TpmProbeResult::missing(QStringLiteral("No TPM device node found."));
    EsysConnection connection;
    QString error;
    if (!openEsys(connection, &error)) return TpmProbeResult::unopenable(error);

    ESYS_TR primary = ESYS_TR_NONE;
    if (!createPrimary(connection, signingKeyTemplate(), primary, &error)) {
        return TpmProbeResult::unopenable(error);
    }

    QElapsedTimer timer;
    timer.start();
    for (int i = 0; i < proofs; ++i) {
        QByteArray signature;
        const QByteArray input = QByteArrayLiteral("baander-tpm-probe-") + QByteArray::number(i);
        if (!signWithTpm(connection.ctx, primary, input, signature, &error)) {
            flushTransient(connection.ctx, primary);
            return TpmProbeResult::unopenable(error);
        }
    }
    const double elapsedMs = static_cast<double>(timer.nsecsElapsed()) / 1000000.0;
    flushTransient(connection.ctx, primary);
    if (elapsedMs > budgetMs) return TpmProbeResult::tooSlow(elapsedMs, proofs);
    return TpmProbeResult::ready(elapsedMs, proofs);
}

#else // !BAANDER_QT_HAVE_TPM2

std::shared_ptr<DpopKey> TpmKeyStore::create(const QString &, QString *error)
{
    setError(error, QStringLiteral("TPM 2.0 support is not built in (tpm2-tss was not found)."));
    return nullptr;
}

std::shared_ptr<DpopKey> TpmKeyStore::load(const QString &, QString *error)
{
    setError(error, QStringLiteral("TPM 2.0 support is not built in (tpm2-tss was not found)."));
    return nullptr;
}

bool TpmKeyStore::remove(const QString &keyId, QString *error)
{
    const QString handlePath = handleFilePath(keyId);
    if (!QFile::exists(handlePath)) return true;
    setError(error, QStringLiteral("TPM 2.0 support is not built in (tpm2-tss was not found)."));
    return false;
}

bool TpmKeyStore::contains(const QString &keyId) const
{
    return QFile::exists(handleFilePath(keyId));
}

TpmProbeResult TpmKeyStore::probeSigning(int, double)
{
    if (tpmDevicePath().isEmpty()) return TpmProbeResult::missing(QStringLiteral("No TPM device node found."));
    return TpmProbeResult::unopenable(
        QStringLiteral("A TPM device exists, but this build has no tpm2-tss support."));
}

#endif // BAANDER_QT_HAVE_TPM2

TpmKeyStore::TpmKeyStore(QString directory)
    : directory_(directory.isEmpty()
                     ? QStandardPaths::writableLocation(QStandardPaths::AppDataLocation) + QStringLiteral("/tpm-keys")
                     : std::move(directory))
{
}

KeyBackend TpmKeyStore::backend() const
{
    return KeyBackend::Tpm;
}

QString TpmKeyStore::directory() const
{
    return directory_;
}

QString TpmKeyStore::handleFilePath(const QString &keyId) const
{
    return QDir(directory_).filePath(QString::fromLatin1(keyIdDigest(keyId)) + QStringLiteral(".handle"));
}

bool TpmKeyStore::compiledWithTpm()
{
#ifdef BAANDER_QT_HAVE_TPM2
    return true;
#else
    return false;
#endif
}

} // namespace baander::core
