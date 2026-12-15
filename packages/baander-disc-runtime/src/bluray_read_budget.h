#ifndef BAANDER_DISC_BLURAY_READ_BUDGET_H
#define BAANDER_DISC_BLURAY_READ_BUDGET_H

#include <cstdint>

namespace baander::disc {

/* libbluray reads whole aligned units of 32 transport stream packets. */
inline constexpr int AlignedUnit = 6144;
/* What one navigation may read before it must settle. */
inline constexpr std::uint64_t ReadBudget = 1024ULL * 1024U * 1024U;
/* Reading ahead after a seek until the pop-up's interactive composition arrives. */
inline constexpr std::uint64_t PopUpBytes = 64ULL * 1024U * 1024U;
/* Calls in a row without data or an event after which navigation has nothing left. */
inline constexpr int EmptyReadLimit = 64;

enum class ReadVerdict { Continue, OverBudget, Stop };

/* Charges libbluray read calls against a byte budget. A call that returns data
 * charges its length and one that returns none charges an aligned unit, so a disc
 * program that answers every call with an event and no data, such as a cycle of
 * title jumps, exhausts the budget as reading does; libbluray's own live-lock
 * check misses that cycle because each jump yields an event. More than
 * EmptyReadLimit calls in a row with neither data nor an event stop the
 * navigation. */
class ReadMeter {
public:
    explicit constexpr ReadMeter(std::uint64_t budget) : budget_(budget) {}

    ReadVerdict charge(int length, bool event)
    {
        charged_ += length > 0 ? static_cast<std::uint64_t>(length) : AlignedUnit;
        if (exhausted()) return ReadVerdict::OverBudget;
        emptyReads_ = length > 0 || event ? 0 : emptyReads_ + 1;
        return emptyReads_ > EmptyReadLimit ? ReadVerdict::Stop : ReadVerdict::Continue;
    }

    bool exhausted() const { return charged_ > budget_; }

    std::uint64_t charged() const { return charged_; }

    void reset()
    {
        charged_ = 0;
        emptyReads_ = 0;
    }

private:
    std::uint64_t budget_;
    std::uint64_t charged_ = 0;
    int emptyReads_ = 0;
};

} // namespace baander::disc

#endif
