#ifndef BAANDER_DISC_BLURAY_MENU_H
#define BAANDER_DISC_BLURAY_MENU_H

namespace baander::disc {

/* Runs the authored HDMV or BD-J navigation of one Blu-ray backup:
 * "bluray ABSOLUTE_LIBRARY_ROOT RELATIVE_BACKUP ABSOLUTE_SCRATCH". */
int runBlurayMenu(int argc, char **argv);

} // namespace baander::disc

#endif
