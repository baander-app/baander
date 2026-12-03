#ifndef BAANDER_DISC_BLURAY_MENU_H
#define BAANDER_DISC_BLURAY_MENU_H

#include <string>

namespace baander::disc {

/* JAVA_TOOL_OPTIONS for the BD-J JVM that libbluray starts inside the runtime's
 * process. The security-manager allowance restores libbluray's own manager on
 * Java 21, which refuses to set one without it; libbluray parses its own
 * -Xms256M -Xmx256M after these and they win, so the heap option matches them. */
inline std::string javaToolOptions(const std::string &scratchTmp)
{
    return "-XX:-UsePerfData -XX:+UseSerialGC -Xmx256m -XX:ReservedCodeCacheSize=64m "
           "-XX:MaxMetaspaceSize=128m -Djava.security.manager=allow -Djava.io.tmpdir=" + scratchTmp
           + " -Duser.home=" + scratchTmp;
}

/* Runs the authored HDMV or BD-J navigation of one Blu-ray backup:
 * "bluray ABSOLUTE_LIBRARY_ROOT RELATIVE_BACKUP ABSOLUTE_SCRATCH". */
int runBlurayMenu(int argc, char **argv);

} // namespace baander::disc

#endif
