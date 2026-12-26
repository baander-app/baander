#include "argon2id.h"

#include "java.h"

#include <argon2.h>

namespace baander::jni {

namespace {

std::uint8_t *bytesIn(std::string &text)
{
    return reinterpret_cast<std::uint8_t *>(text.data());
}

std::uint32_t sizeOf(const std::string &text)
{
    return static_cast<std::uint32_t>(text.size());
}

/** Fills `to` and returns 0, or returns an error of argon2.h. */
jint hash(JNIEnv *env, jclass, jbyteArray pinBytes, jbyteArray saltBytes, jbyteArray secretBytes, jbyteArray associatedBytes,
          jint memoryKib, jint iterations, jint lanes, jbyteArray to)
{
    std::string pin = text(env, pinBytes);
    std::string salt = text(env, saltBytes);
    std::string secret = text(env, secretBytes);
    std::string associated = text(env, associatedBytes);
    std::string tag(static_cast<std::size_t>(env->GetArrayLength(to)), '\0');
    // The library wipes the working memory without being asked.
    argon2_context context{
        .out = bytesIn(tag),
        .outlen = sizeOf(tag),
        .pwd = bytesIn(pin),
        .pwdlen = sizeOf(pin),
        .salt = bytesIn(salt),
        .saltlen = sizeOf(salt),
        .secret = bytesIn(secret),
        .secretlen = sizeOf(secret),
        .ad = bytesIn(associated),
        .adlen = sizeOf(associated),
        .t_cost = static_cast<std::uint32_t>(iterations),
        .m_cost = static_cast<std::uint32_t>(memoryKib),
        .lanes = static_cast<std::uint32_t>(lanes),
        .threads = 1,
        .version = ARGON2_VERSION_13,
        .allocate_cbk = nullptr,
        .free_cbk = nullptr,
        .flags = ARGON2_FLAG_CLEAR_PASSWORD | ARGON2_FLAG_CLEAR_SECRET,
    };
    const int error = argon2id_ctx(&context);
    env->SetByteArrayRegion(to, 0, static_cast<jsize>(tag.size()), reinterpret_cast<const jbyte *>(tag.data()));
    return error;
}

} // namespace

bool registerArgon2(JNIEnv *env)
{
    // The JDK's header has the texts without const.
    const JNINativeMethod native{const_cast<char *>("hash"), const_cast<char *>("([B[B[B[BIII[B)I"), reinterpret_cast<void *>(hash)};
    const jclass kotlin = env->FindClass("app/baander/client/Argon2");
    return kotlin != nullptr && env->RegisterNatives(kotlin, &native, 1) == JNI_OK;
}

} // namespace baander::jni
