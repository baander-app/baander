CC ?= cc
CXX ?= c++
PKG_CONFIG ?= pkg-config
CFLAGS ?= -O2
CXXFLAGS ?= -O2
CPPFLAGS += $(shell $(PKG_CONFIG) --cflags dvdread libbluray)
LDLIBS += $(shell $(PKG_CONFIG) --libs dvdread libbluray)
MENU_CPPFLAGS = $(shell $(PKG_CONFIG) --cflags dvdnav dvdread libbluray zlib)
MENU_LDLIBS = $(shell $(PKG_CONFIG) --libs dvdnav dvdread libbluray zlib) -pthread
COMIC_CPPFLAGS = $(shell $(PKG_CONFIG) --cflags libarchive)
COMIC_LDLIBS = $(shell $(PKG_CONFIG) --libs libarchive)
MENU_SOURCES = src/menu.cpp src/bluray_menu.cpp
MENU_HEADERS = src/confinement.h src/command_confinement.h src/dvd_chain.h src/overlay.h src/spu.h src/protocol.h src/menu_protocol.h src/bluray_menu.h \
	src/bluray_overlay.h src/bluray_confinement.h src/bluray_read_budget.h
# Playlists at least this long, outside menu titles, hand off to title playback.
BLURAY_TITLE_SECONDS ?= 60
# The synthetic menu loops run 10.01 s and their titles 12.01 s.
FIXTURE_TITLE_SECONDS = 11
# The compiled-in Java home is the worker image's. BLURAY_JAVA_HOME names
# another runtime linked the same way, for a BD-J check outside that image.
ifdef BLURAY_JAVA_HOME
MENU_CPPFLAGS += -DBAANDER_BLURAY_JAVA_HOME='"$(BLURAY_JAVA_HOME)"'
endif

# Debian's hardening set, on every compile and link line, so a caller's CFLAGS and
# CXXFLAGS replace only the optimisation level. FORTIFY is undefined first because
# -Werror turns a compiler's predefined level into a redefinition error. GCC
# rejects -fcf-protection outside x86, so AArch64 gets its branch protection.
MACHINE := $(shell $(CC) -dumpmachine)
HARDENING_CFLAGS = -U_FORTIFY_SOURCE -D_FORTIFY_SOURCE=3 -fstack-protector-strong -fstack-clash-protection \
	$(if $(filter x86_64-%,$(MACHINE)),-fcf-protection,$(if $(filter aarch64-%,$(MACHINE)),-mbranch-protection=standard))
HARDENING_CXXFLAGS = $(HARDENING_CFLAGS) -D_GLIBCXX_ASSERTIONS
HARDENING_LDFLAGS = -Wl,-z,relro,-z,now

ifndef OUTPUT
$(error Set OUTPUT to a binary path in caller-owned scratch)
endif
MENU_OUTPUT ?= $(dir $(OUTPUT))baander-disc-menu
COMIC_OUTPUT ?= $(dir $(OUTPUT))baander-comic

.PHONY: all check bluray-fixture-check
all: $(OUTPUT) $(MENU_OUTPUT) $(COMIC_OUTPUT)

$(OUTPUT): src/probe.c src/confinement.h src/dvd_chain.h
	mkdir -p "$(dir $(OUTPUT))"
	$(CC) $(CPPFLAGS) $(CFLAGS) $(HARDENING_CFLAGS) -std=c11 -Wall -Wextra -Werror $< -o "$@" \
		$(LDFLAGS) $(HARDENING_LDFLAGS) $(LDLIBS)

$(MENU_OUTPUT): $(MENU_SOURCES) $(MENU_HEADERS)
	mkdir -p "$(dir $(MENU_OUTPUT))"
	$(CXX) $(MENU_CPPFLAGS) -DBAANDER_BLURAY_TITLE_SECONDS=$(BLURAY_TITLE_SECONDS) $(CXXFLAGS) $(HARDENING_CXXFLAGS) \
		-std=c++26 -Wall -Wextra -Werror $(MENU_SOURCES) -o "$@" $(LDFLAGS) $(HARDENING_LDFLAGS) $(MENU_LDLIBS)

