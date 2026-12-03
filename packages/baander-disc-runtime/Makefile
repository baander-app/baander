CC ?= cc
CXX ?= c++
PKG_CONFIG ?= pkg-config
CFLAGS ?= -O2
CXXFLAGS ?= -O2
CPPFLAGS += $(shell $(PKG_CONFIG) --cflags dvdread libbluray)
LDLIBS += $(shell $(PKG_CONFIG) --libs dvdread libbluray)
MENU_CPPFLAGS = $(shell $(PKG_CONFIG) --cflags dvdnav libbluray zlib)
MENU_LDLIBS = $(shell $(PKG_CONFIG) --libs dvdnav libbluray zlib) -pthread
MENU_SOURCES = src/menu.cpp src/bluray_menu.cpp
MENU_HEADERS = src/confinement.h src/command_confinement.h src/overlay.h src/spu.h src/protocol.h src/menu_protocol.h src/bluray_menu.h \
	src/bluray_overlay.h src/bluray_confinement.h
# Playlists at least this long, outside menu titles, hand off to title playback.
BLURAY_TITLE_SECONDS ?= 60
# The synthetic menu loops run 10.01 s and their titles 12.01 s.
FIXTURE_TITLE_SECONDS = 11
# The compiled-in Java home is the worker image's. BLURAY_JAVA_HOME names
# another runtime linked the same way, for a BD-J check outside that image.
ifdef BLURAY_JAVA_HOME
MENU_CPPFLAGS += -DBAANDER_BLURAY_JAVA_HOME='"$(BLURAY_JAVA_HOME)"'
endif

ifndef OUTPUT
$(error Set OUTPUT to a binary path in caller-owned scratch)
endif
MENU_OUTPUT ?= $(dir $(OUTPUT))baander-disc-menu

.PHONY: all check bluray-fixture-check
all: $(OUTPUT) $(MENU_OUTPUT)

$(OUTPUT): src/probe.c src/confinement.h
	mkdir -p "$(dir $(OUTPUT))"
	$(CC) $(CPPFLAGS) $(CFLAGS) -std=c11 -Wall -Wextra -Werror $< -o "$@" $(LDFLAGS) $(LDLIBS)

$(MENU_OUTPUT): $(MENU_SOURCES) $(MENU_HEADERS)
	mkdir -p "$(dir $(MENU_OUTPUT))"
	$(CXX) $(MENU_CPPFLAGS) -DBAANDER_BLURAY_TITLE_SECONDS=$(BLURAY_TITLE_SECONDS) $(CXXFLAGS) -std=c++20 \
		-Wall -Wextra -Werror $(MENU_SOURCES) -o "$@" $(LDFLAGS) $(MENU_LDLIBS)

# BLURAY_FIXTURES names a directory with the generated hdmv, popup, bdj and
# bdj-probe fixtures; without it the check runs only the self-contained checks.
check: all $(if $(BLURAY_FIXTURES),bluray-fixture-check)
	$(CC) $(CPPFLAGS) $(CFLAGS) -std=c11 -Wall -Wextra -Werror tests/probe_test.c -o "$(OUTPUT)-test" $(LDFLAGS) $(LDLIBS)
	"$(OUTPUT)-test"
	$(CC) $(CFLAGS) -std=c11 -Wall -Wextra -Werror -pthread tests/confinement_test.c -o "$(OUTPUT)-confinement-test" $(LDFLAGS)
	"$(OUTPUT)-confinement-test"
	$(CC) $(CFLAGS) -std=c11 -Wall -Wextra -Werror tests/command_confinement_test.c -o "$(MENU_OUTPUT)-command-test" $(LDFLAGS)
	"$(MENU_OUTPUT)-command-test" "$(MENU_OUTPUT)"
	$(CXX) $(MENU_CPPFLAGS) $(CXXFLAGS) -std=c++20 -Wall -Wextra -Werror tests/menu_test.cpp -o "$(MENU_OUTPUT)-test" $(LDFLAGS) $(MENU_LDLIBS)
	"$(MENU_OUTPUT)-test"
	$(CXX) $(MENU_CPPFLAGS) $(CXXFLAGS) -std=c++20 -Wall -Wextra -Werror tests/bluray_menu_test.cpp \
		-o "$(MENU_OUTPUT)-bluray-test" $(LDFLAGS) $(MENU_LDLIBS)
	"$(MENU_OUTPUT)-bluray-test"

bluray-fixture-check:
	mkdir -p "$(dir $(MENU_OUTPUT))"
	$(CXX) $(MENU_CPPFLAGS) -DBAANDER_BLURAY_TITLE_SECONDS=$(FIXTURE_TITLE_SECONDS) $(CXXFLAGS) -std=c++20 \
		-Wall -Wextra -Werror $(MENU_SOURCES) -o "$(MENU_OUTPUT)-fixture" $(LDFLAGS) $(MENU_LDLIBS)
	python3 tests/bluray_fixture_check.py "$(MENU_OUTPUT)-fixture" "$(BLURAY_FIXTURES)"
