#include "baander/client/media/language.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <vector>

namespace baander::client {

namespace {

/**
 * The languages of ISO 639-1: the two-letter code, the terminology code of ISO 639-2, its bibliographic
 * code where that is another one, and then the withdrawn and macrolanguage codes that DVDs and files
 * still carry for the same language.
 */
constexpr auto kLanguages = std::to_array<std::string_view>({
    "aa aar", "ab abk", "ae ave", "af afr", "ak aka", "am amh", "an arg", "ar ara", "as asm", "av ava",
    "ay aym", "az aze", "ba bak", "be bel", "bg bul", "bi bis", "bm bam", "bn ben", "bo bod tib", "br bre",
    "bs bos", "ca cat", "ce che", "ch cha", "co cos", "cr cre", "cs ces cze", "cu chu", "cv chv", "cy cym wel",
    "da dan", "de deu ger", "dv div", "dz dzo", "ee ewe", "el ell gre", "en eng", "eo epo", "es spa", "et est",
    "eu eus baq", "fa fas per", "ff ful", "fi fin", "fj fij", "fo fao", "fr fra fre", "fy fry", "ga gle",
    "gd gla", "gl glg", "gn grn", "gu guj", "gv glv", "ha hau", "he heb iw", "hi hin", "ho hmo", "hr hrv",
    "ht hat", "hu hun", "hy hye arm", "hz her", "ia ina", "id ind in", "ie ile", "ig ibo", "ii iii", "ik ipk",
    "io ido", "is isl ice", "it ita", "iu iku", "ja jpn", "jv jav", "ka kat geo", "kg kon", "ki kik", "kj kua",
    "kk kaz", "kl kal", "km khm", "kn kan", "ko kor", "kr kau", "ks kas", "ku kur", "kv kom", "kw cor",
    "ky kir", "la lat", "lb ltz", "lg lug", "li lim", "ln lin", "lo lao", "lt lit", "lu lub", "lv lav",
    "mg mlg", "mh mah", "mi mri mao", "mk mkd mac", "ml mal", "mn mon", "mr mar", "ms msa may", "mt mlt",
    "my mya bur", "na nau", "nb nob no nor", "nd nde", "ne nep", "ng ndo", "nl nld dut", "nn nno", "nr nbl",
    "nv nav", "ny nya", "oc oci", "oj oji", "om orm", "or ori", "os oss", "pa pan", "pi pli", "pl pol",
    "ps pus", "pt por", "qu que", "rm roh", "rn run", "ro ron rum mo", "ru rus", "rw kin", "sa san", "sc srd",
    "sd snd", "se sme", "sg sag", "si sin", "sk slk slo", "sl slv", "sm smo", "sn sna", "so som", "sq sqi alb",
    "sr srp sh", "ss ssw", "st sot", "su sun", "sv swe", "sw swa", "ta tam", "te tel", "tg tgk", "th tha",
    "ti tir", "tk tuk", "tl tgl fil", "tn tsn", "to ton", "tr tur", "ts tso", "tt tat", "tw twi", "ty tah",
    "ug uig", "uk ukr", "ur urd", "uz uzb", "ve ven", "vi vie", "vo vol", "wa wln", "wo wol", "xh xho",
    "yi yid ji", "yo yor", "za zha", "zh zho chi", "zu zul",
});

/** Languages that have a code in ISO 639-2 or 639-3 only. */
constexpr auto kThreeLetterLanguages = std::to_array<std::string_view>({
    "agq", "akk", "ann", "arc", "arn", "asa", "ase", "ast", "bal", "ban", "bas", "bax", "bbc", "bem", "bez",
    "bgc", "bgn", "bho", "blo", "blt", "brx", "bss", "bug", "byn", "cch", "ccp", "ceb", "cgg", "chr", "cic",
    "ckb", "cop", "csw", "dav", "dje", "doi", "dsb", "dua", "dyo", "ebu", "egy", "ewo", "frr", "fur", "gaa",
    "gez", "got", "grc", "gsw", "guz", "haw", "hsb", "inh", "jbo", "jgo", "jmc", "kaa", "kab", "kaj", "kam",
    "kcg", "kde", "kea", "ken", "kfo", "kgp", "khq", "kkj", "kln", "kok", "kpe", "ksb", "ksf", "ksh", "kxv",
    "lag", "lez", "lij", "lkt", "lld", "lrc", "luo", "luy", "lzh", "mai", "man", "mas", "mdf", "men", "mer",
    "mfe", "mgh", "mgo", "mni", "moh", "mua", "mus", "myv", "mzn", "naq", "nds", "new", "nmg", "nnh", "non",
    "nqo", "nso", "nus", "nyn", "osa", "pal", "pap", "pau", "pcm", "peo", "phn", "pis", "prg", "quc", "raj",
    "rhg", "rof", "rwk", "sah", "saq", "sat", "saz", "sbp", "scn", "sdh", "seh", "ses", "sga", "shi", "shn",
    "sid", "sma", "smj", "smn", "sms", "ssy", "syr", "szl", "teo", "tig", "tkl", "tok", "tpi", "trv", "trw",
    "tvl", "twq", "tzm", "uga", "vai", "vec", "vun", "wae", "wal", "wbp", "xnr", "xog", "yav", "yrl", "yue",
    "zgh",
});

} // namespace

std::string_view languageOf(std::string_view tag)
{
    const std::string code = lowered(split(trimmed(tag), '-').front());
    if (code.empty()) return {};
    for (const std::string_view language : kLanguages) {
        const std::vector<std::string_view> codes = split(language, ' ');
        if (std::ranges::find(codes, code) != codes.end()) return codes.front();
    }
    const auto found = std::ranges::lower_bound(kThreeLetterLanguages, code);
    return found != kThreeLetterLanguages.end() && *found == code ? *found : std::string_view();
}

} // namespace baander::client