$(COMIC_OUTPUT): src/comic.c
	mkdir -p "$(dir $(COMIC_OUTPUT))"
	$(CC) $(COMIC_CPPFLAGS) $(CFLAGS) $(HARDENING_CFLAGS) -std=gnu11 -Wall -Wextra -Werror $< -o "$@" \
		$(LDFLAGS) $(HARDENING_LDFLAGS) $(COMIC_LDLIBS)

# BLURAY_FIXTURES names a directory with the generated hdmv, popup, bdj and
# bdj-probe fixtures; without it the check runs only the self-contained checks.
check: all $(if $(BLURAY_FIXTURES),bluray-fixture-check)
	bash tests/hardening_check.sh "$(OUTPUT)" "$(MENU_OUTPUT)" "$(COMIC_OUTPUT)"
	$(CC) $(COMIC_CPPFLAGS) $(CFLAGS) $(HARDENING_CFLAGS) -std=gnu11 -Wall -Wextra -Werror tests/comic_test.c \
		-o "$(COMIC_OUTPUT)-test" $(LDFLAGS) $(HARDENING_LDFLAGS) $(COMIC_LDLIBS)
	"$(COMIC_OUTPUT)-test" "$(COMIC_OUTPUT)"
	$(CC) $(CPPFLAGS) $(CFLAGS) $(HARDENING_CFLAGS) -std=c11 -Wall -Wextra -Werror tests/probe_test.c \
		-o "$(OUTPUT)-test" $(LDFLAGS) $(HARDENING_LDFLAGS) $(LDLIBS)
	"$(OUTPUT)-test"
	$(CC) $(CFLAGS) $(HARDENING_CFLAGS) -std=c11 -Wall -Wextra -Werror -pthread tests/confinement_test.c \
		-o "$(OUTPUT)-confinement-test" $(LDFLAGS) $(HARDENING_LDFLAGS)
	"$(OUTPUT)-confinement-test"
	$(CC) $(CFLAGS) $(HARDENING_CFLAGS) -std=c11 -Wall -Wextra -Werror tests/command_confinement_test.c \
		-o "$(MENU_OUTPUT)-command-test" $(LDFLAGS) $(HARDENING_LDFLAGS)
	"$(MENU_OUTPUT)-command-test" "$(MENU_OUTPUT)"
	$(CXX) $(MENU_CPPFLAGS) $(CXXFLAGS) $(HARDENING_CXXFLAGS) -std=c++26 -Wall -Wextra -Werror tests/menu_test.cpp \
		-o "$(MENU_OUTPUT)-test" $(LDFLAGS) $(HARDENING_LDFLAGS) $(MENU_LDLIBS)
	"$(MENU_OUTPUT)-test"
	$(CXX) $(MENU_CPPFLAGS) $(CXXFLAGS) $(HARDENING_CXXFLAGS) -std=c++26 -Wall -Wextra -Werror tests/bluray_menu_test.cpp \
		-o "$(MENU_OUTPUT)-bluray-test" $(LDFLAGS) $(HARDENING_LDFLAGS) $(MENU_LDLIBS)
	"$(MENU_OUTPUT)-bluray-test"

bluray-fixture-check:
	mkdir -p "$(dir $(MENU_OUTPUT))"
	$(CXX) $(MENU_CPPFLAGS) -DBAANDER_BLURAY_TITLE_SECONDS=$(FIXTURE_TITLE_SECONDS) $(CXXFLAGS) $(HARDENING_CXXFLAGS) \
		-std=c++26 -Wall -Wextra -Werror $(MENU_SOURCES) -o "$(MENU_OUTPUT)-fixture" $(LDFLAGS) $(HARDENING_LDFLAGS) \
		$(MENU_LDLIBS)
	python3 tests/bluray_fixture_check.py "$(MENU_OUTPUT)-fixture" "$(BLURAY_FIXTURES)"
