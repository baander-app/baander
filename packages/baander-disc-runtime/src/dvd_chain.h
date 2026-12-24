#ifndef BAANDER_DISC_DVD_CHAIN_H
#define BAANDER_DISC_DVD_CHAIN_H

#include <dvdread/ifo_types.h>

#include <stdint.h>

/* How the cells of a DVD program chain hand on to one another. C and C++ include this. */

/* A cell whose still lasts until the viewer acts. */
#define DVD_STILL_UNTIL_INPUT 255

/*
 * Whether playback still continues with the next cell after a cell's command runs. A command of
 * type 0 only branches within the command list or sets the parental level. A jump or call leaves
 * the title. A link continues only when it links nowhere, to the next cell (LinkNextC), or by cell
 * number to the next cell (LinkCN); any other link loops, skips or leaves.
 */
static inline int dvd_command_continues(const vm_cmd_t *command, unsigned cell)
{
    const uint8_t *bytes = command->bytes;
    unsigned type = bytes[0] >> 5, link = bytes[1] & 0x0fU, target = bytes[7];
    int link_subset_continues = target == 0 || target == 2;
    if (type == 0) {
        return 1;
    }
    if (type == 1 && (bytes[0] & 0x10)) {
        return 0;
    }
    if (type <= 3) {
        return link == 0 || (link == 1 && link_subset_continues) || (link == 7 && target == cell + 1);
    }
    return type <= 6 && link_subset_continues;
}

/*
 * Whether a cell's command can link back to the cell or to one before it in its program chain: to
 * the top of the cell, program or chain or to the previous cell or program by name (LinkTopC,
 * LinkPrevC, LinkTopPG, LinkPrevPG, LinkTopPGC), or to a program (LinkPGN) or cell (LinkCN) by
 * number.
 */
static inline int dvd_command_returns(const vm_cmd_t *command, const pgc_t *pgc, unsigned cell)
{
    const uint8_t *bytes = command->bytes;
    unsigned type = bytes[0] >> 5, link = bytes[1] & 0x0fU, target = bytes[7];
    int link_subset_returns = target == 1 || target == 3 || target == 5 || target == 7 || target == 9;
    if (type == 0 || type > 6 || (type == 1 && (bytes[0] & 0x10))) {
        return 0;
    }
    if (type > 3 || link == 1) {
        return link_subset_returns;
    }
    if (link == 6) {
        unsigned program = target & 0x7fU;
        return program && program <= pgc->nr_of_programs && pgc->program_map
            && pgc->program_map[program - 1] <= cell;
    }
    return link == 7 && target <= cell;
}

/* The command that runs after the cell; NULL without one or when the chain does not hold it. */
static inline const vm_cmd_t *dvd_cell_command(const pgc_t *pgc, unsigned cell)
{
    unsigned index = pgc->cell_playback[cell - 1].cell_cmd_nr;
    const pgc_command_tbl_t *commands = pgc->command_tbl;
    return index && commands && commands->cell_cmds && index <= commands->nr_of_cell
        ? &commands->cell_cmds[index - 1] : NULL;
}

/* Whether playback continues with the next cell after the cell. A command the chain does not hold does not. */
static inline int dvd_cell_continues(const pgc_t *pgc, unsigned cell)
{
    const vm_cmd_t *command = dvd_cell_command(pgc, cell);
    return command ? dvd_command_continues(command, cell) : !pgc->cell_playback[cell - 1].cell_cmd_nr;
}

/*
 * Whether only the disc's own navigation plays the chain as authored: a cell before the last waits
 * for input or hands on to anything but the next cell, or the last cell goes back into the chain.
 * Quizzes, galleries and other titles that ask the viewer to choose are built this way.
 */
static inline int dvd_chain_is_interactive(const pgc_t *pgc)
{
    for (unsigned cell = 1; pgc->cell_playback && cell <= pgc->nr_of_cells; cell++) {
        const vm_cmd_t *command = dvd_cell_command(pgc, cell);
        if (cell < pgc->nr_of_cells
                ? !dvd_cell_continues(pgc, cell)
                    || pgc->cell_playback[cell - 1].still_time == DVD_STILL_UNTIL_INPUT
                : command && dvd_command_returns(command, pgc, cell)) {
            return 1;
        }
    }
    return 0;
}

/* The blocks of the longest stretch of cells that play in a row before a still or a link elsewhere. */
static inline uint64_t dvd_chain_longest_stretch(const pgc_t *pgc)
{
    uint64_t longest = 0, stretch = 0;
    for (unsigned cell = 1; pgc->cell_playback && cell <= pgc->nr_of_cells; cell++) {
        const cell_playback_t *playback = &pgc->cell_playback[cell - 1];
        if (playback->last_sector >= playback->first_sector) {
            stretch += (uint64_t)playback->last_sector - playback->first_sector + 1;
        }
        if (stretch > longest) {
            longest = stretch;
        }
        if (playback->still_time || !dvd_cell_continues(pgc, cell)) {
            stretch = 0;
        }
    }
    return longest;
}

#endif
