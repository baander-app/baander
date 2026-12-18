#pragma once

#include "core/key_store.h"

#include <QString>

namespace baander::core {

/** A home screen's worth of sequential DPoP signatures, and the budget they must finish within. */
inline constexpr int kTpmProbeProofs = 40;
inline constexpr int kTpmProbeBudgetMs = 500;

enum class TpmProbeState {
    Missing,
    Unopenable,
    TooSlow,
    Ready,
};

struct TpmProbeResult {
    TpmProbeState state = TpmProbeState::Missing;
    int proofs = kTpmProbeProofs;
    double elapsedMs = 0.0;
    QString detail;

    bool usable() const { return state == TpmProbeState::Ready; }
    bool isError() const { return state == TpmProbeState::Unopenable; }

    static TpmProbeResult missing(QString detail = {});
    static TpmProbeResult unopenable(QString detail);
    static TpmProbeResult tooSlow(double elapsedMs, int proofs = kTpmProbeProofs);
    static TpmProbeResult ready(double elapsedMs, int proofs = kTpmProbeProofs);
};

QString tpmProbeStateName(TpmProbeState state);

/**
 * TPM 2.0 key store backed by tpm2-tss when the build found it. Keys are created under a
 * storage primary and made persistent; the private key never leaves the TPM. A handle file
 * under the data directory records which persistent object belongs to a member.
 */
class TpmKeyStore : public KeyStore
{
public:
    explicit TpmKeyStore(QString directory = {});

    KeyBackend backend() const override;
    std::shared_ptr<DpopKey> create(const QString &keyId, QString *error = nullptr) override;
    std::shared_ptr<DpopKey> load(const QString &keyId, QString *error = nullptr) override;
    bool remove(const QString &keyId, QString *error = nullptr) override;
    bool contains(const QString &keyId) const override;

    QString directory() const;
    QString handleFilePath(const QString &keyId) const;

    static bool compiledWithTpm();
    static TpmProbeResult probeSigning(int proofs = kTpmProbeProofs, double budgetMs = kTpmProbeBudgetMs);

private:
    QString directory_;
};

} // namespace baander::core
