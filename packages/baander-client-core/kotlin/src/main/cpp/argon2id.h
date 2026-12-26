#pragma once

#include <jni.h>

namespace baander::jni {

/** Gives the functions of `Argon2` in Argon2.kt to Java. False with an exception pending. */
bool registerArgon2(JNIEnv *env);

} // namespace baander::jni
